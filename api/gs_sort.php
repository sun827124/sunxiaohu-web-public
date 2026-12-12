<?php
/**
 * 状态列表手动排序 API
 * GET  /api/gs_sort.php  -> {ok, order:[...], authed:bool}
 * POST /api/gs_sort.php  {"order":["王者荣耀","三角洲行动",...]}  （需管理员）
 */
require __DIR__ . '/bootstrap.php';

$file = dirname(__DIR__) . '/private/gs_order.json';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $order = array();
    if (is_readable($file)) {
        $j = json_decode((string)@file_get_contents($file), true);
        if (is_array($j) && isset($j['order']) && is_array($j['order'])) { $order = $j['order']; }
    }
    json_out(array('ok' => true, 'order' => $order, 'authed' => admin_authed()));
}

if (!admin_authed()) { json_err('需要管理员登录', 403); }

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data) || !isset($data['order']) || !is_array($data['order'])) {
    json_err('参数错误');
}
$order = array();
foreach ($data['order'] as $x) {
    $x = clean_text($x, 40);
    if ($x !== '' && !in_array($x, $order, true)) { $order[] = $x; }
}
if (!count($order)) { json_err('order 为空'); }

$json = json_encode(array('order' => $order, 'updated' => date('c')), JSON_UNESCAPED_UNICODE);
if (@file_put_contents($file . '.tmp', $json) === false) { json_err('写入失败', 500); }
@chmod($file . '.tmp', 0660);
@rename($file . '.tmp', $file);
json_out(array('ok' => true, 'order' => $order));
