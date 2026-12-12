<?php
/**
 * 名片背景音乐 · 管理接口
 * GET  /api/music.php                 -> {ok, list:[{name,f,dur}], current}
 * POST {action:'set', index:N}        -> 设为当前曲（-1 = 关闭音乐）
 * POST {action:'del', index:N}        -> 删除（连带删文件）
 * POST {action:'rename', index:N, name:'...'}
 * 上传走 /api/music_upload.php
 */
require __DIR__ . '/bootstrap.php';

$DBF = dirname(__DIR__) . '/private/music_index.json';
$DIR = '/home/music';

function mus_read() {
    global $DBF;
    if (!is_readable($DBF)) { return array('list' => array(), 'current' => -1); }
    $j = json_decode((string) @file_get_contents($DBF), true);
    if (!is_array($j)) { return array('list' => array(), 'current' => -1); }
    if (!isset($j['list']) || !is_array($j['list'])) { $j['list'] = array(); }
    if (!isset($j['current'])) { $j['current'] = -1; }
    return $j;
}
function mus_write($j) {
    global $DBF;
    @file_put_contents($DBF . '.tmp', json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($DBF . '.tmp', 0640);
    @rename($DBF . '.tmp', $DBF);
}

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'GET') {
    $j = mus_read();
    $out = array();
    foreach ($j['list'] as $it) {
        $out[] = array('name' => $it['name'], 'f' => $it['f'], 'dur' => isset($it['dur']) ? $it['dur'] : 0,
                       'size' => isset($it['s']) ? (int) $it['s'] : 0);
    }
    json_out(array('ok' => true, 'list' => $out, 'current' => (int) $j['current']));
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }
$s = isset($data['secret']) ? (string) $data['secret'] : '';
if (!admin_authed() && ($s === '' || !hash_equals(ADMIN_SECRET, $s))) { json_err('需要管理员登录', 403); }

$action = isset($data['action']) ? (string) $data['action'] : '';
$j = mus_read();
$n = count($j['list']);

if ($action === 'set') {
    $i = (int) $data['index'];
    if ($i < -1 || ($i >= 0 && $i >= $n)) { json_err('序号无效'); }
    $j['current'] = $i;
    mus_write($j);
    json_out(array('ok' => true, 'current' => $i));
}
if ($action === 'del') {
    $i = (int) $data['index'];
    if ($i < 0 || $i >= $n) { json_err('序号无效'); }
    $f = $j['list'][$i]['f'];
    @unlink('/home/music/' . $f);
    array_splice($j['list'], $i, 1);
    if ((int) $j['current'] === $i) { $j['current'] = $j['list'] ? 0 : -1; }
    elseif ((int) $j['current'] > $i) { $j['current']--; }
    mus_write($j);
    json_out(array('ok' => true, 'count' => count($j['list'])));
}
if ($action === 'move') {
    $from = isset($data['from']) ? (int) $data['from'] : -1;
    $to   = isset($data['to']) ? (int) $data['to'] : -1;
    $n = count($j['list']);
    if ($from >= 0 && $from < $n && $to >= 0 && $to < $n && $from !== $to) {
        $item = array_splice($j['list'], $from, 1);
        array_splice($j['list'], $to, 0, $item);
        /* 当前曲目索引跟着走 */
        if ((int) $j['current'] === $from) { $j['current'] = $to; }
        elseif ($from < (int) $j['current'] && $to >= (int) $j['current']) { $j['current'] = (int) $j['current'] - 1; }
        elseif ($from > (int) $j['current'] && $to <= (int) $j['current']) { $j['current'] = (int) $j['current'] + 1; }
        mus_write($j);
    }
    json_out(array('ok' => true));
}
if ($action === 'rename') {
    $i = (int) $data['index'];
    $name = clean_text(isset($data['name']) ? $data['name'] : '', 60);
    if ($i < 0 || $i >= $n || $name === '') { json_err('参数无效'); }
    $j['list'][$i]['name'] = $name;
    mus_write($j);
    json_out(array('ok' => true));
}
json_err('未知 action');
