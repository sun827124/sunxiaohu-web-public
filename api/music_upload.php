<?php
/**
 * 名片背景音乐 · 上传端（仅管理员）
 * POST multipart: file(mp3/m4a/ogg/flac/wav), name(选填，默认取文件名)
 * 存 /home/music（60G 数据盘，站点外），经 api/audio.php 流式播放。
 */
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (!admin_authed()) {
    $s = isset($_POST['secret']) ? (string) $_POST['secret'] : '';
    if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) {
        http_response_code(403);
        echo json_encode(array('ok' => false, 'error' => '需要管理员登录'));
        exit;
    }
}

$DIR = '/home/music';
$DBF = dirname(__DIR__) . '/private/music_index.json';
$MAX = 50 * 1024 * 1024;
$OK_EXT = array('mp3', 'm4a', 'ogg', 'flac', 'wav');

if (!is_dir($DIR)) { @mkdir($DIR, 02770, true); }
if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    $e = empty($_FILES['file']) ? '没有收到文件' : '上传错误码 ' . $_FILES['file']['error'];
    if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_INI_SIZE) { $e = '文件超过 PHP 上传上限（需先调 post_max_size）'; }
    echo json_encode(array('ok' => false, 'error' => $e));
    exit;
}
$f = $_FILES['file'];
if ($f['size'] <= 0 || $f['size'] > $MAX) {
    echo json_encode(array('ok' => false, 'error' => '文件大小需 1B ~ 50MB'));
    exit;
}
$ext = strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION));
if (!in_array($ext, $OK_EXT, true)) {
    echo json_encode(array('ok' => false, 'error' => '仅支持 ' . implode(' / ', $OK_EXT)));
    exit;
}

/* 真实类型校验：按内容判断，不看扩展名 */
$mime = '';
if (function_exists('finfo_open')) {
    $fi = @finfo_open(FILEINFO_MIME_TYPE);
    if ($fi) { $mime = (string) @finfo_file($fi, $f['tmp_name']); @finfo_close($fi); }
}
if (!preg_match('#^audio/|^application/ogg#i', $mime)) {
    echo json_encode(array('ok' => false, 'error' => '文件内容不是音频（' . htmlspecialchars($mime ?: '未知类型') . '）'));
    exit;
}

$name = (string) $f['name'];
$name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name);
$name = trim(preg_replace('/\.' . preg_quote($ext, '/') . '$/i', '', str_replace(array('/', '\\'), '_', $name)));
if ($name === '') { $name = '未命名'; }
if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 60, 'UTF-8'); }
if (!empty($_POST['name']) && trim((string) $_POST['name']) !== '') {
    $name = clean_text($_POST['name'], 60);
}

$store = bin2hex(random_bytes(10)) . '.' . $ext;
if (!@move_uploaded_file($f['tmp_name'], $DIR . '/' . $store)) {
    if (!@copy($f['tmp_name'], $DIR . '/' . $store)) { echo json_encode(array('ok' => false, 'error' => '写入失败')); exit; }
    @unlink($f['tmp_name']);
}
@chmod($DIR . '/' . $store, 0640);

/* 时长：ffprobe 可用则取，失败留 0 */
$dur = 0;
$pp = trim(@shell_exec('command -v ffprobe 2>/dev/null') ?: '');
if ($pp !== '') {
    $o = @shell_exec(escapeshellarg($pp) . ' -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 ' . escapeshellarg($DIR . '/' . $store) . ' 2>/dev/null');
    $dur = (int) round((float) trim((string) $o));
}
/* 服务器没有 ffprobe 时，用零依赖的纯 PHP/Python 解析器兜底 */
if ($dur <= 0) {
    $o2 = @shell_exec('/usr/bin/python3 /opt/systat/audiodur.py ' . escapeshellarg($DIR . '/' . $store) . ' 2>/dev/null');
    $dur = (int) trim((string) $o2);
}

$idx = is_readable($DBF) ? (json_decode((string) @file_get_contents($DBF), true) ?: array()) : array();
if (!isset($idx['list']) || !is_array($idx['list'])) { $idx['list'] = array(); }
if (!isset($idx['current'])) { $idx['current'] = -1; }
$idx['list'][] = array('f' => $store, 'name' => $name, 'dur' => $dur, 's' => (int) $f['size'], 'at' => time());
if ((int) $idx['current'] < 0) { $idx['current'] = count($idx['list']) - 1; }  /* 第一首自动启用 */

@file_put_contents($DBF . '.tmp', json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
@chmod($DBF . '.tmp', 0640);
@rename($DBF . '.tmp', $DBF);

echo json_encode(array('ok' => true, 'name' => $name, 'dur' => $dur,
                       'index' => count($idx['list']) - 1, 'current' => (int) $idx['current']));
