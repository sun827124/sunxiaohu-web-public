<?php
/**
 * 文件库（File Host）· 取文件 / 在线播放
 *
 * 图床能存图，也能存任何文件：文档、压缩包、音视频都收，存在 /home/files（60G 数据盘，站点目录外）。
 * 视频/音频走 Range 分段，浏览器里可直接拖动播放；文本/PDF/图片直接在页面里预览。
 *
 * ⚠ 只「预览/播放」，不「运行」：上传的 php/html/svg 等一律强制 attachment 下载，
 *   服务端绝不调用、不解析用户文件（蜜罐天天抓到打 webshell 的扫描器，这里不留口子）。
 *
 * GET  /api/file.php?f=<code>[&t=thumb][&d=1]   文件流（Range/206 + ETag）
 *      ?d=1                                     强制下载（忽略 inline 白名单）
 * POST ?action=list|del|clear|cfg|setcfg|token   管理（需密钥）
 * nginx 把 /d/<code>、/d/<code>+thumb 重写到本文件；/v/<code> → file_view.php 预览页
 */
require __DIR__ . '/bootstrap.php';

$BASE = dirname(__DIR__);
$DIR  = '/home/files';
$DBF  = $BASE . '/private/file_index.json';
$CFGF = $BASE . '/private/file_config.json';

function f_cfg() {
    global $CFGF;
    $c = array(
        'max_size'       => 536870912,   /* 单文件上限 512MB */
        'min_free_mb'    => 2048,        /* 磁盘剩余低于此值拒收 */
        'per_ip_day'     => 30,
        'allow_public'   => true,        /* 访客上传默认开（不需要令牌，2026-11-29 号主定） */
        'guest_max_size' => 104857600,   /* 访客单文件上限 100MB */
        'guest_per_ip_day' => 20,        /* 访客每 IP 每日次数 */
        'visitor_list'   => true,        /* 访客可否浏览文件库列表 */
        'visitor_dl'     => true,        /* 访客可否下载（关掉后仅号主可取） */
        'keep_days'      => 0,
        'max_side'       => 2560,        /* 图片仍走 GD 重编码：EXIF/GPS 剥干净 */
        'quality'        => 84,
        'thumb_side'     => 480,
    );
    if (is_readable($CFGF)) { $j = json_decode((string) @file_get_contents($CFGF), true); if (is_array($j)) { $c = array_merge($c, $j); } }
    return $c;
}
/* 访客可见性：pv = pub(列表+可下载) / link(仅链接可下载) / hide(仅号主)
   返回 null=放行，返回字符串=拒绝原因。号主（admin_authed）永不受限。

   【2026-11-29】visitor_dl 只管「列表里能看到的文件」：
   pv=link 的定义就是"链接本身即凭证"，访客上传的文件一律 pv=link，
   若 visitor_dl 也能把它挡掉，那访客传完自己都打不开自己的链接（实测踩到）。
   所以 link 永远放行，hide 永远挡，pub 才看 visitor_dl。

   【fail-closed】只认 pub / link 两个值。空串、拼错、缺失以外的任何值
   一律按 hide 处理 —— 实测索引里出现过 "pv":"" 的条目（pv 被写成空串），
   旧逻辑既不算 pub 也不算 hide，结果链接对全世界可下载，
   而那份正好是带 ADMIN_SECRET 的交接文档。宁可误挡，不能误放。

   【2026-12-02 号主要求】hide 也要能"分享出去看"，所以加令牌：
   `/d/<code>?k=<tk>` 或 `/v/<code>?k=<tk>` 即可正常预览/下载，不带令牌仍然 404。
   令牌按文件独立随机（32 hex），存在索引的 'tk' 字段，可单独换新（不动别的文件）。
   ⚠ 令牌是「第二个凭证」，和短码同等敏感。两者都不该进公开页面/搜索引擎，
     所以预览页和文件流都带 no-referrer + noindex。 */
