<?php
/**
 * 心跳条目管理（管理员）：删除 = 从数据里清掉 + 进屏蔽名单
 * 手机 MacroDroid 会持续上报全部前台应用，所以删除必须配屏蔽，
 * 否则 10 秒后又被上报回来。unhide 可撤销。
 *
 * POST {action:'hide'|'unhide'|'purge', game:<key>}   （secret 或 Cookie）
 * GET  返回 {ok, hidden:[...]}
 * 存储 private/hb_hidden.json（www-data:www-data 640）
 */
require __DIR__ . '/bootstrap.php';

$HF = dirname(__DIR__) . '/private/hb_hidden.json';
$HBF = dirname(__DIR__) . '/private/heartbeat.json';
$STF = dirname(__DIR__) . '/api/game_status.json';

function hbh_read() {
    global $HF;
    if (!is_readable($HF)) { return array(); }
    $j = json_decode((string) @file_get_contents($HF), true);
    return is_array($j) ? $j : array();
}
function hbh_write($list) {
    global $HF;
    $tmp = $HF . '.tmp';
    @file_put_contents($tmp, json_encode($list, JSON_UNESCAPED_UNICODE));
    @chmod($tmp, 0640);
    if (is_file($tmp)) { @rename($tmp, $HF); }
}
function hb_drop($key) {
    global $HBF, $STF;
    /* heartbeat.json 去条目 */
    if (is_writable($HBF) || is_file($HBF)) {
        $hb = json_decode((string) @file_get_contents($HBF), true) ?: array();
        if (isset($hb[$key])) {
            unset($hb[$key]);
            $tmp = $HBF . '.tmp';
            @file_put_contents($tmp, json_encode($hb, JSON_UNESCAPED_UNICODE));
            @chmod($tmp, 0640);
            if (is_file($tmp)) { @rename($tmp, $HBF); }
        }
    }
    /* game_status.json 去 provider */
    $st = json_decode((string) @file_get_contents($STF), true) ?: array();
    if (isset($st['providers'][$key])) {
        unset($st['providers'][$key]);
        $tmp = $STF . '.tmp';
        @file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($tmp, 0644);
        if (is_file($tmp)) { @rename($tmp, $STF); }
    }
}

try {
    $isPost = isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
    $d = array();
    if ($isPost) {
        $raw = file_get_contents('php://input');
        $d = json_decode($raw, true);
        if (!is_array($d)) { $d = $_POST; }
    }
    if (!$isPost) {
        if (!admin_authed()) { json_err('需要管理员权限', 403); }
        json_out(array('ok' => true, 'hidden' => hbh_read()));
    }
    if (!admin_authed_body($d)) { json_err('需要管理员权限', 403); }

    $action = (string) ($d['action'] ?? '');
    $game = preg_replace('/[^a-z0-9_]/', '', (string) ($d['game'] ?? ''));
    if ($game === '') { json_err('参数错误'); }

    $hidden = hbh_read();
    if (!isset($hidden['keys']) || !is_array($hidden['keys'])) {
        $hidden = array('keys' => (is_array($hidden) ? array_fill_keys(array_values($hidden), '') : array()));
    }
    if ($action === 'hide') {
        $hidden['keys'][$game] = trim((string) ($d['name'] ?? ''));
        hbh_write($hidden);
        hb_drop($game);
        json_out(array('ok' => true, 'hidden' => $hidden));
    }
    if ($action === 'unhide') {
        unset($hidden['keys'][$game]);
        hbh_write($hidden);
        json_out(array('ok' => true, 'hidden' => $hidden));
    }
    if ($action === 'purge') {
        /* 只删这一次数据，不进屏蔽名单（手机下次上报会再来） */
        hb_drop($game);
        json_out(array('ok' => true));
    }
    json_err('参数错误');
} catch (Throwable $e) {
    json_err('服务器错误', 500);
}
