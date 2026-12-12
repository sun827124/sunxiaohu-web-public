<?php
/**
 * 短链跳转器（2026-12-09，E2）
 *
 * 和「文件短链」不是一回事：
 *   /d/<code>  → 指向站内一个**文件**
 *   /go/<name> → 指向一个**外部网址**（发出去好看，比如 sunxiaohu.top/go/gh）
 *
 * 端点：
 *   GET  /go/<name>               → 302 跳到目标（不在白名单内则 404）
 *   GET  /api/go.php?a=list       → 全部跳转（仅号主）
 *   POST /api/go.php?a=set name=<名> url=<目标> [title=<备注>]   → 新增/修改
 *   POST /api/go.php?a=del name=<名>                              → 删除
 *   GET  /api/go.php?a=hits name=<名>                             → 这个短链被点过多少次
 *
 * 安全：
 *   · 只接受 http/https 目标（拒绝 javascript:/data:/file: 等协议，否则变成 XSS 跳板）
 *   · 名字 [a-z0-9-]{2,32}
 *   · 跳转页带 no-referrer，别把本站 URL 漏给目标站
 *   · 计数走文件锁，避免并发丢数
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

define('GO_FILE', FS_BASE . '/private/go_links.json');
define('GO_HITS', FS_BASE . '/private/go_hits.json');

function go_load() {
    if (!is_readable(GO_FILE)) { return array(); }
    $j = json_decode((string) @file_get_contents(GO_FILE), true);
    return is_array($j) ? $j : array();
}
function go_save($m) {
    @file_put_contents(GO_FILE . '.tmp', json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod(GO_FILE . '.tmp', 0640);
    @rename(GO_FILE . '.tmp', GO_FILE);
}
function go_name($raw) {
    $s = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $raw));
    $s = trim($s, '-');
    return (strlen($s) >= 2 && strlen($s) <= 32) ? $s : '';
}
/** 只接受 http/https；返回规范化 URL 或 '' */
function go_url($raw) {
    $u = trim((string) $raw);
    if ($u === '' || strlen($u) > 2000) { return ''; }
    $p = @parse_url($u);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) { return ''; }
    $sch = strtolower($p['scheme']);
    if ($sch !== 'http' && $sch !== 'https') { return ''; }
    /* 拒绝带引号/换行的，防 header 注入 */
    if (preg_match('/[\x00-\x1f\x7f"\']/', $u)) { return ''; }
    return $u;
}

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_REQUEST[$k])) { $act = (string) $_REQUEST[$k]; break; }
}

/* ---------------- 跳转（公开，不走鉴权） ---------------- */
if ($act === 'go' || $act === '') {
    $n = go_name(isset($_GET['n']) ? $_GET['n'] : (isset($_GET['name']) ? $_GET['name'] : ''));
    $m = go_load();
    if ($n === '' || !isset($m[$n]) || !is_array($m[$n])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo 'not found';
        exit;
    }
    $target = (string) (isset($m[$n]['url']) ? $m[$n]['url'] : '');
    if (go_url($target) === '') {
        http_response_code(404); header('Content-Type: text/plain'); echo 'bad target'; exit;
    }

    /* 计数（带锁；失败不影响跳转） */
    $lk = @fopen(GO_HITS . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $h = array();
    if (is_readable(GO_HITS)) {
        $j = json_decode((string) @file_get_contents(GO_HITS), true);
        if (is_array($j)) { $h = $j; }
    }
    if (!isset($h[$n]) || !is_array($h[$n])) { $h[$n] = array('n' => 0, 'at' => 0); }
    $h[$n]['n'] = (int) $h[$n]['n'] + 1;
    $h[$n]['at'] = time();
    @file_put_contents(GO_HITS . '.tmp', json_encode($h, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(GO_HITS . '.tmp', 0640);
    @rename(GO_HITS . '.tmp', GO_HITS);
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }

    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header('Location: ' . $target, true, 302);
    exit;
}

/* ---------------- 以下全部仅号主 ---------------- */
if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

if ($act === 'list') {
    $m = go_load();
    $h = array();
    if (is_readable(GO_HITS)) {
        $j = json_decode((string) @file_get_contents(GO_HITS), true);
        if (is_array($j)) { $h = $j; }
    }
    $rows = array();
    foreach ($m as $n => $it) {
        $rows[] = array(
            'name' => (string) $n,
            'url'  => (string) (isset($it['url']) ? $it['url'] : ''),
            'title'=> (string) (isset($it['title']) ? $it['title'] : ''),
            'at'   => (int) (isset($it['at']) ? $it['at'] : 0),
            'hits' => (int) (isset($h[$n]['n']) ? $h[$n]['n'] : 0),
        );
    }
    usort($rows, function ($a, $b) { return $b['hits'] - $a['hits']; });
    fstore_json(array('ok' => true, 'list' => $rows, 'count' => count($rows),
        'base' => 'https://sunxiaohu.top/go/'));
}

if ($act === 'set') {
    $n = go_name(isset($_REQUEST['name']) ? $_REQUEST['name'] : '');
    $u = go_url(isset($_REQUEST['url']) ? $_REQUEST['url'] : '');
    if ($n === '') { fstore_json(array('ok' => false, 'error' => '名字只能是 2~32 位小写字母数字连字符'), 400); }
    if ($u === '') { fstore_json(array('ok' => false, 'error' => '只接受 http/https 完整地址'), 400); }
    /* 保留词：别和站内路由撞 */
    static $resv = array('api' => 1, 'd' => 1, 'v' => 1, 'p' => 1, 'go' => 1, 'admin' => 1,
        'files' => 1, 'index' => 1, 'relay' => 1, 'ai' => 1);
    if (isset($resv[$n])) { fstore_json(array('ok' => false, 'error' => '「' . $n . '」是保留词'), 400); }

    $m = go_load();
    $m[$n] = array('url' => $u,
        'title' => clean_text(isset($_REQUEST['title']) ? $_REQUEST['title'] : '', 80),
        'at' => time());
    go_save($m);
    fstore_json(array('ok' => true, 'name' => $n, 'url' => $u, 'short' => 'https://sunxiaohu.top/go/' . $n));
}

if ($act === 'del') {
    $n = go_name(isset($_REQUEST['name']) ? $_REQUEST['name'] : '');
    if ($n === '') { fstore_json(array('ok' => false, 'error' => '名字不合法'), 400); }
    $m = go_load();
    if (!isset($m[$n])) { fstore_json(array('ok' => false, 'error' => '短链不存在'), 404); }
    unset($m[$n]);
    go_save($m);
    fstore_json(array('ok' => true, 'deleted' => $n));
}

fstore_json(array('ok' => false, 'error' => 'a 必须是 go/list/set/del'), 400);
