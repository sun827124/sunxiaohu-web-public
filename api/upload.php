<?php
/**
 * 图片上传 API（仅管理员，用于游戏图标等）
 * POST /api/upload.php?secret=...
 *   - multipart/form-data: 字段名 file
 *   - 或 JSON body: { "data": "data:image/png;base64,..." }
 *
 * 返回：{ ok:true, url:"/uploads/g_xxx.png", mime, size }
 * 说明：文件保存到站点根目录 uploads/ 下，返回根相对路径可直接作为 img src。
 */
require __DIR__ . '/bootstrap.php';

if (!is_admin()) json_err('需要管理员密钥', 403);

$ALLOWED = array(
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
);
$MAX = 2 * 1024 * 1024; /* 2MB */

$dir = __DIR__ . '/../uploads/';
if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
}
if (!is_dir($dir) || !is_writable($dir)) {
    json_err('uploads 目录不可写，请检查目录权限', 500);
}

$file = null;
$tmp  = '';
$name = '';

/* 1. multipart 文件上传 */
if (isset($_FILES['file']) && is_array($_FILES['file'])) {
    if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        json_err('文件上传失败（错误码 ' . $_FILES['file']['error'] . '）');
    }
    $file = $_FILES['file'];
    $tmp  = $file['tmp_name'];
    $name = $file['name'];
} else {
    /* 2. JSON body 中的 base64 dataURL（前端 canvas/剪贴板粘贴场景） */
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (is_array($data) && isset($data['data'])) {
        $m = null;
        if (preg_match('#^data:(image/(?:jpeg|png|gif|webp));base64,([A-Za-z0-9+/=]+)$#', $data['data'], $m)) {
            $bin = base64_decode($m[2], true);
            if ($bin !== false && strlen($bin) > 0) {
                $tmp = tempnam(sys_get_temp_dir(), 'mnup');
                file_put_contents($tmp, $bin);
                $file = array('type' => $m[1], 'size' => strlen($bin), 'name' => 'upload.' . $ALLOWED[$m[1]]);
            }
        }
    }
}

if (!$file) json_err('未收到文件（请用 multipart 字段 file 或 JSON 的 data）');

$size = (int)$file['size'];
if ($size <= 0) json_err('文件为空');
if ($size > $MAX) json_err('图片过大（最大 2MB）');

/* 用真实文件头判断类型，杜绝伪造扩展名 */
$mime = '';
if (function_exists('finfo_open')) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo) {
        $mime = finfo_file($finfo, $tmp);
        finfo_close($finfo);
    }
}
if ($mime === '' || $mime === 'application/octet-stream') {
    $mime = isset($file['type']) ? $file['type'] : '';
}
if (!isset($ALLOWED[$mime])) {
    json_err('仅支持 JPG / PNG / GIF / WebP 图片');
}
$ext = $ALLOWED[$mime];

$fname = 'g_' . substr(md5(uniqid('', true) . mt_rand()), 0, 14) . '.' . $ext;
$dest  = $dir . $fname;

$moved = false;
if (is_uploaded_file($tmp)) {
    $moved = move_uploaded_file($tmp, $dest);
} else {
    $moved = rename($tmp, $dest);
}
if (!$moved) {
    @unlink($tmp);
    json_err('保存文件失败，请检查 uploads 目录权限', 500);
}
@chmod($dest, 0644);

json_out(array(
    'ok'   => true,
    'url'  => '/uploads/' . $fname,
    'mime' => $mime,
    'size' => $size,
));
