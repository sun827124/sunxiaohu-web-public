<?php
/**
 * 访问日志面板接口（2026-12-09，D3）
 *
 * 背景：站内 analytics.html 只有「访客 IP 统计」，看不到 nginx 原始日志 ——
 * 谁在扫、哪些 404 多、哪个 UA 在爆破，全得 ssh 上去 grep。
 * 这个接口把 12MB 的 access.log 聚合成几个有用的视角。
 *
 * 端点（仅号主）：
 *   GET a=summary [days=7]     → 总量 / 状态码分布 / Top IP / Top 路径 / Top UA / 扫描特征
 *   GET a=tail [n=100] [q=]    → 最近 n 行原始日志（可按 IP/路径过滤）
 *   GET a=hits c=<短码>        → 某个文件短码被访问多少次、被谁
 *   GET a=scan [days=3]        → 只看可疑请求（命中蜜罐/扫描特征）
 *
 * 实现要点：
 *   · 日志 12MB / 7.6 万行：整读一次按行扫，PHP 用 stream 逐行，不 file() 全载入
 *   · 只读最近 N 天的行（按方括号里的时间判断），避免扫全history
 *   · 结果按数值排序取前 N，不返回全量（响应体控制在几十 KB）
 *   · 日志文件在 /www/wwwlogs，属主 www:www、700 —— PHP 跑在 www-data，读得到
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

define('LOG_FILE', '/www/wwwlogs/sunxiaohu.top.log');
define('LOG_ERR', '/www/wwwlogs/sunxiaohu.top.error.log');

$act = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : 'summary';

/* 扫描器/攻击特征：路径里出现这些就当可疑（与 honeypot.conf 的思路一致但更宽） */
function log_scan_pat() {
    /* ⚠ 分隔符必须避开模式里的裸 / —— 原来用 / 作分隔符，里面又写了 /vendor/，
       PCRE 把第一个裸 / 之后的内容当修饰符，报 "Unknown modifier 'v'"，
       结果每一行都在刷 PHP Warning（日志里能看到几千条）。这里统一用 # 做分隔符。 */
    return '#(\.env|\.git|\.svn|wp-login|wp-admin|xmlrpc|phpmyadmin|pma|adminer|\.sql|shell\.php|c99|r57|eval|/vendor/|/actuator|swagger|\.aws|id_rsa|\.ssh|config\.json|\.DS_Store|/cgi-bin/|boaform|goform|hnap|setup\.php|install\.php|/console|/manager/html|hudson|jenkins|grafana|kibana|docker|k8s|\.\.%2f|%2e%2e)#i';
}

/** 从日志行里抠出 时间/IP/请求/状态/大小/UA */
function log_parse($line) {
    /* 标准 combined：IP - - [03/Dec/2026:03:15:52 +0800] "GET /x HTTP/1.1" 200 16897 "-" "UA" */
    if (!preg_match('#^(\S+) \S+ \S+ \[([^\]]+)\] "([A-Z]+) ([^"]*?) (HTTP/[0-9.]+)" (\d{3}) (\d+|-) "([^"]*)" "([^"]*)"#', $line, $m)) {
        return null;
    }
    return array(
        'ip' => $m[1], 'time' => $m[2], 'method' => $m[3],
        'path' => $m[4], 'proto' => $m[5], 'status' => (int) $m[6],
        'size' => $m[7] === '-' ? 0 : (int) $m[7],
        'ref' => $m[8], 'ua' => $m[9],
    );
}

/** 日志时间（03/Dec/2026:03:15:52 +0800）→ 绝对时间戳
 *
 * ⚠ 必须自己算，不能靠 strtotime：
 *   strtotime 用的是 PHP 的默认时区，而本机 PHP 时区可能是 UTC，
 *   nginx 写的是 +0800。两者差 8 小时 → 所有行都被判成"比 cutoff 还旧" →
 *   扫描结果为 0（实测踩到，summary 返回 scanned:0）。
 *   这里把 日/月/年:时:分:秒 和时区偏移分别解析，用 gmmktime 得到绝对时刻。 */