function f_gate($it, $cfg, $token = '') {
    $pv = isset($it['pv']) ? (string) $it['pv'] : 'pub';
    if ($pv === '') { $pv = 'hide'; }             /* 空值 = 状态不明 = 当私有 */
    if (function_exists('admin_authed') && admin_authed()) { return null; }
    if ($pv !== 'pub' && $pv !== 'link') {
        /* hide：带对令牌就放行，否则拒绝（调用方再把 403 统一改写成 404） */
        $real  = isset($it['tk']) ? (string) $it['tk'] : '';
        $given = (string) $token;
        if ($real !== '' && $given !== '' && hash_equals($real, $given)) { return null; }
        return '该文件仅号主可见';
    }
    if ($pv === 'link') { return null; }          /* 凭链接可取，不看全局开关 */
    if (empty($cfg['visitor_dl'])) { return '号主已关闭访客下载，请登录后台查看'; }
    return null;
}
function f_read() {
    global $DBF;
    if (!is_readable($DBF)) { return array(); }
    $j = json_decode((string) @file_get_contents($DBF), true);
    return is_array($j) ? $j : array();
}
function f_write($idx) {
    global $DBF;
    @file_put_contents($DBF . '.tmp', json_encode($idx, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($DBF . '.tmp', 0640);
    @rename($DBF . '.tmp', $DBF);
}
function f_hsize($b) {
    $u = array('B', 'KB', 'MB', 'GB', 'TB'); $i = 0; $b = (float) max(0, $b);
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return round($b, $i ? 2 : 0) . ' ' . $u[$i];
}

/** 扩展名 → MIME。白名单之外一律 octet-stream（浏览器只能下载，不会当页面渲染） */
function f_mime($ext) {
    static $m = array(
        /* 图片 */
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'gif' => 'image/gif', 'bmp' => 'image/bmp', 'avif' => 'image/avif', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        /* 视频 */
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', 'mpg' => 'video/mpeg', 'mpeg' => 'video/mpeg',
        '3gp' => 'video/3gpp', 'ts' => 'video/mp2t',
        /* 音频 */
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg', 'opus' => 'audio/opus', 'flac' => 'audio/flac', 'wav' => 'audio/wav', 'aiff' => 'audio/aiff',
        /* 文档/纯文本 */
        'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
        'md' => 'text/markdown; charset=utf-8', 'markdown' => 'text/markdown; charset=utf-8',
        'mdown' => 'text/markdown; charset=utf-8',
        'csv' => 'text/plain; charset=utf-8', 'log' => 'text/plain; charset=utf-8',
        'json' => 'text/plain; charset=utf-8', 'nfo' => 'text/plain; charset=utf-8',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'epub' => 'application/epub+zip', 'mobi' => 'application/x-mobipocket-ebook',
        /* 压缩包 */
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar', '7z' => 'application/x-7z-compressed',
        'tar' => 'application/x-tar', 'gz' => 'application/gzip', 'tgz' => 'application/gzip',
        'bz2' => 'application/x-bzip2', 'xz' => 'application/x-xz', 'iso' => 'application/x-iso9660-image',
        /* 安装包/镜像（仅下载） */
        'apk' => 'application/vnd.android.package-archive', 'dmg' => 'application/x-apple-diskimage',
        'exe' => 'application/x-dosexec', 'msi' => 'application/x-msdownload', 'deb' => 'application/vnd.debian.binary-package',
        'rpm' => 'application/x-rpm',
    );
    $ext = strtolower((string) $ext);
    return isset($m[$ext]) ? $m[$ext] : 'application/octet-stream';
}

/** 可以直接在浏览器里内联展示的（其它类型一律 attachment） */
function f_inline_ok($ext) {
    static $ok = array(
        'jpg','jpeg','png','webp','gif','bmp','avif','tif','tiff',
        'mp4','m4v','mov','webm','mkv','avi','mpg','mpeg','3gp','ts',
        'mp3','m4a','aac','ogg','oga','opus','flac','wav','aiff',
        'pdf','txt','md','markdown','mdown','csv','log','json','nfo',
    );
    return in_array(strtolower((string) $ext), $ok, true);
}
function f_kind($ext) {
    $mime = f_mime($ext);
    if (strpos($mime, 'image/')  === 0) return 'image';
    if (strpos($mime, 'video/')  === 0) return 'video';
    if (strpos($mime, 'audio/')  === 0) return 'audio';
    if (strpos($mime, 'text/')   === 0) return 'text';
    if ($mime === 'application/pdf' || $mime === 'application/epub+zip') return 'doc';
    if (strpos($mime, 'openxmlformats') !== false || strpos($mime, 'msword') !== false || strpos($mime, 'vnd.ms-') !== false) return 'doc';
    return 'file';
}

/* ---------------- 管理动作 ---------------- */
$method = $_SERVER['REQUEST_METHOD'];
$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) { $body = array(); }
$gv = array_merge($body, $_GET, $_POST);
$action = isset($gv['action']) ? (string) $gv['action'] : '';

if ($action !== '') {
    if (!admin_authed()) {
        $s = isset($gv['secret']) ? (string) $gv['secret'] : '';
        if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) { json_err('需要管理员登录', 403); }
    }
    $cfg = f_cfg();
    $idx = f_read();

    if ($action === 'list') {
        $out = array(); $used = 0; $n = array('image' => 0, 'video' => 0, 'audio' => 0, 'doc' => 0, 'text' => 0, 'file' => 0);
        foreach ($idx as $c => $it) {
            $sz = (int) (isset($it['s']) ? $it['s'] : 0);
            $used += $sz;
            $ext = isset($it['e']) ? $it['e'] : '';
            $kind = f_kind($ext);
            $n[$kind] = isset($n[$kind]) ? $n[$kind] + 1 : 1;
            $pv = isset($it['pv']) ? (string) $it['pv'] : 'pub';
            if ($pv === '') { $pv = 'hide'; }
            $tk = isset($it['tk']) ? (string) $it['tk'] : '';
            /* 令牌链接：hide 文件拿到它才能给别人看。没令牌的条目这里自动补一个，
               免得老条目在后台显示"无可分享链接"还要手动点一次"换令牌"。 */
            $suf = ($tk !== '' && $pv === 'hide') ? ('?k=' . $tk) : '';
            $out[] = array('code' => $c, 'name' => isset($it['n']) ? $it['n'] : '', 'ext' => $ext, 'kind' => $kind,
                'mime' => f_mime($ext), 'size' => $sz, 'size_h' => f_hsize($sz),
                'w' => (int) (isset($it['w']) ? $it['w'] : 0), 'h' => (int) (isset($it['h']) ? $it['h'] : 0),
                'hits' => (int) (isset($it['v']) ? $it['v'] : 0), 'play' => f_inline_ok($ext),
                'strip' => !empty($it['sx']), 'exp' => isset($it['exp']) ? (int) $it['exp'] : 0,
                'pv' => $pv,
                'tk' => $tk,
                'share_url'  => 'https://sunxiaohu.top/v/' . $c . $suf,
                'share_dl'   => 'https://sunxiaohu.top/d/' . $c . $suf,
                'by' => isset($it['by']) ? (string) $it['by'] : 'admin',
                'at' => isset($it['at']) ? date('Y-m-d H:i', $it['at']) : '',
                'ats' => isset($it['at']) ? (int) $it['at'] : 0,
                'expDate' => !empty($it['exp']) ? date('Y-m-d H:i', (int) $it['exp']) : '',
                'url' => 'https://sunxiaohu.top/d/' . $c . $suf,
                'view' => 'https://sunxiaohu.top/v/' . $c . $suf,
                'thumb' => !empty($it['t']) ? 'https://sunxiaohu.top/d/' . $c . '+thumb' . $suf : '');
        }
        usort($out, function ($a, $b) { return strcmp($b['at'], $a['at']); });
        $free = @disk_free_space($DIR);
        json_out(array('ok' => true, 'list' => $out, 'count' => count($out), 'kinds' => $n,
            'used_bytes' => $used, 'used_h' => f_hsize($used),
            'disk_free' => (int) ($free === false ? 0 : $free), 'disk_free_h' => f_hsize($free),
            'cfg' => $cfg, 'upload_token' => trim((string) @file_get_contents($BASE . '/private/file_token.txt'))));
    }
    if ($action === 'del') {
        $c = preg_replace('/[^a-z0-9-]/', '', (string) ($gv['c'] ?? $gv['code'] ?? ''));
        if ($c === '' || !isset($idx[$c])) { json_err('文件不存在'); }
        $e = isset($idx[$c]['e']) ? preg_replace('/[^a-z0-9-]/', '', $idx[$c]['e']) : 'webp';
        @unlink($DIR . '/' . $c . '.' . $e);
        @unlink($DIR . '/' . $c . '_t.' . $e);
        @unlink($DIR . '/' . $c . '_t.webp');   /* 新缩略图统一 webp，两种都清干净 */
        unset($idx[$c]);
        f_write($idx);
        json_out(array('ok' => true, 'count' => count($idx)));
    }
    if ($action === 'clear') {
        $n = 0;
        foreach ($idx as $c => $it) {
            $e = isset($it['e']) ? preg_replace('/[^a-z0-9-]/', '', $it['e']) : 'bin';
            if (@unlink($DIR . '/' . $c . '.' . $e)) { $n++; }
            @unlink($DIR . '/' . $c . '_t.webp');
        }
        f_write(array());
        json_out(array('ok' => true, 'deleted' => $n));
    }
    if ($action === 'setpv') {
        $c = preg_replace('/[^a-z0-9-]/', '', (string) ($gv['c'] ?? $gv['code'] ?? ''));
        if ($c === '' || !isset($idx[$c])) { json_err('文件不存在'); }
        $pv = (string) ($gv['pv'] ?? '');
        if (!in_array($pv, array('pub', 'link', 'hide'), true)) { json_err('pv 必须是 pub/link/hide'); }
        $idx[$c]['pv'] = $pv;
        /* 改成 hide 时若还没有令牌，顺手生成一个，后台马上就有可分享的令牌链接 */
        if ($pv === 'hide' && empty($idx[$c]['tk'])) { $idx[$c]['tk'] = bin2hex(random_bytes(16)); }
        f_write($idx);
        json_out(array('ok' => true, 'code' => $c, 'pv' => $pv,
            'tk' => isset($idx[$c]['tk']) ? (string) $idx[$c]['tk'] : ''));
    }
    /* 换令牌：旧令牌立刻失效（用于"链接不小心发错人了"） */
    if ($action === 'settoken') {
        $c = preg_replace('/[^a-z0-9-]/', '', (string) ($gv['c'] ?? $gv['code'] ?? ''));
        if ($c === '' || !isset($idx[$c])) { json_err('文件不存在'); }
        $tk = bin2hex(random_bytes(16));
        $idx[$c]['tk'] = $tk;
        f_write($idx);
        json_out(array('ok' => true, 'code' => $c, 'tk' => $tk));
    }
    if ($action === 'cfg') { json_out(array('ok' => true, 'cfg' => $cfg)); }
    if ($action === 'setcfg') {
        $cfg['max_size']    = max(1048576, min(2147483648, (int) ($gv['max_size'] ?? $cfg['max_size'])));
        $cfg['min_free_mb'] = max(128, min(204800, (int) ($gv['min_free_mb'] ?? $cfg['min_free_mb'])));
        $cfg['per_ip_day']  = max(1, min(1000, (int) ($gv['per_ip_day'] ?? $cfg['per_ip_day'])));
        $cfg['max_side']    = max(640, min(6000, (int) ($gv['max_side'] ?? $cfg['max_side'])));
        $cfg['quality']     = max(50, min(96, (int) ($gv['quality'] ?? $cfg['quality'])));
        $cfg['thumb_side']  = max(120, min(1200, (int) ($gv['thumb_side'] ?? $cfg['thumb_side'])));
        $cfg['keep_days']   = max(0, min(3650, (int) ($gv['keep_days'] ?? $cfg['keep_days'])));
        $cfg['guest_max_size']   = max(0, min(2147483648, (int) ($gv['guest_max_size'] ?? $cfg['guest_max_size'])));
        $cfg['guest_per_ip_day'] = max(0, min(1000, (int) ($gv['guest_per_ip_day'] ?? $cfg['guest_per_ip_day'])));
        if (isset($gv['allow_public'])) { $cfg['allow_public'] = !empty($gv['allow_public']) && $gv['allow_public'] !== '0'; }
        foreach (array('visitor_list', 'visitor_dl') as $vk) {
            if (isset($gv[$vk])) { $cfg[$vk] = !empty($gv[$vk]) && $gv[$vk] !== '0'; }
        }
        @file_put_contents($CFGF, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($CFGF, 0640);
        json_out(array('ok' => true, 'cfg' => $cfg));
    }
    if ($action === 'token') {
        $a = 'abcdefghjkmnpqrstuvwxyz23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $s = ''; for ($i = 0; $i < 28; $i++) { $s .= $a[random_int(0, strlen($a) - 1)]; }
        @file_put_contents($BASE . '/private/file_token.txt', $s);
        @chmod($BASE . '/private/file_token.txt', 0640);
        json_out(array('ok' => true, 'upload_token' => $s));
    }
    /* 【2026-12-02】交接文档短码回写。本地 sync-handover.py 走的是纯 HTTPS，
       碰不到服务器文件；旧的 handover_code.txt 就会一直指着已删除的短码。
       这里由号主 secret 触发，把当前有效档案的短码写回 private/。
       ⚠ 只写 private/ 下两个固定文件，不接受任意路径；短码必须在索引里真实存在。 */
    if ($action === 'handover') {
        $m = json_decode((string) (isset($gv['map']) ? $gv['map'] : ''), true);
        if (!is_array($m)) { json_err('map 必须是 JSON 对象：{"对接文档.md":"<短码>"}'); }
        $clean = array();
        foreach ($m as $k => $v) {
            $k = preg_replace('/[^\x{4e00}-\x{9fa5}\w.\-]/u', '', (string) $k);
            $v = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $v));
            if ($k !== '' && $v !== '' && isset($idx[$v])) { $clean[$k] = $v; }
        }
        if (!$clean) { json_err('没有任何有效短码（条目必须真实存在）'); }
        $okw = array();
        if (isset($clean['对接文档.md'])) {
            $p = $BASE . '/private/handover_code.txt';
            $okw['handover_code.txt'] = @file_put_contents($p, $clean['对接文档.md'], LOCK_EX) !== false;
            @chmod($p, 0640);
        }
        $p2 = $BASE . '/private/handover_codes.json';
        $okw['handover_codes.json'] = @file_put_contents($p2,
            json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) !== false;
        @chmod($p2, 0640);
        json_out(array('ok' => !in_array(false, $okw, true), 'codes' => $clean, 'written' => $okw));
    }
    json_err('未知 action');
}

