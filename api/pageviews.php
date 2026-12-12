<?php
/**
 * 页面访问明细 · 查询与聚合（2026-12-10）
 *
 * 数据源：private/page_views-YYYY-MM-DD.jsonl（由 api/track.php 追加写）
 * 每行三种：k=v 进入 / k=s 停留 / k=c 点击
 *
 * 端点（仅号主）：
 *   a=overview [days=7]   → 每页：PV/UV/平均停留/读完率/跳出率/进入次数
 *   a=detail   [days=7] [page=xxx] [limit=100]
 *                          → 逐条访问明细（谁、何时、从哪来、停多久、滚多深）
 *   a=flow     [days=7]   → 站内流转 Top（从 A 页点到 B 页）
 *   a=hourly   [days=7]   → 按小时分布
 *   a=realtime            → 最近 30 分钟在线/最近访问
 *
 * 聚合要点：
 *   · 以 visit_id（前端生成的 v+随机）串起同一页面的 view 与 stay
 *   · 同一 visit 可能收到多条 stay（心跳+离开），取**最大**时长与最深处
 *   · 「读完率」= 滚动 ≥90% 的 visit 占比；「跳出率」= 只看了这一页就走的占比
 *   · 号主自己（own=1）默认排除，可 ?all=1 包含
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

define('PV_QDIR', dirname(__DIR__) . '/private');

$act = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : 'overview';
$days = isset($_REQUEST['days']) ? max(1, min(90, (int) $_REQUEST['days'])) : 7;
$inclOwner = !empty($_REQUEST['all']);

/** 收集最近 N 天的日志文件 */
function pv_files($days) {
    $out = array();
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', time() - $i * 86400);
        foreach ((array) @glob(PV_QDIR . '/page_views-' . $d . '.jsonl*') as $f) {
            $out[] = $f;
        }
    }
    sort($out);
    return $out;
}

/**
 * 逐行读日志，回调。
 * 用生成器式读取避免一次性把几十万行读进内存（2G 机器）。
 */
function pv_scan($days, $cb) {
    $cut = time() - $days * 86400;
    $n = 0;
    foreach (pv_files($days) as $f) {
        $fp = @fopen($f, 'rb');
        if (!$fp) { continue; }
        while (($line = fgets($fp)) !== false) {
            $line = trim($line);
            if ($line === '') { continue; }
            $r = json_decode($line, true);
            if (!is_array($r)) { continue; }
            if (isset($r['t']) && (int) $r['t'] < $cut) { continue; }
            $cb($r);
            if (++$n > 500000) { break 2; }
        }
        fclose($fp);
    }
    return $n;
}

/** 页面路径 → 友好名（去掉查询串里的噪音，只保留 lib=） */
function pv_norm($p) {
    $p = (string) $p;
    if ($p === '') { return '/'; }
    /* 保留 lib= 参数（四库是不同的页面），其余查询串丢掉 */
    if (preg_match('#^([^?]*)\?(.*)$#', $p, $m)) {
        $keep = array();
        foreach (explode('&', $m[2]) as $kv) {
            if (strpos($kv, 'lib=') === 0 || strpos($kv, 't=') === 0) { $keep[] = $kv; }
        }
        return $m[1] . ($keep ? ('?' . implode('&', $keep)) : '');
    }
    return $p;
}

/* ============================================================
 * 概览：每页指标
 * ============================================================ */