function log_ts($t) {
    /* 03/Dec/2026:03:15:52 +0800 */
    if (!preg_match('#^(\d{2})/(\w{3})/(\d{4}):(\d{2}):(\d{2}):(\d{2})\s+([+-])(\d{2})(\d{2})$#', trim($t), $m)) {
        return 0;
    }
    static $MON = array('Jan' => 1, 'Feb' => 2, 'Mar' => 3, 'Apr' => 4, 'May' => 5, 'Jun' => 6,
        'Jul' => 7, 'Aug' => 8, 'Sep' => 9, 'Oct' => 10, 'Nov' => 11, 'Dec' => 12);
    $mo = isset($MON[$m[2]]) ? $MON[$m[2]] : 0;
    if ($mo === 0) { return 0; }
    $base = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], $mo, (int) $m[1], (int) $m[3]);
    $off = ((int) $m[8]) * 3600 + ((int) $m[9]) * 60;
    if ($m[7] === '-') { $off = -$off; }
    return $base - $off;   /* 本地时间 - 偏移 = UTC 绝对时刻 */
}

/** 逐行扫最近 N 天的日志，回调处理 */
function log_scan($days, $cb) {
    if (!is_readable(LOG_FILE)) { return 0; }
    $cut = time() - max(1, $days) * 86400;
    $fp = @fopen(LOG_FILE, 'rb');
    if (!$fp) { return 0; }
    /* 12MB 全读也就 0.1s 级，直接从尾巴倒着找不方便（变长行），顺序读最简单可靠 */
    $n = 0;
    while (($line = fgets($fp)) !== false) {
        $r = log_parse($line);
        if ($r === null) { continue; }
        $ts = log_ts($r['time']);
        /* 解析不出时间就照样统计（宁可多算，不要整片漏掉 —— 上次 scanned:0 就是这么来的） */
        if ($ts > 0 && $ts < $cut) { continue; }
        $r['ts'] = $ts;
        $cb($r);
        $n++;
        if ($n > 400000) { break; }   /* 兜底：别把内存/时间耗光 */
    }
    fclose($fp);
    return $n;
}

/* ---------------- 汇总 ---------------- */
if ($act === 'summary') {
    $days = isset($_REQUEST['days']) ? max(1, min(90, (int) $_REQUEST['days'])) : 7;
    $pat = log_scan_pat();

    $total = 0; $bytes = 0;
    $status = array(); $ips = array(); $paths = array(); $uas = array();
    $codes404 = array(); $scan = 0; $scanIps = array();
    $dayseries = array();

    $scanned = log_scan($days, function ($r) use (&$total, &$bytes, &$status, &$ips, &$paths,
                                          &$uas, &$codes404, &$scan, &$scanIps, &$dayseries, $pat) {
        $total++;
        $bytes += $r['size'];
        $s = $r['status'];
        $status[$s] = (isset($status[$s]) ? $status[$s] + 1 : 1);

        $ip = $r['ip'];
        $ips[$ip] = (isset($ips[$ip]) ? $ips[$ip] + 1 : 1);

        $p = preg_replace('/\?.*$/', '', $r['path']);
        if (strlen($p) > 80) { $p = substr($p, 0, 80) . '…'; }
        $paths[$p] = (isset($paths[$p]) ? $paths[$p] + 1 : 1);

        $ua = $r['ua'] === '' ? '(空)' : substr($r['ua'], 0, 90);
        $uas[$ua] = (isset($uas[$ua]) ? $uas[$ua] + 1 : 1);

        if ($s === 404 || $s === 403) {
            $codes404[$p] = (isset($codes404[$p]) ? $codes404[$p] + 1 : 1);
        }
        if (preg_match($pat, $r['path'])) {
            $scan++;
            $scanIps[$ip] = (isset($scanIps[$ip]) ? $scanIps[$ip] + 1 : 1);
        }
        if ($r['ts'] > 0) {
            $d = date('m-d', $r['ts']);
            $dayseries[$d] = (isset($dayseries[$d]) ? $dayseries[$d] + 1 : 1);
        }
    });

    arsort($ips); arsort($paths); arsort($uas); arsort($codes404); arsort($scanIps);
    ksort($dayseries);

    fstore_json(array(
        'ok' => true, 'days' => $days, 'scanned' => $scanned,
        'total' => $total, 'bytes' => $bytes,
        'status' => $status,
        'top_ips' => array_slice($ips, 0, 20, true),
        'top_paths' => array_slice($paths, 0, 25, true),
        'top_ua' => array_slice($uas, 0, 15, true),
        'top_404' => array_slice($codes404, 0, 20, true),
        'scan_count' => $scan,
        'scan_ips' => array_slice($scanIps, 0, 15, true),
        'by_day' => $dayseries,
        'log_size' => (int) @filesize(LOG_FILE),
    ));
}