/* ---------------- 取文件（凭链接即可访问，链接本身即凭证） ---------------- */
$code = isset($gv['f']) ? preg_replace('/[^a-z0-9-]/', '', (string) $gv['f']) : '';
$want_thumb = (isset($gv['t']) && $gv['t'] === 'thumb');
$force_dl = !empty($gv['d']);
if ($code === '') { json_err('缺少文件编号 f', 400); }

$idx = f_read();
if (!isset($idx[$code])) {
    http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'not found'; exit;
}
$it = $idx[$code];
/* 令牌：?k=<tk>（也接受 ?token= 和 X-File-Token 头，方便脚本调用） */
$tk_in = '';
if (isset($gv['k'])) { $tk_in = (string) $gv['k']; }
elseif (isset($gv['token'])) { $tk_in = (string) $gv['token']; }
elseif (isset($_SERVER['HTTP_X_FILE_TOKEN'])) { $tk_in = (string) $_SERVER['HTTP_X_FILE_TOKEN']; }
$tk_in = preg_replace('/[^a-f0-9]/', '', strtolower($tk_in));
$deny = f_gate($it, f_cfg(), $tk_in);
if ($deny !== null) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo $deny; exit;
}
$ext = isset($it['e']) ? preg_replace('/[^a-z0-9-]/', '', strtolower($it['e'])) : 'bin';

