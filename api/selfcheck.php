<?php
/**
 * 自检状态（2026-12-10）
 *
 * 把 /opt/realsite/healthcheck.py 的结果做成可读的接口，
 * 驾驶舱「自检」页签直接显示 —— 不用 SSH 上去看日志。
 *
 * 端点（仅号主）：
 *   GET a=status   → 读缓存的最后一次结果
 *
 * 为什么不在网页里直接跑 python：
 *   healthcheck 里有多处需要 sudo / 读 /etc，PHP 没这权限。
 *   所以：cron 每天跑一次写日志，这里读日志 + 解析。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

define('HC_LOG', '/opt/realsite/healthcheck.log');

$act = isset($_REQUEST['a']) ? (string) $_REQUEST['a'] : 'status';
if ($act !== 'status') { fstore_json(array('ok' => false, 'error' => 'a 必须是 status'), 400); }

$out = array('ok' => true, 'items' => array(), 'summary' => '', 'at' => '',
             'log_mtime' => 0, 'passed' => 0, 'total' => 0, 'stale' => false, 'raw' => '');

if (!is_readable(HC_LOG)) {
    $out['error'] = '还没有自检日志（跑一次 python3 /opt/realsite/healthcheck.py）';
    fstore_json($out);
}

$txt = (string) @file_get_contents(HC_LOG);
$out['log_mtime'] = (int) @filemtime(HC_LOG);
$out['at'] = date('Y-m-d H:i', $out['log_mtime']);
$out['stale'] = (time() - $out['log_mtime']) > 36 * 3600;

/*
 * 解析行格式（实测）：
 *   "  ✅ open_basedir 含全部必需目录                   open_basedir=/www/..."
 *   "       ↳ 怎么修：..."
 *   "✅ 全绿  20/20 通过"
 * 要点：✅ 后面是**一个**空格；名字与 detail 之间靠多空格分隔。
 *       旧版正则要求 \s{2,} 分隔，名字里本身可能含单空格 → 匹配不上（踩过）。
 */
$items = array();
foreach (explode("\n", $txt) as $ln) {
    $ln = rtrim($ln, "\r");
    if ($ln === '') { continue; }

    /* 汇总行：全绿 / 有回退 + N/M 通过 */
    if (preg_match('#(\d+)\s*/\s*(\d+)\s*通过#u', $ln, $m)) {
        $out['passed'] = (int) $m[1];
        $out['total'] = (int) $m[2];
        continue;
    }
    /* 修复提示行：接到上一条 */
    if (preg_match('#↳\s*怎么修[:：]\s*(.+)$#u', $ln, $m)) {
        if ($items) { $items[count($items) - 1]['fix'] = trim($m[1]); }
        continue;
    }
    /* 结果行：两个以上空格之前是名字，之后是 detail */
    if (preg_match('#^\s*(✅|❌)\s+(.+?)(?:\s{2,}(.*))?$#u', $ln, $m)) {
        $items[] = array(
            'ok' => ($m[1] === '✅'),
            'name' => trim($m[2]),
            'detail' => isset($m[3]) ? trim($m[3]) : '',
            'fix' => '',
        );
    }
}

$out['items'] = $items;
if ($out['total'] === 0) {
    /* 日志里没汇总行（比如被截断）就自己数 */
    $out['total'] = count($items);
    $out['passed'] = 0;
    foreach ($items as $x) { if ($x['ok']) { $out['passed']++; } }
}
$out['summary'] = $out['passed'] . '/' . $out['total'];
$out['ok'] = ($out['total'] > 0 && $out['passed'] === $out['total']);

fstore_json($out);
