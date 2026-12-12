<?php
/**
 * 媒体元数据（相册分组 / alt 文本）
 * GET  /api/media.php                 {ok, albums:{album:[code...]}, meta:{code:{album,alt}}}
 * POST /api/media.php {code, album, alt}   管理员：设置单张
 * POST /api/media.php {action:'bulk', items:[{code,album,alt}...]}  管理员：批量
 * 存储 private/file_media.json
 */
require __DIR__ . '/bootstrap.php';

$F = dirname(__DIR__) . '/private/file_media.json';

function md_read() {
    global $F;
    if (!is_readable($F)) { return array(); }
    $j = json_decode((string) @file_get_contents($F), true);
    return is_array($j) ? $j : array();
}
function md_write($j) {
    global $F;
    $tmp = $F . '.tmp';
    @file_put_contents($tmp, json_encode($j, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($tmp, 0640);
    if (is_file($tmp)) { @rename($tmp, $F); }
}

try {
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $data = md_read();
        $albums = array();
        foreach ($data as $code => $it) {
            $al = isset($it['album']) && $it['album'] !== '' ? $it['album'] : '未分组';
            if (!isset($albums[$al])) { $albums[$al] = array(); }
            $albums[$al][] = $code;
        }
        json_out(array('ok' => true, 'meta' => $data, 'albums' => $albums));
    }

    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true);
    if (!is_array($d)) { $d = $_POST; }
    if (!admin_authed_body($d)) { json_err('需要管理员权限', 403); }
    $data = md_read();

    $set = function ($code, $album, $alt) use (&$data) {
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $code);
        if ($code === '') { return; }
        if (!isset($data[$code])) { $data[$code] = array(); }
        $data[$code]['album'] = mb_substr(trim((string) $album), 0, 40);
        $data[$code]['alt'] = mb_substr(trim((string) $alt), 0, 120);
    };

    if (isset($d['action']) && $d['action'] === 'del') {
        $code = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($d['code'] ?? ''));
        if ($code !== '' && isset($data[$code])) { unset($data[$code]); md_write($data); }
        json_out(array('ok' => true, 'count' => count($data)));
    }

    if (isset($d['action']) && $d['action'] === 'bulk' && isset($d['items']) && is_array($d['items'])) {
        foreach ($d['items'] as $it) {
            if (!is_array($it)) { continue; }
            $set($it['code'] ?? '', $it['album'] ?? '', $it['alt'] ?? '');
        }
    } else {
        $set($d['code'] ?? '', $d['album'] ?? '', $d['alt'] ?? '');
    }
    md_write($data);
    json_out(array('ok' => true, 'count' => count($data)));
} catch (Throwable $e) {
    json_err('服务器错误', 500);
}