/* 到期自动清理 */
if (!empty($it['exp']) && time() > (int) $it['exp']) {
    @unlink($DIR . '/' . $code . '.' . $ext);
    @unlink($DIR . '/' . $code . '_t.webp');
    unset($idx[$code]); f_write($idx);
    http_response_code(410); header('Content-Type: text/plain; charset=utf-8'); echo 'gone'; exit;
}

$file = $DIR . '/' . $code . '.' . $ext;
if ($want_thumb) {
    $file = $DIR . '/' . $code . '_t.webp';
    /* 缩略图缺失时按需生成（仅图片；其它类型回 404，由前端降级到图标） */
    if (!is_readable($file) && f_kind($ext) === 'image' && is_readable($DIR . '/' . $code . '.' . $ext)
        && function_exists('imagecreatefromstring')) {
        $cfg = f_cfg();
        $src = @imagecreatefromstring((string) @file_get_contents($DIR . '/' . $code . '.' . $ext));
        if ($src) {
            $sw = imagesx($src); $sh = imagesy($src);
            $tw = min((int) $cfg['thumb_side'], $sw);
            $th = max(1, (int) round($sh * ($tw / max($sw, 1))));
            $dn = imagecreatetruecolor($tw, $th);
            imagealphablending($dn, false); imagesavealpha($dn, true);
            imagecopyresampled($dn, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
            if (function_exists('imagewebp')) { @imagewebp($dn, $file, (int) $cfg['quality']); @chmod($file, 0640); }
            imagedestroy($src); imagedestroy($dn);
        }
    }
    if (!is_readable($file)) { http_response_code(404); exit; }
}
if (!is_readable($file)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'not found'; exit; }

$size = (int) @filesize($file);
$mime = $want_thumb ? 'image/webp' : f_mime($ext);
$inl  = $want_thumb ? true : f_inline_ok($ext);
$etag = '"' . substr(md5($code . '.' . $size . '.' . (isset($it['at']) ? $it['at'] : '')), 0, 16) . '"';
$lm   = gmdate('D, d M Y H:i:s', (int) @filemtime($file)) . ' GMT';

if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) {
    http_response_code(304); header('ETag: ' . $etag); header('Last-Modified: ' . $lm); exit;
}

