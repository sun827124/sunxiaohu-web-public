<?php
/**
 * 二维码生成（服务端 qrencode，本地生成，不依赖任何外部服务）
 * GET /api/qr.php?d=<url>[&s=<像素>][&e=<M|L|Q|H>]
 * 结果缓存到 private/qr/<md5>.png，命中直接输出。
 */
require __DIR__ . '/bootstrap.php';

$d = isset($_GET['d']) ? trim((string) $_GET['d']) : '';
$s = isset($_GET['s']) ? (int) $_GET['s'] : 240;
$e = isset($_GET['e']) ? strtoupper(substr(preg_replace('/[^A-Za-z]/', '', (string) $_GET['e']), 0, 1)) : 'M';
if (!in_array($e, array('L', 'M', 'Q', 'H'), true)) { $e = 'M'; }
if ($s < 80) { $s = 80; } elseif ($s > 800) { $s = 800; }

/* 只允许 http(s) 或站内相对路径，最长 400 字符 */
if ($d === '' || strlen($d) > 400 || !preg_match('#^(https?://|/)#i', $d)) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'bad data';
    exit;
}

$dir = dirname(__DIR__) . '/private/qr';
if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
$file = $dir . '/' . md5($d . '|' . $s . '|' . $e) . '.png';

if (!is_readable($file)) {
    $bin = trim((string) @shell_exec('command -v qrencode 2>/dev/null'));
    if ($bin === '') { $bin = '/usr/bin/qrencode'; }
    $tmp = $file . '.' . getmypid() . '.png';
    $cmd = escapeshellarg($bin) . ' -o ' . escapeshellarg($tmp)
         . ' -s ' . (int) round($s / 25) . ' -m 2 -l ' . escapeshellarg($e)
         . ' ' . escapeshellarg($d) . ' 2>/dev/null';
    @exec($cmd);
    if (!is_readable($tmp)) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'qr failed';
        exit;
    }
    @chmod($tmp, 0644);
    @rename($tmp, $file);
}

header('Content-Type: image/png');
header('Cache-Control: public, max-age=604800');
header('Content-Length: ' . filesize($file));
readfile($file);
