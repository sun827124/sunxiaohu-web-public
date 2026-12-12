<?php
/**
 * 公共只读数据接口（前台页面用，无需鉴权）
 *
 * GET /api/pub.php?type=files    文件库公开列表（短码 + 元信息，不含真实文件名路径）
 * GET /api/pub.php?type=links    一次性链接池（光遇等）
 * GET /api/pub.php?type=history  游戏在线状态历史
 *
 * 设计：只读、只吐脱敏后的元数据；不返回 /home 下任何真实路径；
 *      短码本身即凭证（与 /d/<code> 一致），泄露面与现有分享链接相同。
 */
require __DIR__ . '/bootstrap.php';

$type = isset($_GET['type']) ? (string) $_GET['type'] : '';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=30');
header('X-Content-Type-Options: nosniff');

/**
 * 库归属（与 api/hub.php 的 hub_lib_of 完全同规则）。
 * 前台是公开接口，不能 require 需要鉴权的 hub.php，所以这里独立实现一份；
 * 两处若改判定必须同时改，否则前台分类会和后台对不上。
 */
function pub_lib_of($code, $it) {
    if (isset($it['lib']) && $it['lib'] !== '') { return (string) $it['lib']; }
    if (isset($it['rl_run']) || isset($it['rl_st'])) { return 'relay'; }
    $e = strtolower((string) (isset($it['e']) ? $it['e'] : ''));
    static $md_x = array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
    static $run_x = array('html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
        'js' => 1, 'mjs' => 1, 'cjs' => 1, 'py' => 1, 'pyw' => 1, 'php' => 1, 'phtml' => 1,
        'sh' => 1, 'bash' => 1, 'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1);
    if (isset($md_x[$e])) { return 'doc'; }
    if (isset($run_x[$e])) { return 'run'; }
    return 'self';
}

function pub_idx() {
    $p = dirname(__DIR__) . '/private/file_index.json';
    if (!is_readable($p)) { return array(); }
    $j = json_decode((string) @file_get_contents($p), true);
    return is_array($j) ? $j : array();
}

if ($type === 'files') {
    $idx = pub_idx();
    $vCfg = array();
    $vCfgF = dirname(__DIR__) . '/private/file_config.json';
    if (is_readable($vCfgF)) { $vCfg = json_decode((string) @file_get_contents($vCfgF), true) ?: array(); }
    $vList = !array_key_exists('visitor_list', $vCfg) || !empty($vCfg['visitor_list']);
    $vDl   = !array_key_exists('visitor_dl', $vCfg) || !empty($vCfg['visitor_dl']);
    if (!$vList) {
        /* 号主关闭访客浏览：返回空列表并说明原因，前端据此显示提示而非「文件库是空的」 */
        json_out(array('ok' => true, 'list' => array(), 'total' => 0, 'closed' => 1,
                       'dl_open' => !empty($vCfg['visitor_dl']),
                       'upload_open' => (!array_key_exists('allow_public', $vCfg) || !empty($vCfg['allow_public'])) ? true : false,
                       'reason' => '号主已关闭访客浏览文件库'));
    }
    $rows = array();
    foreach ($idx as $code => $it) {
        if (!is_array($it)) { continue; }
        /* 只有 pv=pub 才进前台列表；link/hide 对访客不可发现 */
        if (isset($it['pv']) && (string) $it['pv'] !== 'pub') { continue; }
        $rows[] = array(
            'c'  => (string) $code,
            'n'  => mb_substr((string) ($it['n'] ?? ($it['on'] ?? '')), 0, 80),
            'e'  => mb_substr((string) ($it['e'] ?? ''), 0, 8),
            's'  => (int) ($it['s'] ?? 0),
            'w'  => (int) ($it['w'] ?? 0),
            'h'  => (int) ($it['h'] ?? 0),
            'at' => (int) ($it['at'] ?? 0),
            /* 前端「最热」排序与访问数展示依赖此字段，缺了排序就是死的 */
            'v'  => (int) ($it['v'] ?? 0),
            /* 【2026-12-09】四库归属：search.html 用它把 md 单独列成「文档 MD」页签 */
            'lib' => pub_lib_of($code, $it),
        );
    }
    usort($rows, function ($a, $b) { return $b['at'] <=> $a['at']; });
    json_out(array('ok' => true, 'list' => array_slice($rows, 0, 200), 'total' => count($rows),
                   'closed' => 0, 'dl_open' => $vDl ? true : false,
                   /* 访客上传默认开放（缺省即开，不需要令牌）；号主在后台关掉才为 false */
                   'upload_open' => (!array_key_exists('allow_public', $vCfg) || !empty($vCfg['allow_public'])) ? true : false));
}

/* 单文件元数据（外部按短码直接取一个文件，不必拉全量列表） */
if ($type === 'file') {
    $code = preg_replace('/[^a-z0-9-]/', '', (string) ($_GET['f'] ?? $_GET['c'] ?? ''));
    $idx = pub_idx();
    if ($code === '' || !isset($idx[$code]) || !is_array($idx[$code])) {
        json_out(array('ok' => false, 'error' => '文件不存在'), 404);
    }
    $it = $idx[$code];
    /* 与 files 列表一致：只有 pv=pub 对外可见。
       例外：带正确管理员 secret 时，可查 link/hide 文件的元数据（用于外部按短码调用私有档案）。 */
    $pv = isset($it['pv']) ? (string) $it['pv'] : 'pub';
    if ($pv !== 'pub') {
        $okAdmin = false;
        $sec = isset($_GET['secret']) ? (string) $_GET['secret'] : (isset($_POST['secret']) ? (string) $_POST['secret'] : '');
        if ($sec !== '' && defined('ADMIN_SECRET') && hash_equals(ADMIN_SECRET, $sec)) { $okAdmin = true; }
        if (!$okAdmin) {
            json_out(array('ok' => false, 'error' => '文件不存在'), 404);
        }
    }
    $ext = (string) ($it['e'] ?? '');
    $origin = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'sunxiaohu.top');
    if (!preg_match('/^https?:\/\//', $origin)) { $origin = 'https://sunxiaohu.top'; }
    json_out(array(
        'ok' => true,
        'c'  => $code,
        'n'  => mb_substr((string) ($it['n'] ?? ($it['on'] ?? '')), 0, 80),
        'e'  => mb_substr($ext, 0, 8),
        's'  => (int) ($it['s'] ?? 0),
        'w'  => (int) ($it['w'] ?? 0),
        'h'  => (int) ($it['h'] ?? 0),
        'at' => (int) ($it['at'] ?? 0),
        'v'  => (int) ($it['v'] ?? 0),
        'pv' => $pv,
        'url' => $origin . '/d/' . $code,
        'view' => $origin . '/v/' . $code,
        'thumb' => $origin . '/d/' . $code . '+thumb',
        'markdown' => '![](' . $origin . '/d/' . $code . ')',
        'link_md'  => '[' . ($it['n'] ?? $code) . '](' . $origin . '/v/' . $code . ')',
    ));
}