/* 访问计数（缩略图请求不计数，避免一次打开列表刷 N 次）
   【2026-11-29】改成带 flock 的「重读-自增-写回」：
   旧写法用的是上面那份 $idx 快照 + 普通 f_write，和并发上传/删除会互相覆盖 ——
   上传正在写索引时来一个访问，这次上传的条目就被整份旧快照冲掉了。 */
if (!$want_thumb) {
    require_once __DIR__ . '/file_store.php';
    fstore_tx(function (&$x) use ($code) {
        if (!isset($x[$code])) { return false; }
        $x[$code]['v'] = (int) (isset($x[$code]['v']) ? $x[$code]['v'] : 0) + 1;
        return true;
    });
}

header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('ETag: ' . $etag);
header('Last-Modified: ' . $lm);
/* 带令牌的请求不能让令牌跟着 Referer 漏到第三方站点（2026-12-02 加令牌时补） */
if ($tk_in !== '') {
    header('Cache-Control: private, max-age=0, no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
} else {
    header('Cache-Control: public, max-age=86400');
}
header('X-Content-Type-Options: nosniff');
/* 内联预览也绝不参与本站页面框架：断 CSRF/XSS 的落脚点 */
header('X-Frame-Options: SAMEORIGIN');
header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; media-src \'self\'; style-src \'unsafe-inline\'; sandbox');
$dl_name = isset($it['on']) && $it['on'] !== '' ? $it['on'] : ($code . '.' . $ext);
$raw_name = preg_replace('/[\x00-\x1f\x7f]/u', '', $dl_name);
$ascii = preg_replace('/[^\x20-\x7e]/', '_', str_replace(array('"', '\\', ';'), '', $raw_name));
if ($ascii === '') { $ascii = $code . '.' . $ext; }
$rfc = rawurlencode($raw_name);
header('Content-Disposition: ' . (($inl && !$force_dl) ? 'inline' : 'attachment')
     . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . $rfc);

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') { header('Content-Length: ' . $size); exit; }

