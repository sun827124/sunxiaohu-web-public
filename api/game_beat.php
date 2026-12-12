<?php
define('MN_CARD', true);
/**
 * 游戏心跳上报 v3：写 heartbeat.json 并即时合并进 game_status.json（页面秒级可见）
 * GET /api/game_beat.php?t=<token>&game=<key>&state=on|off[&name=<中文名>]
 */
$base = '/www/wwwroot/sunxiaohu.top';
$secret = trim((string)@file_get_contents($base . '/private/hb_token.txt'));
$game  = preg_replace('/[^a-z0-9_]/', '', (string)($_GET['game'] ?? ''));
$state = (($_GET['state'] ?? 'on') === 'off') ? 'off' : 'on';
$name  = (string)($_GET['name'] ?? '');
$name  = preg_replace('/[\x00-\x1f<>&"\\\\]/u', '', $name);
if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 24, 'UTF-8'); }
$t     = (string)($_GET['t'] ?? '');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($secret === '' || $game === '' || !hash_equals($secret, $t)) {
    http_response_code(403);
    echo json_encode(array('ok' => false, 'error' => 'auth'));
    exit;
}

/* 后台已删除（屏蔽）的应用：静默接受但不再入库，避免删了又冒出来 */
$hidF = $base . '/private/hb_hidden.json';
if (is_readable($hidF)) {
    $hid = json_decode((string) @file_get_contents($hidF), true);
    $hkMap = array();
    if (is_array($hid)) { $hkMap = (isset($hid['keys']) && is_array($hid['keys'])) ? $hid['keys'] : $hid; }
    if (array_key_exists($game, (array) $hkMap)) {
        echo json_encode(array('ok' => true, 'game' => $game, 'ignored' => 'hidden'));
        exit;
    }
}

$hbF = $base . '/private/heartbeat.json';
$hb = array();
if (is_readable($hbF)) { $hb = json_decode((string)file_get_contents($hbF), true) ?: array(); }
$entry = array('state' => $state, 'ts' => time());
if ($name !== '') { $entry['name'] = $name; }
elseif (isset($hb[$game]['name'])) { $entry['name'] = $hb[$game]['name']; }
$hb[$game] = $entry;
if (@file_put_contents($hbF . '.tmp', json_encode($hb)) === false) {
    http_response_code(500);
    echo json_encode(array('ok' => false, 'error' => 'write'));
    exit;
}
@rename($hbF . '.tmp', $hbF);
@chmod($hbF, 0660);

/* 即时合并进 game_status.json，前端 15 秒轮询即可秒级反映 */
$stF = $base . '/api/game_status.json';
$st = array('providers' => array());
if (is_readable($stF)) { $st = json_decode((string)file_get_contents($stF), true) ?: $st; }
if (!isset($st['providers'])) { $st['providers'] = array(); }
$online = ($state === 'on');
$label = (isset($entry['name']) && $entry['name'] !== '') ? $entry['name'] : $game;
$st['providers'][$game] = array(
    'ok' => true, 'status' => 'ok', 'label' => $label,
    'updated' => date('Y-m-d H:i'),
    'data' => array('online' => $online,
                    'online_text' => $online ? ('正在玩 ' . $label) : '离线',
                    'chips' => $online ? array($label) : array()),
);
$st['generated'] = date('Y-m-d H:i:s');
@file_put_contents($stF . '.tmp', json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
@rename($stF . '.tmp', $stF);
@chmod($stF, 0644);

echo json_encode(array('ok' => true, 'game' => $game, 'state' => $state));