/* 四库公开计数（explore.html 的「文件库」页签用）。
   只统计 pv=pub 的条目 —— 私有文件的条数不该被任何人从公开接口数出来。 */
if ($type === 'libs') {
    $idx = pub_idx();
    $cnt = array('self' => 0, 'relay' => 0, 'run' => 0, 'doc' => 0);
    foreach ($idx as $code => $it) {
        if (!is_array($it)) { continue; }
        if (isset($it['pv']) && (string) $it['pv'] !== 'pub') { continue; }
        $k = pub_lib_of($code, $it);
        if (!isset($cnt[$k])) { $cnt[$k] = 0; }
        $cnt[$k]++;
    }
    json_out(array('ok' => true, 'counts' => $cnt, 'total' => array_sum($cnt)));
}

if ($type === 'links') {
    /* PHP 8.1+ 的 mysqli 默认抛异常：这里必须 try/catch，否则一条坏查询就 500 */
    $out = array();
    try {
        $cfg = db_config();
        $m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
        if ($m && !$m->connect_errno) {
            $m->set_charset('utf8mb4');
            /* 真实列：id, game, url, used, claimed_ip, created_at, used_at */
            $rs = $m->query("SELECT id, game, url, used, claimed_ip, created_at, used_at "
                          . "FROM mn_link_pool ORDER BY used ASC, id ASC LIMIT 50");
            if ($rs) {
                while ($r = $rs->fetch_assoc()) {
                    $out[] = array(
                        'id'     => (int) $r['id'],
                        'name'   => (string) $r['game'],
                        'url'    => (string) $r['url'],
                        'used'   => (int) $r['used'],
                        'ip'     => (string) $r['claimed_ip'],
                        'at'     => (string) $r['created_at'],
                        'used_at'=> (string) ($r['used_at'] ?? ''),
                    );
                }
            }
        }
    } catch (Throwable $e) {
        $out = array();
    }
    $left = 0;
    foreach ($out as $r) { if (!$r['used']) { $left++; } }
    json_out(array('ok' => true, 'list' => $out, 'left' => $left));
}