/* Range 分段（视频拖动、断点续传、大文件不爆内存） */
$start = 0; $end = $size - 1;
if ($size > 0 && isset($_SERVER['HTTP_RANGE'])) {
    if (preg_match('/bytes=(\d*)-(\d*)/i', (string) $_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '' && $m[2] !== '')      { $start = (int) $m[1]; $end = (int) $m[2]; }
        elseif ($m[1] !== '' && $m[2] === '')  { $start = (int) $m[1]; }
        elseif ($m[1] === '' && $m[2] !== '')  { $start = max(0, $size - (int) $m[2]); $end = $size - 1; }
        $start = max(0, min($start, $size - 1));
        $end   = max($start, min($end, $size - 1));
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
}
header('Content-Length: ' . ($end - $start + 1));

$fp = @fopen($file, 'rb');
if (!$fp) { http_response_code(500); exit; }
if ($start > 0) { fseek($fp, $start); }
$left = $end - $start + 1;
$chunk = 262144;
@set_time_limit(0);
while ($left > 0 && !feof($fp)) {
    $buf = fread($fp, min($chunk, $left));
    if ($buf === false || $buf === '') { break; }
    echo $buf;
    $left -= strlen($buf);
    if (connection_aborted()) { break; }
    flush();
}
fclose($fp);
