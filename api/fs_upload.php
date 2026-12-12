<?php
/**
 * 文件闪送 · 上传端（仅管理员）
 * POST multipart: file, exp_days(0=不过期), max(0=不限), pwd(可空)
 * 文件落到 /home/fs（60G 数据盘，站点外），索引写 private/fs_index.json
 */
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!admin_authed()) {
    $s = isset($_POST['secret']) ? (string) $_POST['secret'] : (isset($_SERVER['HTTP_X_ADMIN_SECRET']) ? (string) $_SERVER['HTTP_X_ADMIN_SECRET'] : '');
    if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) {
        http_response_code(403);
        echo json_encode(array('ok' => false, 'error' => '需要管理员登录'));
        exit;
    }
}

$STORE = '/home/fs';
$DBF   = dirname(__DIR__) . '/private/fs_index.json';
$MAX   = 2 * 1024 * 1024 * 1024;

if (!is_dir($STORE)) { @mkdir($STORE, 02770, true); }
if (!is_dir($STORE)) { echo json_encode(array('ok' => false, 'error' => '存储目录不可用')); exit; }

if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    $err = empty($_FILES['file']) ? '没有收到文件' : ('上传错误码 ' . $_FILES['file']['error']);
    if (!empty($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_INI_SIZE) { $err = '文件超过 PHP 上传上限'; }
    echo json_encode(array('ok' => false, 'error' => $err));
    exit;
}
$f = $_FILES['file'];
if ($f['size'] > $MAX || $f['size'] <= 0) {
    echo json_encode(array('ok' => false, 'error' => '文件大小不合法（0 ~ 2GB）'));
    exit;
}

$name = (string) $f['name'];
$name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name);
$name = trim(str_replace(array('/', '\\'), '_', $name));
if ($name === '') { $name = 'file'; }
if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 120, 'UTF-8'); }

/* 存盘文件名：完全由服务端生成，绝不采用用户输入 */
$store = bin2hex(random_bytes(12)) . '.bin';
$tmp = $f['tmp_name'];
if (!@rename($tmp, $STORE . '/' . $store)) {
    if (!@copy($tmp, $STORE . '/' . $store)) { echo json_encode(array('ok' => false, 'error' => '写入失败')); exit; }
    @unlink($tmp);
}
@chmod($STORE . '/' . $store, 0640);

$mime = 'application/octet-stream';
if (function_exists('finfo_open')) {
    $fi = @finfo_open(FILEINFO_MIME_TYPE);
    if ($fi) { $m = @finfo_file($fi, $STORE . '/' . $store); if ($m) { $mime = $m; } @finfo_close($fi); }
}
/* 绝不以原类型内联渲染 HTML/SVG（防存储型 XSS），一律强制下载 */
if (preg_match('#^text/html|^image/svg|^application/xhtml#i', $mime)) { $mime = 'application/octet-stream'; }

$code = '';
$idx = is_readable($DBF) ? (json_decode((string) @file_get_contents($DBF), true) ?: array()) : array();
$alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
do { $code = ''; for ($i = 0; $i < 7; $i++) { $code .= $alpha[random_int(0, strlen($alpha) - 1)]; } } while (isset($idx[$code]));

$days = isset($_POST['exp_days']) ? (int) $_POST['exp_days'] : 7;
$maxn = isset($_POST['max']) ? max(0, (int) $_POST['max']) : 0;
$pwd  = isset($_POST['pwd']) ? trim((string) $_POST['pwd']) : '';
$pwd  = preg_replace('/[\x00-\x1f\x7f]/u', '', $pwd);
if (function_exists('mb_substr')) { $pwd = mb_substr($pwd, 0, 32, 'UTF-8'); }

$idx[$code] = array(
    'f' => $store, 'n_name' => $name, 's' => (int) $f['size'], 'mime' => $mime,
    'n' => 0, 'max' => $maxn,
    'exp' => $days > 0 ? time() + $days * 86400 : 0,
    'p' => $pwd === '' ? '' : $pwd,
    'c_at' => time(), 'ip' => client_ip(),
);
if (@file_put_contents($DBF . '.tmp', json_encode($idx, JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
    @unlink($STORE . '/' . $store);
    echo json_encode(array('ok' => false, 'error' => '索引写入失败'));
    exit;
}
@chmod($DBF . '.tmp', 0640);
@rename($DBF . '.tmp', $DBF);

$url = 'https://sunxiaohu.top/f/' . $code;
echo json_encode(array('ok' => true, 'code' => $code, 'url' => $url, 'name' => $name, 'size' => (int) $f['size']));
