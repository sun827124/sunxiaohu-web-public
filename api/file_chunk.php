<?php
/**
 * 文件库 · 分块上传（2026-11-29）
 *
 * 为什么要有这个：单个 2GB 的 XHR 在弱网/切后台/手机断流时一失败就全废，
 * 而且 nginx 的 client_max_body_size 与 PHP 的 post_max_size 必须为「最大单文件」
 * 一起抬到 2GB，任何一层配错就整条链路不通。分块把大文件切成固定大小的小请求，
 * 每块独立重试、可续传，服务端限制也只需容纳「一块」。
 *
 * 协议（全部 POST multipart，除非注明）：
 *   POST action=init    name, size, note?, exp_days?, pv?
 *        → {ok, id, chunk_size, total}
 *   POST action=chunk   id, index, chunk=<文件块>
 *        → {ok, index, done, total}
 *   POST action=finish  id
 *        → {ok, list:[…与 file_upload.php 同结构…], count, total}
 *   POST action=abort   id
 *        → {ok}
 *   GET  action=status&id=…
 *        → {ok, id, name, size, chunk_size, total, parts:[已收到的块序号]}
 *        客户端据此跳过已传的块（断点续传）
 *
 * 存储：
 *   /home/files/.parts/<id>.<index>    临时块（拼完即删）
 *   private/chunk_uploads/<id>.json    会话元数据（24h 过期自动清）
 *
 * 鉴权与配额完全复用 file_store.php，与直传端点一致：
 *   号主 = Cookie / secret / 头；访客 = allow_public 开关 + 每 IP 每日次数。
 *   ⚠ 配额只在 finish 真正落盘成功后 +1 —— init/chunk 失败不消耗次数。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$META_DIR = FS_BASE . '/private/chunk_uploads';
$admin = fstore_auth();
$cfg   = fstore_cfg();
$ip    = fstore_ip();
$csize = fstore_chunk_size($cfg);

$action = '';
foreach (array('action', 'a') as $k) {
    if (isset($_POST[$k])) { $action = (string) $_POST[$k]; break; }
    if (isset($_GET[$k]))  { $action = (string) $_GET[$k]; break; }
}

function ch_ok($a)  { fstore_json($a); }
function ch_err($msg, $code = 400) { fstore_json(array('ok' => false, 'error' => $msg), $code); }

function ch_id($raw) {
    $s = preg_replace('/[^a-z0-9]/', '', strtolower((string) $raw));
    return (strlen($s) >= 16 && strlen($s) <= 64) ? $s : '';
}

function ch_meta_path($id) { global $META_DIR; return $META_DIR . '/' . $id . '.json'; }

function ch_meta_load($id) {
    $p = ch_meta_path($id);
    if (!is_readable($p)) { return null; }
    $j = json_decode((string) @file_get_contents($p), true);
    return is_array($j) ? $j : null;
}

/** 会话元数据「读-改-写」事务：并发块请求不会互相覆盖 parts 列表 */
function ch_meta_tx($id, $fn) {
    $p = ch_meta_path($id);
    $lk = @fopen($p . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $j = null;
    if (is_readable($p)) { $t = json_decode((string) @file_get_contents($p), true); if (is_array($t)) { $j = $t; } }
    $out = $fn($j);
    if (is_array($j)) {
        @file_put_contents($p . '.tmp', json_encode($j, JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($p . '.tmp', 0640);
        @rename($p . '.tmp', $p);
    }
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
    return $out;
}

function ch_part_path($id, $i) { return FS_PARTS . '/' . $id . '.' . $i; }

function ch_purge($id) {
    global $META_DIR;
    @unlink(ch_meta_path($id));
    @unlink(ch_meta_path($id) . '.lock');
    foreach ((array) @glob(FS_PARTS . '/' . $id . '.*') as $f) { @unlink($f); }
}

/** 清掉 24 小时没动静的会话（不扫全盘：只在目录里条目较多时做一次） */
function ch_gc() {
    global $META_DIR;
    $now = time();
    $n = 0;
    foreach ((array) @glob($META_DIR . '/*.json') as $f) {
        if (++$n > 200) { break; }
        if ($now - (int) @filemtime($f) > 86400) {
            $id = basename($f, '.json');
            ch_purge($id);
        }
    }
}

if (!is_dir($META_DIR)) { @mkdir($META_DIR, 02770, true); }
if (!is_dir(FS_PARTS))   { @mkdir(FS_PARTS, 02770, true); }

/* ---------------- status（GET，用于续传） ---------------- */
if ($action === 'status') {
    $id = ch_id(isset($_GET['id']) ? $_GET['id'] : (isset($_POST['id']) ? $_POST['id'] : ''));
    if ($id === '') { ch_err('缺少 id'); }
    $m = ch_meta_load($id);
    if (!$m) { ch_err('上传会话不存在或已过期', 404); }
    if ((string) $m['ip'] !== $ip && !$admin) { ch_err('上传会话不存在或已过期', 404); }
    ch_ok(array('ok' => true, 'id' => $id, 'name' => $m['name'], 'size' => (int) $m['size'],
        'chunk_size' => (int) $m['csize'], 'total' => (int) $m['total'],
        'parts' => array_values(array_map('intval', (array) $m['parts']))));
}

/* ---------------- init ---------------- */
if ($action === 'init') {
    $deny = fstore_gate($cfg, $admin);
    if ($deny) { ch_err($deny['error'], $deny['status']); }
    $bad = fstore_storage_ok($cfg);
    if ($bad) { ch_err($bad, 507); }

    $name = isset($_POST['name']) ? (string) $_POST['name'] : '';
    $size = isset($_POST['size']) ? (int) $_POST['size'] : 0;
    if ($size <= 0) { ch_err('文件大小不合法'); }
    if ($size > (int) $cfg['max_size']) {
        ch_err('大小超出上限（' . round($cfg['max_size'] / 1048576) . 'MB）');
    }
    $guest_cap = $admin ? 0 : max(0, (int) $cfg['guest_max_size']);
    if ($guest_cap > 0 && $size > $guest_cap) {
        ch_err('访客单文件上限 ' . round($guest_cap / 1048576) . 'MB，再大的请找号主');
    }

    ch_gc();

    $id = bin2hex(random_bytes(12));
    $total = (int) ceil($size / $csize);
    if ($total < 1) { $total = 1; }
    if ($total > 20000) { ch_err('分块数过多，请调大 chunk_size'); }

    $meta = array(
        'id' => $id,
        'name' => $name,
        'note' => isset($_POST['note']) ? (string) $_POST['note'] : '',
        'exp_days' => isset($_POST['exp_days']) ? max(0, (int) $_POST['exp_days']) : 0,
        'pv' => isset($_POST['pv']) ? (string) $_POST['pv'] : 'pub',
        /* 【2026-12-09】四库归属 + 自定义短链（仅号主；访客一律 auto + 随机码）
           lib=auto 由 fstore_ingest 按扩展名归类：md→doc、网页/脚本→run、其余→self */
        'lib' => ($admin && isset($_POST['lib'])) ? (string) $_POST['lib'] : 'auto',
        'code' => ($admin && isset($_POST['code'])) ? (string) $_POST['code'] : '',
        'size' => $size,
        'csize' => $csize,
        'total' => $total,
        'parts' => array(),
        'ip' => $ip,
        'admin' => $admin ? 1 : 0,
        'at' => time(),
        'updated' => time(),
    );
    @file_put_contents(ch_meta_path($id) . '.tmp', json_encode($meta, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(ch_meta_path($id) . '.tmp', 0640);
    @rename(ch_meta_path($id) . '.tmp', ch_meta_path($id));

    ch_ok(array('ok' => true, 'id' => $id, 'chunk_size' => $csize, 'total' => $total));
}

/* ---------------- chunk ---------------- */
if ($action === 'chunk') {
    $id = ch_id(isset($_POST['id']) ? $_POST['id'] : '');
    if ($id === '') { ch_err('缺少 id'); }
    $m = ch_meta_load($id);
    if (!$m) { ch_err('上传会话不存在或已过期', 404); }
    /* 访客的会话只能自己用（号主不受限，方便换设备续传） */
    if (!$admin && (string) $m['ip'] !== $ip) { ch_err('上传会话不存在或已过期', 404); }

    $index = isset($_POST['index']) ? (int) $_POST['index'] : -1;
    $total = (int) $m['total'];
    $size  = (int) $m['size'];
    $cs    = (int) $m['csize'];
    if ($index < 0 || $index >= $total) { ch_err('块序号越界（0 ~ ' . ($total - 1) . '）'); }

    if (empty($_FILES['chunk']) || $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        $e = empty($_FILES['chunk']) ? '没有收到块数据' : ('块上传失败（错误码 ' . $_FILES['chunk']['error'] . '）');
        if (!empty($_FILES['chunk']) && $_FILES['chunk']['error'] === UPLOAD_ERR_INI_SIZE) {
            $e = '块超过 PHP 上传上限（检查 nginx/PHP 配置）';
        }
        ch_err($e);
    }

    /* 每块大小必须精确匹配：非末块 = chunk_size，末块 = 剩余字节。
       不校验的话「少传一块」会被拼成截断文件却照样入库。 */
    $want = ($index === $total - 1) ? ($size - $index * $cs) : $cs;
    $got  = (int) $_FILES['chunk']['size'];
    if ($got !== $want) { ch_err('块大小不符：第 ' . $index . ' 块应为 ' . $want . ' 字节，实际 ' . $got); }

    $dst = ch_part_path($id, $index);
    $ok = @move_uploaded_file($_FILES['chunk']['tmp_name'], $dst);
    if (!$ok) { $ok = @rename($_FILES['chunk']['tmp_name'], $dst); }
    if (!$ok) { $ok = @copy($_FILES['chunk']['tmp_name'], $dst) && @unlink($_FILES['chunk']['tmp_name']); }
    if (!$ok) { ch_err('块写入失败', 500); }
    @chmod($dst, 0640);

    $done = ch_meta_tx($id, function (&$j) use ($index) {
        if (!is_array($j)) { return -1; }
        $p = array_map('intval', (array) $j['parts']);
        if (!in_array($index, $p, true)) { $p[] = $index; }
        sort($p);
        $j['parts'] = $p;
        $j['updated'] = time();
        return count($p);
    });
    if ($done < 0) { ch_purge($id); ch_err('上传会话已失效', 404); }

    ch_ok(array('ok' => true, 'index' => $index, 'done' => $done, 'total' => $total));
}

/* ---------------- finish ---------------- */
if ($action === 'finish') {
    $id = ch_id(isset($_POST['id']) ? $_POST['id'] : '');
    if ($id === '') { ch_err('缺少 id'); }
    $m = ch_meta_load($id);
    if (!$m) { ch_err('上传会话不存在或已过期', 404); }
    if (!$admin && (string) $m['ip'] !== $ip) { ch_err('上传会话不存在或已过期', 404); }

    $deny = fstore_gate($cfg, $admin);
    if ($deny) { ch_err($deny['error'], $deny['status']); }

    $total = (int) $m['total'];
    $size  = (int) $m['size'];
    $cs    = (int) $m['csize'];
    $have  = array_map('intval', (array) $m['parts']);
    $missing = array();
    for ($i = 0; $i < $total; $i++) {
        if (!in_array($i, $have, true) || !is_readable(ch_part_path($id, $i))) { $missing[] = $i; }
    }
    if ($missing) {
        ch_err('还有 ' . count($missing) . ' 块没传（' . implode(',', array_slice($missing, 0, 12)) . '）', 409);
    }

    /* 拼块：顺序写进一个临时文件，再交给统一的 ingest */
    $tmp = @tempnam(sys_get_temp_dir(), 'mnch');
    if (!$tmp) { ch_err('无法创建临时文件', 500); }
    $out = @fopen($tmp, 'wb');
    if (!$out) { @unlink($tmp); ch_err('无法写入临时文件', 500); }
    $written = 0;
    for ($i = 0; $i < $total; $i++) {
        $p = ch_part_path($id, $i);
        $in = @fopen($p, 'rb');
        if (!$in) { @fclose($out); @unlink($tmp); ch_err('第 ' . $i . ' 块读取失败', 500); }
        while (!feof($in)) {
            $buf = fread($in, 1048576);
            if ($buf === false) { break; }
            if ($buf === '') { break; }
            fwrite($out, $buf);
            $written += strlen($buf);
        }
        fclose($in);
    }
    fclose($out);
    if ($written !== $size) {
        @unlink($tmp);
        ch_err('拼接后大小不符（应为 ' . $size . '，实际 ' . $written . '），已丢弃，请重传', 500);
    }
    @chmod($tmp, 0640);

    $r = fstore_ingest($tmp, (string) $m['name'], (string) $m['note'],
                       (int) $m['exp_days'], (bool) $admin, (string) $m['pv'], $size, $cfg,
                       array('lib' => (string) (isset($m['lib']) ? $m['lib'] : 'self'),
                             'code' => (string) (isset($m['code']) ? $m['code'] : '')));
    @unlink($tmp);

    if (empty($r['ok'])) { ch_err(isset($r['error']) ? $r['error'] : '保存失败', 500); }

    /* 只有真落盘成功才扣配额（旧直传端点是解析文件之前就扣，空请求也算次数） */
    if (!$admin) { fstore_quota_bump($ip); }
    ch_purge($id);

    ch_ok(array('ok' => true, 'list' => array($r['item']), 'errors' => array(),
        'count' => 1, 'total' => count(fstore_load())));
}

/* ---------------- abort ---------------- */
if ($action === 'abort') {
    $id = ch_id(isset($_POST['id']) ? $_POST['id'] : '');
    if ($id === '') { ch_err('缺少 id'); }
    $m = ch_meta_load($id);
    if ($m && !$admin && (string) $m['ip'] !== $ip) { ch_err('上传会话不存在或已过期', 404); }
    ch_purge($id);
    ch_ok(array('ok' => true));
}

ch_err('action 必须是 init/chunk/finish/abort/status');
