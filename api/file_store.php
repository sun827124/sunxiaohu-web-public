<?php
/**
 * 文件库 · 存储核心（2026-11-29 抽出）
 *
 * 为什么单独抽一个文件：
 *   直传（api/file_upload.php）和分块（api/file_chunk.php）必须共用**同一套**
 *   嗅探 / GD 重编码 / 索引写入逻辑，否则两条路会产出不一样的索引条目
 *   （历史上已经因为「判断和取值不是同一个变量」出过 pv 空串事故）。
 *
 * 本文件只定义函数，不产生输出、不做路由。
 *   fstore_cfg()      读 private/file_config.json（带默认值）
 *   fstore_auth()     号主判定（Cookie / URL-POST secret / 头）
 *   fstore_gate()     访客闸门（开关 + 每日配额），返回 null 或 array(status,error)
 *   fstore_ingest()   单文件落地：嗅探 → 图片重编码 / 原样存 → 写索引
 *   fstore_tx()       索引「读-改-写」事务（flock 串行化，修并发丢条目）
 *   fstore_quota_*()  配额读/加（同样带 flock）
 */
if (!defined('MN_CARD')) { define('MN_CARD', true); }

if (!defined('FS_BASE')) {
    define('FS_BASE', dirname(__DIR__));           /* 站点根 */
    define('FS_DIR', '/home/files');               /* 文件本体（站点外，nginx 不直出） */
    define('FS_PARTS', '/home/files/.parts');      /* 分块上传的临时块 */
    define('FS_DBF', FS_BASE . '/private/file_index.json');
    define('FS_CFGF', FS_BASE . '/private/file_config.json');
    define('FS_QUOTA', FS_BASE . '/private/file_quota.txt');
    define('FS_HASHF', FS_BASE . '/private/file_hash.json');   /* A4：sha256 → [短码…] */
}

/* ---------------- 配置 ---------------- */

function fstore_cfg() {
    $c = array(
        'max_size' => 2147483648, 'min_free_mb' => 2048, 'per_ip_day' => 30,
        'allow_public' => true,
        'guest_max_size' => 104857600, 'guest_per_ip_day' => 20,
        'max_side' => 2560, 'quality' => 84, 'thumb_side' => 480, 'keep_days' => 0,
        'chunk_size' => 4194304,
        /* 【D5 2026-12-09】按库限额（MB）。0 或缺失 = 不限。
           max_mb  = 该库总占用上限（超了拒收新文件，不删旧的）
           file_mb = 该库单文件上限（优先于全局 max_size） */
        'lib_quota' => array(
            'self'  => array('max_mb' => 20000, 'file_mb' => 2048),
            'relay' => array('max_mb' => 30000, 'file_mb' => 2048),
            'run'   => array('max_mb' => 2000,  'file_mb' => 128),
            'doc'   => array('max_mb' => 500,   'file_mb' => 64),
        ),
    );
    if (is_readable(FS_CFGF)) {
        $j = json_decode((string) @file_get_contents(FS_CFGF), true);
        if (is_array($j)) { $c = array_merge($c, $j); }
    }
    return $c;
}

/* 分块大小：夹在 512KB ~ 32MB，且必须能被 nginx 那个 location 的 client_max_body_size 容纳 */
function fstore_chunk_size($cfg) {
    $n = (int) (isset($cfg['chunk_size']) ? $cfg['chunk_size'] : 4194304);
    if ($n < 524288) { $n = 524288; }
    if ($n > 33554432) { $n = 33554432; }
    return $n;
}

/* ---------------- 鉴权 ---------------- */

function fstore_auth() {
    if (function_exists('admin_authed') && admin_authed()) { return true; }
    $s = isset($_POST['secret']) ? (string) $_POST['secret']
       : (isset($_SERVER['HTTP_X_ADMIN_SECRET']) ? (string) $_SERVER['HTTP_X_ADMIN_SECRET'] : '');
    if ($s !== '' && defined('ADMIN_SECRET') && hash_equals(ADMIN_SECRET, $s)) { return true; }
    return false;
}

/* 配额 IP：只认 REMOTE_ADDR。
   client_ip() 优先读 X-Forwarded-For，而本站 nginx 没配 real_ip、也不透传，
   访客随便发个头就能伪造 → 配额形同虚设。匿名上传是闸门，宁可错杀也不能被绕。 */
function fstore_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}

/**
 * 访客闸门。返回 null = 放行，返回 array('status'=>..,'error'=>..) = 拒绝。
 * ⚠ 只「检查」不「扣次数」——扣次数在真正有文件成功后由 fstore_quota_bump() 做。
 *   旧版在解析 $_FILES 之前就 +1，空请求和失败上传照样吃配额（实测 3 次空 POST 扣 3 次）。
 */
function fstore_gate($cfg, $admin) {
    if ($admin) { return null; }
    if (isset($cfg['allow_public']) && !$cfg['allow_public']) {
        return array('status' => 403, 'error' => '号主已关闭访客上传，请登录后使用号主模式');
    }
    $lim = (int) $cfg['guest_per_ip_day'];
    if ($lim > 0 && fstore_quota_used(fstore_ip()) >= $lim) {
        return array('status' => 429, 'error' => '今天的上传次数用完了（每 IP 每日 ' . $lim . ' 次）');
    }
    return null;
}