if ($act === 'overview') {
    /* 按 visit_id 聚合：id → {p, ip, t0, dur, scroll, clicks, ref} */
    $visits = array();
    $clicksBy = array();     /* from 页 → 次数 */
    $refBy = array();

    $scanned = pv_scan($days, function ($r) use (&$visits, &$clicksBy, &$refBy, $inclOwner) {
        if (!$inclOwner && !empty($r['own'])) { return; }
        $k = isset($r['k']) ? $r['k'] : '';
        if ($k === 'v') {
            $id = isset($r['id']) ? (string) $r['id'] : '';
            if ($id === '') { $id = 'a' . mt_rand(); }
            if (!isset($visits[$id])) {
                $visits[$id] = array(
                    'p' => pv_norm(isset($r['p']) ? $r['p'] : '/'),
                    'ip' => isset($r['ip']) ? (string) $r['ip'] : '',
                    't' => (int) (isset($r['t']) ? $r['t'] : 0),
                    'ti' => isset($r['ti']) ? (string) $r['ti'] : '',
                    'r' => isset($r['r']) ? (string) $r['r'] : '',
                    'kd' => isset($r['kd']) ? (string) $r['kd'] : '',
                    'lg' => isset($r['lg']) ? (string) $r['lg'] : '',
                    'tz' => isset($r['tz']) ? (string) $r['tz'] : '',
                    'sc' => isset($r['sc']) ? (string) $r['sc'] : '',
                    'dur' => 0, 'sy' => 0, 'ck' => 0, 'hb' => 0,
                );
                $ref = isset($r['r']) ? (string) $r['r'] : '';
                $host = '';
                if ($ref !== '') { $u = @parse_url($ref); $host = is_array($u) && isset($u['host']) ? $u['host'] : '(直接)'; }
                else { $host = '(直接)'; }
                $refBy[$host] = (isset($refBy[$host]) ? $refBy[$host] + 1 : 1);
            }
        } elseif ($k === 's') {
            $id = isset($r['id']) ? (string) $r['id'] : '';
            if ($id === '' || !isset($visits[$id])) {
                /* 没收到 view 的 stay（比如被打断）按独立访问算 */
                if ($id === '') { return; }
                $visits[$id] = array(
                    'p' => pv_norm(isset($r['p']) ? $r['p'] : '/'), 'ip' => isset($r['ip']) ? (string) $r['ip'] : '',
                    't' => (int) (isset($r['t']) ? $r['t'] : 0), 'ti' => '', 'r' => '', 'kd' => '', 'lg' => '', 'tz' => '', 'sc' => '',
                    'dur' => 0, 'sy' => 0, 'ck' => 0, 'hb' => 0,
                );
            }
            /* 多条 stay 取最大 */
            $visits[$id]['dur'] = max($visits[$id]['dur'], (int) (isset($r['d']) ? $r['d'] : 0));
            $visits[$id]['sy'] = max($visits[$id]['sy'], (int) (isset($r['sy']) ? $r['sy'] : 0));
            $visits[$id]['ck'] = max($visits[$id]['ck'], (int) (isset($r['ck']) ? $r['ck'] : 0));
            if (!empty($r['hb'])) { $visits[$id]['hb']++; }
        } elseif ($k === 'c') {
            $from = pv_norm(isset($r['p']) ? $r['p'] : '/');
            $to = (string) (isset($r['to']) ? $r['to'] : '');
            $to = pv_norm($to);
            $key = $from . ' → ' . $to;
            $clicksBy[$key] = (isset($clicksBy[$key]) ? $clicksBy[$key] + 1 : 1);
        }
    });

    /* 按页面聚合 */
    $pages = array();
    $ipAll = array();
    foreach ($visits as $id => $v) {
        $p = $v['p'];
        if (!isset($pages[$p])) {
            $pages[$p] = array('p' => $p, 'pv' => 0, 'ips' => array(), 'dur_sum' => 0, 'dur_n' => 0,
                'read' => 0, 'bounce' => 0, 'clicks' => 0, 'hb' => 0, 'title' => '');
        }
        $g = &$pages[$p];
        $g['pv']++;
        if ($v['ip'] !== '') { $g['ips'][$v['ip']] = 1; $ipAll[$v['ip']] = 1; }
        if ($v['dur'] > 0) { $g['dur_sum'] += $v['dur']; $g['dur_n']++; }
        if ($v['sy'] >= 90) { $g['read']++; }
        if ($v['dur'] > 0 && $v['dur'] < 5 && $v['ck'] === 0) { $g['bounce']++; }
        $g['clicks'] += $v['ck'];
        $g['hb'] += $v['hb'];
        if ($g['title'] === '' && $v['ti'] !== '') { $g['title'] = $v['ti']; }
        unset($g);
    }

    $rows = array();
    foreach ($pages as $p => $g) {
        $uv = count($g['ips']);
        $rows[] = array(
            'p' => $p,
            'title' => $g['title'],
            'pv' => $g['pv'],
            'uv' => $uv,
            'avg' => $g['dur_n'] > 0 ? round($g['dur_sum'] / $g['dur_n'], 1) : 0,
            'read' => $g['pv'] > 0 ? round($g['read'] * 100 / $g['pv'], 1) : 0,
            'bounce' => $g['pv'] > 0 ? round($g['bounce'] * 100 / $g['pv'], 1) : 0,
            'clicks' => $g['clicks'],
        );
    }
    usort($rows, function ($a, $b) { return $b['pv'] - $a['pv']; });

    arsort($clicksBy); arsort($refBy);
    fstore_json(array(
        'ok' => true, 'days' => $days, 'scanned' => $scanned,
        'visits' => count($visits), 'uv_total' => count($ipAll),
        'pages' => array_slice($rows, 0, 60),
        'flow' => array_slice($clicksBy, 0, 25, true),
        'referrers' => array_slice($refBy, 0, 20, true),
    ));
}

