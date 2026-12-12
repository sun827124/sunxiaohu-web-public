<?php
/**
 * 服务器状态接口（仅管理员）
 * GET /api/sys_stat.php  -> 采集器产出的完整状态 JSON
 * 敏感信息（内核/服务/进程/内网磁盘），未登录一律 403。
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

$file = dirname(__DIR__) . '/private/sys_stat.json';
if (!is_readable($file)) {
    http_response_code(503);
    echo json_encode(array('ok' => false, 'error' => 'no_data', 'msg' => '采集器尚未运行'));
    exit;
}
$j = json_decode((string) @file_get_contents($file), true);
if (!is_array($j)) {
    http_response_code(500);
    echo json_encode(array('ok' => false, 'error' => 'bad_json'));
    exit;
}
$j['ok'] = true;
$age = time() - (int) @filemtime($file);
$j['age_sec'] = $age;
$j['stale'] = $age > 180;
echo json_encode($j, JSON_UNESCAPED_UNICODE);
