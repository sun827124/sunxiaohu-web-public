<?php
/**
 * 站点公告（v2：支持历史多条）
 * POST /api/announce.php {text, until}       新增/更新一条（管理员）
 * POST /api/announce.php {action:'del', id}  删除某条
 * GET  /api/announce.php                     列表（管理员）
 * 公开读取走 api/pub.php?type=announce
 */
require __DIR__ . '/bootstrap.php';

$F = dirname(__DIR__) . '/private/announce.json';

function ann_read() {
    global $F;
    if (!is_readable($F)) { return array('list' => array()); }
    $j = json_decode((string) @file_get_contents($F), true);
    if (!is_array($j)) { return array('list' => array()); }
    /* 兼容旧格式（单条） */
    if (!isset($j['list'])) {
        $one = array();
        if (!empty($j['text'])) {
            $one[] = array('id' => (int) ($j['id'] ?? 1), 'text' => $j['text'],
                           'until' => (int) ($j['until'] ?? 0), 'at' => $j['at'] ?? '');
        }
        return array('list' => $one);
    }
    return $j;
}
function ann_write($j) {
    global $F;
    $tmp = $F . '.tmp';
    @file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_UNICODE));
    @chmod($tmp, 0640);
    if (is_file($tmp)) { @rename($tmp, $F); }
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }

$j = ann_read();
$list = isset($j['list']) && is_array($j['list']) ? $j['list'] : array();

$isPost = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] === 'POST' : true;

if (!$isPost) {
    if (!admin_authed()) { json_err('需要管理员权限', 403); }
    json_out(array('ok' => true, 'list' => $list));
}

if (!admin_authed_body($data)) { json_err('需要管理员权限', 403); }

$action = isset($data['action']) ? (string) $data['action'] : 'save';

if ($action === 'del') {
    $id = isset($data['id']) ? (int) $data['id'] : 0;
    $list = array_values(array_filter($list, function ($x) use ($id) {
        return (int) ($x['id'] ?? 0) !== $id;
    }));
    ann_write(array('list' => $list));
    json_out(array('ok' => true, 'left' => count($list)));
}

$text = clean_text(isset($data['text']) ? $data['text'] : '', 300);
$until = isset($data['until']) ? (int) $data['until'] : 0;
$id = isset($data['id']) ? (int) $data['id'] : 0;

if ($text === '') {
    /* 传空 = 清空全部 */
    ann_write(array('list' => array()));
    json_out(array('ok' => true, 'list' => array()));
}

$nextId = 1;
foreach ($list as $x) { $nextId = max($nextId, (int) ($x['id'] ?? 0) + 1); }

if ($id > 0) {
    foreach ($list as $k => $x) {
        if ((int) ($x['id'] ?? 0) === $id) {
            $list[$k]['text'] = $text;
            $list[$k]['until'] = $until;
            $list[$k]['at'] = date('Y-m-d H:i:s');
            break;
        }
    }
} else {
    $list[] = array('id' => $nextId, 'text' => $text, 'until' => $until,
                    'at' => date('Y-m-d H:i:s'));
}
/* 最多保留 30 条 */
$list = array_slice($list, -30);
ann_write(array('list' => $list));
json_out(array('ok' => true, 'list' => $list));