/* ============================================================
 * 明细：最近 N 条访问（可指定页面）
 * ============================================================ */
if ($act === 'detail') {
    $wantPage = isset($_REQUEST['page']) ? pv_norm($_REQUEST['page']) : '';
    $limit = isset($_REQUEST['limit']) ? max(1, min(500, (int) $_REQUEST['limit'])) : 100;

    $visits = array();
    pv_scan($days, function ($r) use (&$visits, $inclOwner) {
        if (!$inclOwner && !empty($r['own'])) { return; }
        $k = isset($r['k']) ? $r['k'] : '';
        $id = isset($r['id']) ? (string) $r['id'] : '';
        if ($k === 'v' && $id !== '') {
            $visits[$id] = array(
                'id' => $id,
                'p' => pv_norm(isset($r['p']) ? $r['p'] : '/'),
                'ti' => isset($r['ti']) ? (string) $r['ti'] : '',
                't' => (int) (isset($r['t']) ? $r['t'] : 0),
                'ip' => isset($r['ip']) ? (string) $r['ip'] : '',
                'ua' => isset($r['ua']) ? (string) $r['ua'] : '',
                'kd' => isset($r['kd']) ? (string) $r['kd'] : '',
                'r' => isset($r['r']) ? (string) $r['r'] : '',
                'lg' => isset($r['lg']) ? (string) $r['lg'] : '',
                'tz' => isset($r['tz']) ? (string) $r['tz'] : '',
                'sc' => isset($r['sc']) ? (string) $r['sc'] : '',
                'vw' => (int) (isset($r['vw']) ? $r['vw'] : 0),
                'dur' => 0, 'sy' => 0, 'ck' => 0,
            );
        } elseif ($k === 's' && $id !== '' && isset($visits[$id])) {
            $visits[$id]['dur'] = max($visits[$id]['dur'], (int) (isset($r['d']) ? $r['d'] : 0));
            $visits[$id]['sy'] = max($visits[$id]['sy'], (int) (isset($r['sy']) ? $r['sy'] : 0));
            $visits[$id]['ck'] = max($visits[$id]['ck'], (int) (isset($r['ck']) ? $r['ck'] : 0));
        }
    });

    $rows = array_values($visits);
    if ($wantPage !== '') {
        $rows = array_values(array_filter($rows, function ($x) use ($wantPage) { return $x['p'] === $wantPage; }));
    }
    usort($rows, function ($a, $b) { return $b['t'] - $a['t']; });
    $rows = array_slice($rows, 0, $limit);

    /* IP 打码：后台也只显示前两段，够判断来源就行 */
    foreach ($rows as &$x) {
        $ip = $x['ip'];
        if (preg_match('#^(\d+\.\d+)\.#', $ip, $m)) { $x['ip'] = $m[1] . '.*.*'; }
        $x['at'] = $x['t'] > 0 ? date('m-d H:i:s', $x['t']) : '';
        unset($x['t']);
    }
    unset($x);

    fstore_json(array('ok' => true, 'days' => $days, 'page' => $wantPage,
        'count' => count($rows), 'list' => $rows));
}