/* ---------------- 最近原始行 ---------------- */
if ($act === 'tail') {
    $n = isset($_REQUEST['n']) ? max(1, min(1000, (int) $_REQUEST['n'])) : 100;
    $q = isset($_REQUEST['q']) ? trim((string) $_REQUEST['q']) : '';
    if (!is_readable(LOG_FILE)) { fstore_json(array('ok' => false, 'error' => '日志不可读'), 500); }

    /* 从文件尾部倒着读，取最后 n 行（候选区放大到 n*20，过滤后够数） */
    $lines = array();
    $fp = @fopen(LOG_FILE, 'rb');
    if (!$fp) { fstore_json(array('ok' => false, 'error' => '打不开日志'), 500); }
    fseek($fp, 0, SEEK_END);
    $size = ftell($fp);
    $chunk = 65536;
    $buf = '';
    $read = 0;
    while ($size > 0 && count($lines) < $n * 20 && $read < 4194304) {
        $seek = max(0, $size - $chunk);
        fseek($fp, $seek);
        $buf = fread($fp, $size - $seek) . $buf;
        $size = $seek;
        $read += $chunk;
        $lines = explode("\n", $buf);
    }
    fclose($fp);

    $lines = array_values(array_filter($lines, 'strlen'));
    if ($q !== '') {
        $lines = array_values(array_filter($lines, function ($ln) use ($q) { return stripos($ln, $q) !== false; }));
    }
    $lines = array_slice($lines, -$n);
    fstore_json(array('ok' => true, 'q' => $q, 'count' => count($lines), 'lines' => array_reverse($lines)));
}

/* ---------------- 单文件访问统计 ---------------- */
if ($act === 'hits') {
    $c = preg_replace('/[^a-z0-9-]/', '', strtolower((string) (isset($_REQUEST['c']) ? $_REQUEST['c'] : '')));
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '缺少短码'), 400); }
    $days = isset($_REQUEST['days']) ? max(1, min(90, (int) $_REQUEST['days'])) : 30;
    $hits = 0; $ips = array(); $byDay = array(); $status = array();
    log_scan($days, function ($r) use ($c, &$hits, &$ips, &$byDay, &$status) {
        if (strpos($r['path'], '/' . $c) === false) { return; }
        $hits++;
        $ips[$r['ip']] = (isset($ips[$r['ip']]) ? $ips[$r['ip']] + 1 : 1);
        $d = date('m-d', $r['ts']);
        $byDay[$d] = (isset($byDay[$d]) ? $byDay[$d] + 1 : 1);
        $s = $r['status'];
        $status[$s] = (isset($status[$s]) ? $status[$s] + 1 : 1);
    });
    arsort($ips); ksort($byDay);
    fstore_json(array('ok' => true, 'c' => $c, 'days' => $days, 'hits' => $hits,
        'ips' => array_slice($ips, 0, 20, true), 'by_day' => $byDay, 'status' => $status));
}

/* ---------------- 只看可疑请求 ---------------- */
if ($act === 'scan') {
    $days = isset($_REQUEST['days']) ? max(1, min(90, (int) $_REQUEST['days'])) : 3;
    $pat = log_scan_pat();
    $rows = array(); $n = 0;
    log_scan($days, function ($r) use (&$rows, &$n, $pat) {
        if (!preg_match($pat, $r['path'])) { return; }
        $n++;
        if (count($rows) < 500) {
            $rows[] = array('t' => $r['time'], 'ip' => $r['ip'], 'm' => $r['method'],
                'p' => substr($r['path'], 0, 120), 's' => $r['status'],
                'ua' => substr($r['ua'], 0, 70));
        }
    });
    fstore_json(array('ok' => true, 'days' => $days, 'count' => $n, 'rows' => $rows));
}

fstore_json(array('ok' => false, 'error' => 'a 必须是 summary/tail/hits/scan'), 400);
