<?php
/**
 * 音频流（支持 Range，供名片播放器使用）
 * GET /api/audio.php?f=<存盘名>[&i=<序号>]
 * 只允许播放索引里登记过的文件；文件在 /home/music（站点目录外）。
 */
require __DIR__ . '/bootstrap.php';

$DBF = dirname(__DIR__) . '/private/music_index.json';
$DIR = '/home/music';

$idx = array();
if (is_readable($DBF)) { $j = json_decode((string) @file_get_contents($DBF), true); if (is_array($j)) { $idx = $j; } }
$list = isset($idx['list']) ? $idx['list'] : array();

$want = isset($_GET['f']) ? preg_replace('/[^a-zA-Z0-9._-]/', '', (string) $_GET['f']) : '';
$i = isset($_GET['i']) ? (int) $_GET['i'] : -1;
$file = '';
foreach ($list as $k => $it) {
    if (($want !== '' && $it['f'] === $want) || ($i >= 0 && $k === $i)) { $file = $it['f']; break; }
}
if ($file === '' && $i < 0 && $want === '' && count($list)) { $file = $list[0]['f']; }

$path = $DIR . '/' . $file;
if ($file === '' || !preg_match('/^[a-f0-9]{16,40}\.(mp3|m4a|ogg|flac|wav)$/i', $file) || !is_readable($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'not found';
    exit;
}

$size = filesize($path);
$type = array('mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac', 'wav' => 'audio/wav');
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));

$start = 0; $end = $size - 1;
if (isset($_SERVER['HTTP_RANGE'])) {
    if (preg_match('/bytes=(\d*)-(\d*)/i', $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') { $start = (int) $m[1]; }
        if ($m[2] !== '') { $end = (int) $m[2]; }
        if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int) $m[2]); $end = $size - 1; }
    }
    $start = max(0, min($start, $size - 1));
    $end = max($start, min($end, $size - 1));
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
header('Content-Type: ' . (isset($type[$ext]) ? $type[$ext] : 'application/octet-stream'));
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($end - $start + 1));
header('Cache-Control: public, max-age=600');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') { exit; }
$fp = @fopen($path, 'rb');
if (!$fp) { http_response_code(500); exit; }
fseek($fp, $start);
$left = $end - $start + 1;
$chunk = 262144;
while ($left > 0 && !feof($fp)) {
    $echo = fread($fp, min($chunk, $left));
    if ($echo === false || $echo === '') { break; }
    echo $echo;
    $left -= strlen($echo);
    flush();
}
fclose($fp);