/* ---------------- 配额（带 flock，修并发少计） ---------------- */

function fstore_quota_used($ip) {
    $day = date('Ymd');
    $raw = (string) @file_get_contents(FS_QUOTA);
    if ($raw === '') { return 0; }
    foreach (array_filter(explode("\n", $raw)) as $ln) {
        $p = explode('|', $ln);
        if (count($p) === 3 && $p[0] === $ip && $p[2] === $day) { return (int) $p[1]; }
    }
    return 0;
}

function fstore_quota_bump($ip) {
    $lk = @fopen(FS_QUOTA . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $day = date('Ymd'); $q = array();
    foreach (array_filter(explode("\n", (string) @file_get_contents(FS_QUOTA))) as $ln) {
        $p = explode('|', $ln);
        if (count($p) === 3 && $p[2] === $day) { $q[$p[0]] = (int) $p[1]; }
    }
    $q[$ip] = (isset($q[$ip]) ? $q[$ip] : 0) + 1;
    $lines = array();
    foreach ($q as $k => $v) { $lines[] = $k . '|' . $v . '|' . $day; }
    $w = @file_put_contents(FS_QUOTA, implode("\n", $lines) . "\n");
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
    /* 写失败必须留痕：2026-11-29 踩过 —— 文件属主被改成 www（PHP 跑的是 www-data），
       640 只给组读，@ 又把错误吞了，结果「访客每日次数」静默失效，谁也没发现。 */
    if ($w === false) {
        @error_log('[file_store] quota 写入失败（检查 ' . FS_QUOTA . ' 属主/权限，PHP 用户需可写）');
    }
    return $q[$ip];
}

/* ---------------- 索引（读-改-写事务） ---------------- */

function fstore_load() {
    if (!is_readable(FS_DBF)) { return array(); }
    $j = json_decode((string) @file_get_contents(FS_DBF), true);
    return is_array($j) ? $j : array();
}

function fstore_save($idx) {
    @file_put_contents(FS_DBF . '.tmp', json_encode($idx, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(FS_DBF . '.tmp', 0640);
    @rename(FS_DBF . '.tmp', FS_DBF);
}

/**
 * 索引事务：$fn(&$idx) 里改 $idx，返回什么就原样返回什么。
 * 整个「读 → 改 → 写」都在 flock 内，两个上传并发不会再互相覆盖丢条目。
 * （旧版 LOCK_EX 只护 file_put_contents 那一瞬，护不住读-改-写。）
 */
function fstore_tx($fn) {
    $lk = @fopen(FS_DBF . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $idx = fstore_load();
    $out = $fn($idx);
    fstore_save($idx);
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
    return $out;
}

/* ---------------- A4 秒传去重：内容索引 ---------------- */

function fstore_hash_load() {
    if (!is_readable(FS_HASHF)) { return array(); }
    $j = json_decode((string) @file_get_contents(FS_HASHF), true);
    return is_array($j) ? $j : array();
}

function fstore_hash_save($map) {
    @file_put_contents(FS_HASHF . '.tmp', json_encode($map, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod(FS_HASHF . '.tmp', 0640);
    @rename(FS_HASHF . '.tmp', FS_HASHF);
}

/** 把一个短码登记到某个 hash 下（幂等） */
function fstore_hash_add($sha, $code) {
    if ($sha === '' || $code === '') { return; }
    $lk = @fopen(FS_HASHF . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $m = fstore_hash_load();
    if (!isset($m[$sha]) || !is_array($m[$sha])) { $m[$sha] = array(); }
    if (!in_array($code, $m[$sha], true)) { $m[$sha][] = $code; }
    fstore_hash_save($m);
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
}

/** 从 hash 索引里摘掉一个短码；同 hash 下已无其他短码时整条删掉 */
function fstore_hash_del($sha, $code) {
    if ($sha === '') { return; }
    $lk = @fopen(FS_HASHF . '.lock', 'c');
    if ($lk) { @flock($lk, LOCK_EX); }
    $m = fstore_hash_load();
    if (isset($m[$sha]) && is_array($m[$sha])) {
        $m[$sha] = array_values(array_filter($m[$sha], function ($c) use ($code) { return $c !== $code; }));
        if (!$m[$sha]) { unset($m[$sha]); }
        fstore_hash_save($m);
    }
    if ($lk) { @flock($lk, LOCK_UN); @fclose($lk); }
}

/**
 * 找一个「同内容且文件还在」的已有短码。
 * 索引可能过期（手工删过文件、或 relay 残留），所以必须逐个验证文件真在。
 */
function fstore_hash_find($sha, $idx) {
    if ($sha === '') { return ''; }
    $m = fstore_hash_load();
    if (!isset($m[$sha]) || !is_array($m[$sha])) { return ''; }
    foreach ($m[$sha] as $cand) {
        if (!isset($idx[$cand])) { continue; }
        $e = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($idx[$cand]['e']) ? $idx[$cand]['e'] : '')));
        if ($e === '') { continue; }
        $f = FS_DIR . '/' . $cand . '.' . $e;
        if (is_file($f) && is_readable($f)) { return $cand; }
    }
    return '';
}

/* ---------------- D5 按库限额 ---------------- */

/** 某库当前已用字节（按索引里的 lib 字段累加） */
function fstore_lib_used($lib, $idx = null) {
    if ($idx === null) { $idx = fstore_load(); }
    $n = 0;
    foreach ($idx as $c => $it) {
        if (!is_array($it)) { continue; }
        $l = isset($it['lib']) ? (string) $it['lib'] : '';
        if ($l === '') {
            /* 老条目没有 lib：按扩展名粗判（与 hub_lib_of 同规则的简化版） */
            $e = strtolower((string) (isset($it['e']) ? $it['e'] : ''));
            if (isset($it['rl_run']) || isset($it['rl_st'])) { $l = 'relay'; }
            elseif (in_array($e, array('md', 'markdown', 'mdown', 'mkd', 'mkdn'), true)) { $l = 'doc'; }
            elseif (in_array($e, array('html', 'htm', 'xhtml', 'svg', 'css', 'js', 'mjs', 'cjs',
                'py', 'pyw', 'php', 'phtml', 'sh', 'bash', 'rb', 'pl', 'pm', 'lua'), true)) { $l = 'run'; }
            else { $l = 'self'; }
        }
        if ($l === $lib) { $n += (int) (isset($it['s']) ? $it['s'] : 0); }
    }
    return $n;
}

/** 取某库的限额配置（MB → 字节），0/缺失表示不限 */
function fstore_lib_cap($lib, $cfg) {
    $q = isset($cfg['lib_quota'][$lib]) ? $cfg['lib_quota'][$lib] : array();
    $max = isset($q['max_mb']) ? (int) $q['max_mb'] : 0;
    $file = isset($q['file_mb']) ? (int) $q['file_mb'] : 0;
    return array(
        'max_bytes'  => $max > 0 ? $max * 1048576 : 0,
        'file_bytes' => $file > 0 ? $file * 1048576 : 0,
    );
}

/**
 * 上传前/落盘前的库限额检查。返回 null=通过，字符串=拒收原因。
 * $add 是将要新增的字节数。
 */
function fstore_lib_check($lib, $add, $cfg) {
    if (!in_array($lib, array('self', 'relay', 'run', 'doc'), true)) { return null; }
    $cap = fstore_lib_cap($lib, $cfg);

    /* 单文件上限（比全局 max_size 更严时生效） */
    if ($cap['file_bytes'] > 0 && $add > $cap['file_bytes']) {
        return '「' . fstore_lib_cn($lib) . '」单文件上限 ' . round($cap['file_bytes'] / 1048576) . 'MB';
    }
    /* 库总量上限 */
    if ($cap['max_bytes'] > 0) {
        $used = fstore_lib_used($lib);
        if ($used + $add > $cap['max_bytes']) {
            return '「' . fstore_lib_cn($lib) . '」已用 ' . round($used / 1048576) . 'MB / 上限 '
                 . round($cap['max_bytes'] / 1048576) . 'MB，先删点旧文件';
        }
    }
    return null;
}

function fstore_lib_cn($lib) {
    static $m = array('self' => '自传', 'relay' => '中转', 'run' => '可预览', 'doc' => '文档 MD');
    return isset($m[$lib]) ? $m[$lib] : $lib;
}

function fstore_new_code($idx) {
    $a = 'abcdefghjkmnpqrstuvwxyz23456789';
    do {
        $s = '';
        for ($i = 0; $i < 8; $i++) { $s .= $a[random_int(0, strlen($a) - 1)]; }
    } while (isset($idx[$s]));
    return $s;
}

/* ---------------- 类型判定 ---------------- */

function fstore_mime($ext) {
    static $m = array(
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'gif' => 'image/gif', 'bmp' => 'image/bmp', 'avif' => 'image/avif', 'tif' => 'image/tiff',
        'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'mkv' => 'video/x-matroska', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'ogg' => 'audio/ogg',
        'flac' => 'audio/flac', 'wav' => 'audio/wav', 'pdf' => 'application/pdf', 'txt' => 'text/plain',
        'md' => 'text/plain', 'markdown' => 'text/plain', 'mdown' => 'text/plain',
        'csv' => 'text/plain', 'log' => 'text/plain', 'json' => 'text/plain',
        'nfo' => 'text/plain', 'zip' => 'application/zip', '7z' => 'application/x-7z-compressed',
        'rar' => 'application/vnd.rar', 'tar' => 'application/x-tar', 'gz' => 'application/gzip',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel',
        'ppt' => 'application/vnd.ms-powerpoint', 'epub' => 'application/epub+zip',
    );
    $ext = strtolower((string) $ext);
    return isset($m[$ext]) ? $m[$ext] : 'application/octet-stream';
}

function fstore_inline($ext) {
    static $ok = array('jpg','jpeg','png','webp','gif','bmp','avif','tif','tiff',
        'mp4','m4v','mov','webm','mkv','avi','mpg','mpeg','3gp','ts',
        'mp3','m4a','aac','ogg','oga','opus','flac','wav','aiff',
        'pdf','txt','md','markdown','mdown','csv','log','json','nfo');
    return in_array(strtolower((string) $ext), $ok, true);
}

function fstore_kind($ext) {
    $m = fstore_mime($ext);
    if (strpos($m, 'image/') === 0) return 'image';
    if (strpos($m, 'video/') === 0) return 'video';
    if (strpos($m, 'audio/') === 0) return 'audio';
    if (strpos($m, 'text/') === 0) return 'text';
    if ($m === 'application/pdf') return 'doc';
    return 'file';
}

/* ---------------- 内容嗅探 ---------------- */

/** 只信任内容嗅探出来的扩展名；嗅不出来用用户扩展名兜底（取回时仍走 attachment） */
function fstore_sniff($path, $fallback_ext) {
    $mime = '';
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) { $mime = (string) @finfo_file($fi, $path); @finfo_close($fi); }
    }
    $map = array(
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'image/bmp' => 'bmp', 'image/avif' => 'avif', 'image/tiff' => 'tif',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm',
        'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg',
        'audio/flac' => 'flac', 'audio/x-flac' => 'flac', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/zip' => 'zip',
    );
    /* 【2026-11-30】纯文本不能一律吞成 txt。
       finfo 对 .md / .markdown 一律报 text/plain，旧逻辑直接把扩展名改成 txt ——
       号主传《对接文档.md》上来变成 .txt，浏览器当纯文本下载、预览也不认 Markdown。
       所以「嗅探结果是纯文本」时，只要用户扩展名本身就是文本类扩展，就保留用户的。
       非文本类型（图片/视频/压缩包…）仍然只认内容嗅探，防止改后缀绕过。 */
    if ($mime === 'text/plain') {
        $ue = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $fallback_ext));
        /* 【2026-12-09】脚本类扩展名必须保留 —— 否则 .py/.php/.sh 都会被 finfo 判成
           text/plain，被"统一改成 txt"，可运行库里的东西永远跑不起来（实测踩到）。
           注意：保留扩展名不等于会被解析执行 —— 文件在 /home/files（站点目录外），
           nginx 只能通过 api/file.php 以 attachment 取回，只有 run.php 会真去跑它。 */
        static $text_ext = array('txt' => 1, 'md' => 1, 'markdown' => 1, 'mdown' => 1,
            'csv' => 1, 'log' => 1, 'json' => 1, 'nfo' => 1,
            'py' => 1, 'pyw' => 1, 'php' => 1, 'phtml' => 1,
            'js' => 1, 'mjs' => 1, 'cjs' => 1, 'sh' => 1, 'bash' => 1,
            'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1,
            'yml' => 1, 'yaml' => 1, 'ini' => 1, 'conf' => 1, 'toml' => 1,
            'sql' => 1, 'html' => 1, 'htm' => 1, 'css' => 1, 'xml' => 1,
            'ts' => 1, 'tsx' => 1, 'vue' => 1);
        if (isset($text_ext[$ue])) { return array($ue, 'text/plain'); }
    }
    if (isset($map[$mime])) { return array($map[$mime], $mime); }
    /* 视频容器常被判成 octet-stream，按魔数再认一次 */
    $h = @file_get_contents($path, false, null, 0, 16);
    if (is_string($h) && strlen($h) >= 12) {
        if (substr($h, 4, 8) === 'ftyp') { return array('mp4', 'video/mp4'); }
        if (substr($h, 0, 4) === "\x1aE\xdf\xa3") { return array('mkv', 'video/x-matroska'); }
        if (substr($h, 0, 4) === 'RIFF' && substr($h, 8, 8) === 'WEBPVP') { return array('webp', 'image/webp'); }
        if (substr($h, 0, 4) === 'OggS') { return array('ogg', 'audio/ogg'); }
        if (substr($h, 0, 4) === 'ID3' || substr($h, 0, 2) === "\xff\xfb") { return array('mp3', 'audio/mpeg'); }
    }
    $ext = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $fallback_ext));
    return array($ext !== '' ? $ext : 'bin', $mime !== '' ? $mime : 'application/octet-stream');
}

