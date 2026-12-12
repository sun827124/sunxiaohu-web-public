<?php
/**
 * 蜜罐原始日志查询接口（仅管理员）
 * GET /api/hp_log.php?ip=&cat=&limit=80&offset=0&q=&dir=
 *   ip    精确匹配来源 IP
 *   cat   分类过滤（wordpress/secret/webshell/exchange/...）
 *   q     路径关键词（子串匹配，不区分大小写）
 *   method GET/POST/...
 *   limit 最多 300 条；offset 翻页
 * 返回：{ok, total, shown, list:[记录]}（记录按时间倒序）
 */
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!admin_authed()) {
    $s = isset($_GET['secret']) ? (string) $_GET['secret'] : '';
    if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) {
        http_response_code(403);
        echo json_encode(array('ok' => false, 'error' => 'auth'));
        exit;
    }
}

$file = dirname(__DIR__) . '/private/hp_hits.jsonl';
if (!is_readable($file)) {
    json_out(array('ok' => true, 'total' => 0, 'shown' => 0, 'list' => array()));
}

$fip   = isset($_GET['ip']) ? trim((string) $_GET['ip']) : '';
$fcat  = isset($_GET['cat']) ? preg_replace('/[^a-z_]/', '', strtolower((string) $_GET['cat'])) : '';
$fq    = isset($_GET['q']) ? mb_strtolower(trim((string) $_GET['q'])) : '';
$fmeth = isset($_GET['method']) ? strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $_GET['method'])) : '';
$limit = isset($_GET['limit']) ? max(1, min(300, (int) $_GET['limit'])) : 80;
$off   = isset($_GET['offset']) ? max(0, (int) $_GET['offset']) : 0;
$since = isset($_GET['since']) ? max(0, (int) $_GET['since']) : 0;   // 最近 N 小时

$fp = @fopen($file, 'r');
if (!$fp) { json_out(array('ok' => true, 'total' => 0, 'shown' => 0, 'list' => array(), 'error' => 'open_fail')); }

/* 文件按时间追加，倒序读取：从尾部按块回读，避免大文件全量载入 */
$matched = array();
$total = 0;
$cut = $since > 0 ? time() - $since * 3600 : 0;
$buf = '';
$pos = filesize($file);
$chunk = 65536;
$scanned = 0;
$max_scan = 200000;   // 最多回溯 20 万行，防极端大文件卡死

while ($pos > 0 && count($matched) < ($off + $limit) && $scanned < $max_scan) {
    $read = min($chunk, $pos);
    $pos -= $read;
    fseek($fp, $pos);
    $buf = fread($fp, $read) . $buf;
    $lines = explode("\n", $buf);
    $buf = array_shift($lines);          // 可能被截断的首行，留到下一轮拼接
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $ln = trim($lines[$i]);
        if ($ln === '') { continue; }
        $scanned++;
        $r = json_decode($ln, true);
        if (!is_array($r) || !isset($r['t'])) { continue; }
        if ($cut && (int) $r['t'] < $cut) { continue; }
        $total++;
        if ($fip !== '' && (isset($r['ip']) ? $r['ip'] : '') !== $fip) { continue; }
        if ($fcat !== '' && (isset($r['cat']) ? $r['cat'] : '') !== $fcat) { continue; }
        if ($fmeth !== '' && strtoupper(isset($r['method']) ? $r['method'] : 'GET') !== $fmeth) { continue; }
        if ($fq !== '') {
            $hay = mb_strtolower((isset($r['path']) ? $r['path'] : '') . ' ' . (isset($r['qs']) ? $r['qs'] : '') . ' ' . (isset($r['body']) ? $r['body'] : '') . ' ' . (isset($r['ua']) ? $r['ua'] : ''));
            if (strpos($hay, $fq) === false) { continue; }
        }
        $matched[] = $r;
        if (count($matched) >= ($off + $limit)) { break; }
    }
}
fclose($fp);

$page = array_slice($matched, $off, $limit);
json_out(array(
    'ok' => true,
    'total_matched' => count($matched),
    'capped' => (count($matched) >= ($off + $limit)),
    'scanned' => $scanned,
    'shown' => count($page),
    'offset' => $off,
    'limit' => $limit,
    'list' => $page,
));