/* ============================================================
 * 站内流转
 * ============================================================ */
if ($act === 'flow') {
    $clicksBy = array();
    $scanned = pv_scan($days, function ($r) use (&$clicksBy, $inclOwner) {
        if (!$inclOwner && !empty($r['own'])) { return; }
        if ((isset($r['k']) ? $r['k'] : '') !== 'c') { return; }
        $from = pv_norm(isset($r['p']) ? $r['p'] : '/');
        $to = pv_norm(isset($r['to']) ? $r['to'] : '');
        if ($to === '') { return; }
        $key = $from . ' → ' . $to;
        $clicksBy[$key] = (isset($clicksBy[$key]) ? $clicksBy[$key] + 1 : 1);
    });
    arsort($clicksBy);
    fstore_json(array('ok' => true, 'days' => $days, 'scanned' => $scanned,
        'flow' => array_slice($clicksBy, 0, 60, true)));
}

/* ============================================================
 * 按小时分布
 * ============================================================ */
if ($act === 'hourly') {
    $byHour = array_fill(0, 24, 0);
    $byDay = array();
    pv_scan($days, function ($r) use (&$byHour, &$byDay, $inclOwner) {
        if (!$inclOwner && !empty($r['own'])) { return; }
        if ((isset($r['k']) ? $r['k'] : '') !== 'v') { return; }
        $t = (int) (isset($r['t']) ? $r['t'] : 0);
        if ($t <= 0) { return; }
        $byHour[(int) date('G', $t)]++;
        $d = date('m-d', $t);
        $byDay[$d] = (isset($byDay[$d]) ? $byDay[$d] + 1 : 1);
    });
    ksort($byDay);
    fstore_json(array('ok' => true, 'days' => $days, 'by_hour' => $byHour, 'by_day' => $byDay));
}

/* ============================================================
 * 实时：最近 30 分钟
 * ============================================================ */
if ($act === 'realtime') {
    $cut = time() - 1800;
    $recent = array();
    pv_scan(1, function ($r) use (&$recent, $cut, $inclOwner) {
        if (!$inclOwner && !empty($r['own'])) { return; }
        if ((isset($r['k']) ? $r['k'] : '') !== 'v') { return; }
        $t = (int) (isset($r['t']) ? $r['t'] : 0);
        if ($t < $cut) { return; }
        $ip = isset($r['ip']) ? (string) $r['ip'] : '';
        if (preg_match('#^(\d+\.\d+)\.#', $ip, $m)) { $ip = $m[1] . '.*.*'; }
        $recent[] = array(
            'at' => date('H:i:s', $t),
            'p' => pv_norm(isset($r['p']) ? $r['p'] : '/'),
            'ti' => isset($r['ti']) ? (string) $r['ti'] : '',
            'ip' => $ip,
            'kd' => isset($r['kd']) ? (string) $r['kd'] : '',
            'lg' => isset($r['lg']) ? (string) $r['lg'] : '',
        );
    });
    usort($recent, function ($a, $b) { return strcmp($b['at'], $a['at']); });
    fstore_json(array('ok' => true, 'count' => count($recent),
        'list' => array_slice($recent, 0, 100)));
}

fstore_json(array('ok' => false, 'error' => 'a 必须是 overview/detail/flow/hourly/realtime'), 400);