/* ---------------- 落地单个文件 ---------------- */

/**
 * $tmp       本地临时文件（已上传的 tmp_name，或分块拼好的临时文件）
 * $orig_name 用户原始文件名（只用于索引 'on' 与下载时的 Content-Disposition）
 * $extra     【2026-12-09 新增】可选 array('lib'=>'self|relay|run|doc', 'code'=>'自定义短码')
 *            库归属写进索引的 'lib' 字段；自定义短码必须 2~24 位小写字母数字且未被占用。
 * 返回 array('ok'=>true,'item'=>[…对外字段…]) 或 array('ok'=>false,'error'=>'…')
 */
function fstore_ingest($tmp, $orig_name, $note, $exp_days, $admin, $pv, $osize, $cfg, $extra = array()) {
    $size = (int) @filesize($tmp);
    if ($size <= 0) { return array('ok' => false, 'error' => '文件为空'); }
    if ($size > (int) $cfg['max_size']) {
        return array('ok' => false, 'error' => '大小超出上限（' . round($cfg['max_size'] / 1048576) . 'MB）');
    }
    $guest_cap = $admin ? 0 : max(0, (int) $cfg['guest_max_size']);
    if ($guest_cap > 0 && $size > $guest_cap) {
        return array('ok' => false, 'error' => '访客单文件上限 ' . round($guest_cap / 1048576) . 'MB，再大的请找号主');
    }

    $user_ext = strtolower((string) pathinfo((string) $orig_name, PATHINFO_EXTENSION));
    list($ext, $mime) = fstore_sniff($tmp, $user_ext);
    $sniff_ext = $ext;

    $name = preg_replace('/[\x00-\x1f\x7f]/u', '', (string) $orig_name);
    $name = trim(str_replace(array('/', '\\'), '_', $name));
    if ($name === '') { $name = 'file'; }
    if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 80, 'UTF-8'); }

    $img_ext = array('jpg' => 1, 'jpeg' => 1, 'png' => 1, 'gif' => 1, 'webp' => 1, 'bmp' => 1, 'tif' => 1, 'avif' => 1);
    $stripped = false; $w = 0; $h = 0; $made = false; $code = ''; $dest = '';

    /* 【2026-12-09】库归属 + 自定义短码（号主要求所有短链都能自己起名） */
    $want_code = isset($extra['code']) ? preg_replace('/[^a-z0-9-]/', '', strtolower((string) $extra['code'])) : '';
    $want_code = trim($want_code, '-');
    if (strlen($want_code) < 2 || strlen($want_code) > 24) { $want_code = ''; }
    $want_lib = isset($extra['lib']) ? (string) $extra['lib'] : '';
    if (!in_array($want_lib, array('self', 'relay', 'run', 'doc', 'auto'), true)) { $want_lib = 'auto'; }
    /* D5：lib=auto 时先按扩展名预判归属，好在落盘前就查对应库的限额 */
    if ($want_lib === 'auto') {
        static $md_q = array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
        static $run_q = array('html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
            'js' => 1, 'mjs' => 1, 'cjs' => 1, 'py' => 1, 'pyw' => 1, 'php' => 1, 'phtml' => 1,
            'sh' => 1, 'bash' => 1, 'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1);
        $pre = isset($md_q[$ext]) ? 'doc' : (isset($run_q[$ext]) ? 'run' : 'self');
    } else {
        $pre = $want_lib;
    }
    $capErr = fstore_lib_check($pre, (int) $size, $cfg);
    if ($capErr !== null) { return array('ok' => false, 'error' => $capErr); }
    if ($want_code !== '') {
        $now_idx = fstore_load();
        if (isset($now_idx[$want_code])) {
            return array('ok' => false, 'error' => '短码「' . $want_code . '」已被占用，换一个');
        }
    }

    /* 图片：解码 → 缩放 → 重编码 WebP，EXIF/GPS/注释/尾部附加数据全丢。
       GIF 刻意跳过（重编码会把动图变静态）。 */
    if (isset($img_ext[$ext]) && $ext !== 'gif' && function_exists('imagecreatefromstring')) {
        $src = @imagecreatefromstring((string) @file_get_contents($tmp));
        if (!$src) { return array('ok' => false, 'error' => '图片解码失败（文件可能损坏）'); }
        $w = imagesx($src); $h = imagesy($src);
        $ms = (int) $cfg['max_side'];
        if ($ms > 0 && max($w, $h) > $ms) {
            $sc = $ms / max($w, $h);
            $nw = max(1, (int) round($w * $sc)); $nh = max(1, (int) round($h * $sc));
            $dn = imagecreatetruecolor($nw, $nh);
            imagealphablending($dn, false); imagesavealpha($dn, true);
            if ($ext === 'jpg' || $ext === 'jpeg') {
                imagefilledrectangle($dn, 0, 0, $nw, $nh, imagecolorallocate($dn, 255, 255, 255));
                imagealphablending($dn, true);
            }
            imagecopyresampled($dn, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($src); $src = $dn; $w = $nw; $h = $nh;
        }
        $code = ($want_code !== '') ? $want_code : fstore_new_code(fstore_load());
        $dest = FS_DIR . '/' . $code . '.webp';
        if (function_exists('imagewebp')) { $made = @imagewebp($src, $dest, (int) $cfg['quality']); }
        if (!$made) {
            /* imagewebp 不可用：按嗅探出的原始类型降级（旧版这里 $ext 已被改成 webp，
               导致永远落到 jpg —— 顺带修掉） */
            $ext = ($sniff_ext === 'png') ? 'png' : 'jpg';
            $dest = FS_DIR . '/' . $code . '.' . $ext;
            if ($ext === 'png') { imagesavealpha($src, true); $made = @imagepng($src, $dest, 6); }
            else { $made = @imagejpeg($src, $dest, (int) $cfg['quality']); }
        } else {
            $ext = 'webp';
        }
        imagedestroy($src);
        if (!$made) { return array('ok' => false, 'error' => '写入失败'); }
        $stripped = true;
        /* 缩略图当场生成，列表不用现算 */
        if (function_exists('imagewebp') && is_readable($dest)) {
            $s2 = @imagecreatefromstring((string) @file_get_contents($dest));
            if ($s2) {
                $sw = imagesx($s2); $sh = imagesy($s2);
                $tw = min((int) $cfg['thumb_side'], $sw);
                if ($tw > 0 && $tw < $sw) {
                    $th = max(1, (int) round($sh * ($tw / max($sw, 1))));
                    $d2 = imagecreatetruecolor($tw, $th);
                    imagealphablending($d2, false); imagesavealpha($d2, true);
                    imagecopyresampled($d2, $s2, 0, 0, 0, 0, $tw, $th, $sw, $sh);
                    @imagewebp($d2, FS_DIR . '/' . $code . '_t.webp', (int) $cfg['quality']);
                    @chmod(FS_DIR . '/' . $code . '_t.webp', 0640);
                    imagedestroy($d2);
                }
                imagedestroy($s2);
            }
        }
        @unlink($tmp);
    } else {
        /* 其它类型：原样存，不转码不解析。
           rename 优先（同分区，分块拼好的临时文件走这条不产生二次拷贝）。 */
        $code = ($want_code !== '') ? $want_code : fstore_new_code(fstore_load());
        $dest = FS_DIR . '/' . $code . '.' . $ext;
        if (@move_uploaded_file($tmp, $dest)) { $made = true; }
        elseif (@rename($tmp, $dest)) { $made = true; }
        elseif (@copy($tmp, $dest)) { @unlink($tmp); $made = true; }
        if (!$made) { return array('ok' => false, 'error' => '写入失败'); }
        if (isset($img_ext[$ext]) && function_exists('getimagesize')) {
            $gi = @getimagesize($dest); if ($gi) { $w = (int) $gi[0]; $h = (int) $gi[1]; }
        }
    }
    if (!$made || !is_readable($dest)) { return array('ok' => false, 'error' => '写入失败'); }
    @chmod($dest, 0640);
    clearstatcache(true, $dest);

    /* 【A4 2026-12-09】内容指纹：对**最终入库内容**算 sha256（图片重编码后也一样准） */
    $sha = (string) @hash_file('sha256', $dest);
    $dedup_from = '';
    if ($sha !== '') {
        $dup = fstore_hash_find($sha, fstore_load());
        if ($dup !== '' && $dup !== $code) {
            $dupE = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset(fstore_load()[$dup]['e']) ? fstore_load()[$dup]['e'] : '')));
            $dupF = ($dupE !== '') ? (FS_DIR . '/' . $dup . '.' . $dupE) : '';
            if ($dupF !== '' && is_file($dupF)) {
                /* 把刚写的这份删掉，换成指向已有内容的硬链接 —— 短码照旧可用，磁盘只占一份 */
                $sizeWritten = (int) @filesize($dest);
                if (@unlink($dest)) {
                    $ok2 = @link($dupF, $dest);
                    if (!$ok2) { $ok2 = @copy($dupF, $dest); }   /* 硬链接不可用（跨设备/权限）退回拷贝 */
                    if ($ok2) {
                        @chmod($dest, 0640);
                        clearstatcache(true, $dest);
                        $dedup_from = $dup;
                        /* 缩略图也复用（存在才链） */
                        if (is_readable(FS_DIR . '/' . $dup . '_t.webp') && !is_readable(FS_DIR . '/' . $code . '_t.webp')) {
                            @link(FS_DIR . '/' . $dup . '_t.webp', FS_DIR . '/' . $code . '_t.webp');
                        }
                    } else {
                        /* 链接失败：把原始大小恢复回来是没戏了（已经 unlink），重新写一份最稳 */
                        @copy($dupF, $dest);
                        @chmod($dest, 0640);
                        clearstatcache(true, $dest);
                    }
                }
            }
        }
    }

    /* pv：号主可指定 pub/link/hide（缺失或非法一律 pub），访客硬编码 link。
       ⚠ 只取一次值 —— 旧版「判断用 ?? 'pub'、取值用 $_POST['pv']」导致没传 pv 时存成空串，
       而 f_gate() 是 fail-closed，空串当 hide，链接直接打不开。 */
    if (!$admin) { $pv = 'link'; }
    elseif (!in_array($pv, array('pub', 'link', 'hide'), true)) { $pv = 'pub'; }

    $stored = (int) @filesize($dest);
    /* 【2026-12-09】lib=auto 时按扩展名自动归类：
       md 家族 → doc（文档 MD 库收全部 MD）；网页/脚本 → run（可预览库）；
       其余 → self。号主显式指定 self/relay/run/doc 则一律照办。 */
    if ($want_lib === 'auto') {
        static $md_x = array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
        static $run_x = array('html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
            'js' => 1, 'mjs' => 1, 'cjs' => 1, 'py' => 1, 'pyw' => 1, 'php' => 1, 'phtml' => 1,
            'sh' => 1, 'bash' => 1, 'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1);
        if (isset($md_x[$ext])) { $want_lib = 'doc'; }
        elseif (isset($run_x[$ext])) { $want_lib = 'run'; }
        else { $want_lib = 'self'; }
    }
    $entry = array(
        'e' => $ext, 'n' => ($note !== '' ? $note : $name), 'on' => $name,
        's' => $stored, 'os' => (int) $osize, 'w' => $w, 'h' => $h,
        'at' => time(), 'v' => 0, 'sx' => $stripped ? 1 : 0,
        't' => is_readable(FS_DIR . '/' . $code . '_t.webp') ? 1 : 0,
        'exp' => $exp_days > 0 ? time() + $exp_days * 86400 : 0,
        'by' => $admin ? 'admin' : 'public',
        'pv' => $pv,
        /* 库归属：self=自传 / relay=中转 / run=可运行 / doc=对接文档（2026-12-09 四库拆分） */
        'lib' => $want_lib,
        /* 令牌：hide 文件凭 ?k=<tk> 可看（2026-12-02 号主要求）。
           所有条目一律预生成，改成 hide 时立刻就能分享，不用等后台点一次。 */
        'tk' => bin2hex(random_bytes(16)),
        /* A4：内容指纹 + 去重来源，后台可据此看出「这个短码和谁共用同一份数据」 */
        'h' => $sha,
    );
    if ($dedup_from !== '') { $entry['dup'] = $dedup_from; }
    /* 短码唯一性在事务里定：并发上传时两个请求可能抽到同一个码，
       旧版是先挑码再写盘，靠「挑的时候查过一次」兜底 —— 那是个 TOCTOU。
       这里真撞了就把已写好的文件改名，不重写内容。
       ⚠ 号主自己指定的短码撞了不能偷偷改名 —— 那是「我要 a，你给我 b」，
         必须明确报错让他换名字（2026-12-09）。 */
    $pinned = ($want_code !== '');
    $code = fstore_tx(function (&$idx) use ($code, $entry, $pinned) {
        if (isset($idx[$code])) {
            if ($pinned) { return null; }
            $new = fstore_new_code($idx);
            if (@rename(FS_DIR . '/' . $code . '.' . $entry['e'], FS_DIR . '/' . $new . '.' . $entry['e'])) {
                @rename(FS_DIR . '/' . $code . '_t.webp', FS_DIR . '/' . $new . '_t.webp');
                $code = $new;
                $entry['t'] = is_readable(FS_DIR . '/' . $new . '_t.webp') ? 1 : 0;
            }
        }
        $idx[$code] = $entry;
        return $code;
    });
    if ($code === null) {
        @unlink(FS_DIR . '/' . $want_code . '.' . $ext);
        return array('ok' => false, 'error' => '短码「' . $want_code . '」刚被占用，换一个');
    }
    $entry['t'] = is_readable(FS_DIR . '/' . $code . '_t.webp') ? 1 : 0;
    /* 登记内容指纹（失败不影响入库，只是这个文件将来不能被秒传命中） */
    if ($sha !== '') { fstore_hash_add($sha, $code); }

    return array('ok' => true, 'item' => array(
        'code' => $code, 'name' => $entry['n'], 'ext' => $ext, 'kind' => fstore_kind($ext),
        'size' => $stored, 'orig_size' => (int) $osize, 'w' => $w, 'h' => $h,
        'stripped_exif' => $stripped, 'play' => fstore_inline($ext),
        'at' => $entry['at'],
        'sha' => $sha, 'dedup' => ($dedup_from !== '' ? $dedup_from : ''),
        /* hide 条目要把 ?k=<tk> 带上才给得出去，否则对方拿到的是 404。
           pub/link 不需要令牌，链接保持干净（令牌不外泄）。 */
        'token_url' => ($pv === 'hide') ? ('?k=' . $entry['tk']) : '',
        'url'   => 'https://sunxiaohu.top/d/' . $code . (($pv === 'hide') ? '?k=' . $entry['tk'] : ''),
        'view'  => 'https://sunxiaohu.top/v/' . $code . (($pv === 'hide') ? '?k=' . $entry['tk'] : ''),
        'thumb' => 'https://sunxiaohu.top/d/' . $code . '+thumb' . (($pv === 'hide') ? '?k=' . $entry['tk'] : ''),
        'markdown' => '![](' . 'https://sunxiaohu.top/d/' . $code . ')',
        'link_md'  => '[' . $entry['n'] . '](https://sunxiaohu.top/d/' . $code . (($pv === 'hide') ? '?k=' . $entry['tk'] : '') . ')',
    ));
}