if ($type === 'announce') {
    $p = dirname(__DIR__) . '/private/announce.json';
    $raw = array('list' => array());
    if (is_readable($p)) {
        $j = json_decode((string) @file_get_contents($p), true);
        if (is_array($j)) {
            if (isset($j['list']) && is_array($j['list'])) {
                $raw = $j;
            } elseif (!empty($j['text'])) {
                $raw = array('list' => array(array('id' => (int) ($j['id'] ?? 1),
                    'text' => $j['text'], 'until' => (int) ($j['until'] ?? 0),
                    'at' => $j['at'] ?? '')));
            }
        }
    }
    $now = time();
    $active = array();
    foreach ($raw['list'] as $x) {
        $u = (int) ($x['until'] ?? 0);
        if ($u > 0 && $u < $now) { continue; }
        $active[] = $x;
    }
    $cur = $active ? $active[count($active) - 1] : array('text' => '', 'id' => 0, 'until' => 0, 'at' => '');
    json_out(array('ok' => true, 'announce' => $cur,
                   'all' => array_slice(array_reverse($active), 0, 5)));
}


if ($type === 'status') {
    $root = dirname(__DIR__);
    $items = array();

    /* 游戏心跳 */
    $hb = array();
    $hbp = $root . '/private/heartbeat.json';
    if (is_readable($hbp)) {
        $j = json_decode((string) @file_get_contents($hbp), true);
        if (is_array($j)) { $hb = $j; }
    }
    $now = time();
    /* 手机 MacroDroid 会报全部前台应用：按名字分组去重，脏数据（模板变量/测试名）丢弃 */
    $byName = array();
    $hkMap = array();
    $hidF2 = $root . '/private/hb_hidden.json';
    if (is_readable($hidF2)) {
        $hj = json_decode((string) @file_get_contents($hidF2), true);
        if (is_array($hj)) { $hkMap = (isset($hj['keys']) && is_array($hj['keys'])) ? $hj['keys'] : $hj; }
    }
    $hkNames = array();
    foreach ((array) $hkMap as $_n0) {
        $_n0 = trim((string) $_n0);
        if ($_n0 !== '') { $hkNames[] = $_n0; $hkNames[] = mb_substr($_n0, 0, 16); }
    }
    foreach ($hb as $k => $v) {
        if (!is_array($v)) { continue; }
        if (array_key_exists((string) $k, (array) $hkMap)) { continue; }
        $name = trim((string) ($v['name'] ?? ''));
        if ($name === '' || strpos($name, '{') !== false || strpos($name, '}') !== false) { continue; }
        if (in_array($name, $hkNames, true)) { continue; }
        if (mb_strlen($name) > 16) { $name = mb_substr($name, 0, 16); }
        if ($name === '你好' || $name === 'test' || $name === '测试') { continue; }
        $ts = (int) ($v['ts'] ?? 0);
        if (!isset($byName[$name])) { $byName[$name] = array('state' => 'off', 'ts' => 0); }
        if (($v['state'] ?? '') === 'on') { $byName[$name]['state'] = 'on'; }
        if ($ts > $byName[$name]['ts']) { $byName[$name]['ts'] = $ts; }
    }
    foreach ($byName as $name => $g) {
        $age = $g['ts'] > 0 ? $now - $g['ts'] : 999999;
        /* state=on 但心跳超过 15 分钟 = 手机没再报，视为已退出 */
        $online = ($g['state'] === 'on' && $age < 900);
        $items[] = array(
            'kind' => 'game',
            'name' => $name,
            'state' => $online ? 'on' : 'off',
            'ok' => $online,
            'note' => $online
                ? ('在线 · 心跳 ' . ($age < 60 ? '刚刚' : round($age / 60) . ' 分钟前'))
                : (($g['state'] === 'on' && $age >= 900)
                    ? ('已退出 · 最后心跳 ' . ($age < 3600 ? round($age / 60) . ' 分钟前' : round($age / 3600, 1) . ' 小时前'))
                    : ('不在线 · 最后心跳 ' . ($age < 3600 ? round($age / 60) . ' 分钟前' : round($age / 3600, 1) . ' 小时前'))),
        );
    }


    /* 蜜罐/取证数据新鲜度 */
    /* 注意：攻击数据「久无新增」是好事（没被攻击），不是故障；
       只有文件本身不可读/从未生成才算异常。 */
    foreach (array('hp_hits.jsonl' => '蜜罐命中', 'hp_lures.jsonl' => '诱饵战果',
                   'rs_attacks.jsonl' => '真实站取证', 'attacker_profiles.json' => '攻击者档案') as $f => $label) {
        $p = $root . '/private/' . $f;
        $exists = is_file($p);
        $mtime = ($exists && is_readable($p)) ? filemtime($p) : 0;
        $age = $mtime > 0 ? $now - $mtime : 999999;
        $items[] = array('kind' => 'data', 'name' => $label,
                         'ok' => $exists,
                         'note' => !$exists ? '文件缺失'
                             : ($age < 3600 ? ('更新于 ' . round($age / 60) . ' 分钟前')
                                : ($age < 86400 ? ('更新于 ' . round($age / 3600, 1) . ' 小时前')
                                   : (round($age / 86400, 1) . ' 天无新增'))));
    }

    /* 文件库健康 */
    $op = $root . '/private/orphan.json';
    if (is_readable($op)) {
        $oj = json_decode((string) @file_get_contents($op), true);
        if (is_array($oj)) {
            $bn = (int) ($oj['broken_n'] ?? 0);
            $on = (int) ($oj['orphan_n'] ?? 0);
            $items[] = array('kind' => 'data', 'name' => '文件库',
                             'ok' => ($bn === 0),
                             'note' => $bn > 0
                                 ? ('断链 ' . $bn . ' 个，孤儿 ' . $on . ' 个')
                                 : ('正常，孤儿 ' . $on . ' 个'));
        }
    }

    /* 文章数 */
    $cnt = 0;
    $cfg2 = db_config();
    $m2 = @new mysqli($cfg2['host'], $cfg2['user'], $cfg2['pass'], $cfg2['name']);
    if ($m2 && !$m2->connect_errno) {
        $rs = $m2->query("SELECT COUNT(*) FROM mn_articles WHERE status=1");
        if ($rs) { $cnt = (int) $rs->fetch_row()[0]; }
    }
    $items[] = array('kind' => 'data', 'name' => '已发布文章', 'ok' => true, 'note' => $cnt . ' 篇');

    json_out(array('ok' => true, 'items' => $items, 'at' => date('Y-m-d H:i:s')));
}

if ($type === 'history') {
    $p = dirname(__DIR__) . '/private/game_history.jsonl';
    $rows = array();
    if (is_readable($p)) {
        $lines = @file($p, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines) {
            foreach (array_slice($lines, -120) as $ln) {
                $d = json_decode($ln, true);
                if (is_array($d)) { $rows[] = $d; }
            }
        }
    }
    json_out(array('ok' => true, 'list' => array_reverse($rows)));
}

http_response_code(400);
json_out(array('ok' => false, 'error' => 'type 必须是 files/file/links/history/announce/status'));