/** 统一 JSON 输出（上传端自己的，不走 db.php 的 json_out，避免它把 GET 400 黑洞化） */
function fstore_json($arr, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * 原地覆盖已有条目（2026-12-02）：
 *   文档里要写死"上传地址"，如果每次同步都换短码，那个地址第二天就失效了。
 *   所以支持传 keep=<短码>：短码、令牌、可见性、显示名全部沿用，只换文件内容和大小。
 *   实现上先写临时文件再原子 rename，避免"覆盖到一半"产生半个文件。
 */
function fstore_replace($code, $tmp, $orig_name, $osize, $cfg) {
    $code = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $code));
    if ($code === '') { return array('ok' => false, 'error' => 'keep 短码不合法'); }
    $idx = fstore_load();
    if (!isset($idx[$code])) { return array('ok' => false, 'error' => '要覆盖的文件不存在'); }
    $old = $idx[$code];

    $size = (int) @filesize($tmp);
    if ($size <= 0) { return array('ok' => false, 'error' => '文件为空'); }
    if ($size > (int) $cfg['max_size']) {
        return array('ok' => false, 'error' => '大小超出上限（' . round($cfg['max_size'] / 1048576) . 'MB）');
    }

    $user_ext = strtolower((string) pathinfo((string) $orig_name, PATHINFO_EXTENSION));
    if ($user_ext === '') { $user_ext = isset($old['e']) ? (string) $old['e'] : 'bin'; }
    list($ext, $mime) = fstore_sniff($tmp, $user_ext);

    /* 扩展名变了就换文件名（旧的不留，避免占空间） */
    $old_ext = isset($old['e']) ? (string) $old['e'] : '';
    $dest = FS_DIR . '/' . $code . '.' . $ext;
    $tmp_dest = $dest . '.new';
    if (!@move_uploaded_file($tmp, $tmp_dest)) {
        if (!@rename($tmp, $tmp_dest)) {
            if (!@copy($tmp, $tmp_dest)) { return array('ok' => false, 'error' => '写入失败'); }
            @unlink($tmp);
        }
    }
    @chmod($tmp_dest, 0640);
    if (!@rename($tmp_dest, $dest)) {
        @unlink($tmp_dest);
        return array('ok' => false, 'error' => '替换失败');
    }
    if ($old_ext !== '' && $old_ext !== $ext) {
        @unlink(FS_DIR . '/' . $code . '.' . $old_ext);
    }
    /* 缩略图过期了，删掉让下次按需重建 */
    @unlink(FS_DIR . '/' . $code . '_t.webp');
    @chmod($dest, 0640);
    clearstatcache(true, $dest);

    $name = preg_replace('/[\x00-\x1f\x7f]/u', '', (string) $orig_name);
    $name = trim(str_replace(array('/', '\\'), '_', $name));
    if ($name === '') { $name = 'file'; }
    if (function_exists('mb_substr')) { $name = mb_substr($name, 0, 80, 'UTF-8'); }

    $w = 0; $h = 0;
    if (function_exists('getimagesize')) {
        $gi = @getimagesize($dest); if ($gi) { $w = (int) $gi[0]; $h = (int) $gi[1]; }
    }
    $stored = (int) @filesize($dest);
    $pk = isset($old['pv']) ? (string) $old['pv'] : 'pub';
    if ($pk === '') { $pk = 'hide'; }
    $tk = isset($old['tk']) ? (string) $old['tk'] : '';

    $entry = fstore_tx(function (&$x) use ($code, $ext, $stored, $osize, $w, $h, $name) {
        if (!isset($x[$code])) { return null; }
        $x[$code]['e']  = $ext;
        $x[$code]['on'] = $name;
        $x[$code]['s']  = $stored;
        $x[$code]['os'] = (int) $osize;
        $x[$code]['w']  = $w;
        $x[$code]['h']  = $h;
        $x[$code]['at'] = time();          /* 上传/更新时间：覆盖后刷新 */
        $x[$code]['t']  = is_readable(FS_DIR . '/' . $code . '_t.webp') ? 1 : 0;
        $x[$code]['up'] = ((int) (isset($x[$code]['up']) ? $x[$code]['up'] : 0)) + 1;  /* 覆盖次数 */
        return $x[$code];
    });
    if (!is_array($entry)) { return array('ok' => false, 'error' => '索引更新失败'); }

    $suf = ($pk === 'hide' && $tk !== '') ? ('?k=' . $tk) : '';
    return array('ok' => true, 'item' => array(
        'code' => $code, 'name' => $entry['n'], 'ext' => $ext, 'kind' => fstore_kind($ext),
        'size' => $stored, 'orig_size' => (int) $osize, 'w' => $w, 'h' => $h,
        'stripped_exif' => false, 'play' => fstore_inline($ext),
        'at' => $entry['at'], 'replaced' => true,
        'token_url' => $suf,
        'url'   => 'https://sunxiaohu.top/d/' . $code . $suf,
        'view'  => 'https://sunxiaohu.top/v/' . $code . $suf,
        'thumb' => 'https://sunxiaohu.top/d/' . $code . '+thumb' . $suf,
        'markdown' => '![](' . 'https://sunxiaohu.top/d/' . $code . ')',
        'link_md'  => '[' . $entry['n'] . '](https://sunxiaohu.top/d/' . $code . $suf . ')',
    ));
}

/** 存储目录可用性 + 磁盘水位。返回 null 或错误文案 */
function fstore_storage_ok($cfg) {
    if (!is_dir(FS_DIR)) { @mkdir(FS_DIR, 02770, true); }
    if (!is_dir(FS_DIR)) { return '存储目录不可用'; }
    $free = @disk_free_space(FS_DIR);
    if ($free !== false && $free < (int) $cfg['min_free_mb'] * 1048576) {
        return '磁盘剩余不足（保留 ' . (int) $cfg['min_free_mb'] . 'MB），暂不收新文件';
    }
    return null;
}
