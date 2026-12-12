<?php
/**
 * 网页包（zip）自动解包 —— A1 多文件 HTML 支持（2026-12-09）
 *
 * 场景：号主要传一个真网页（index.html + style.css + app.js + img/…）。
 * 单文件上传只能跑裸 html，相对路径的资源全都 404。所以：
 *   把 zip 传到「可预览」库 → 自动解包到 /home/site/<短码>/ →
 *   /p/<短码>/ 就是一个能跑的整站，css/js/图片全部相对路径有效。
 *
 * 端点（仅号主）：
 *   POST a=unpack  c=<短码>   → {ok, code, files, bytes, dir}
 *   POST a=packed  c=<短码>   → {ok, is_site, files, bytes}   查状态
 *   POST a=rmpack  c=<短码>   → 删掉解包出来的目录（索引条目不动）
 *
 * 安全（每一条都是必须的）：
 *   · 只解压白名单类型，丢 .php/.py/.sh 等（否则上传的 php 会变成可执行后端）
 *   · 拒绝 ../ 与绝对路径（zip-slip），也拒绝写软链
 *   · 单文件上限、总大小上限、文件数上限（2G 机器扛不住 zip 炸弹）
 *   · 解包到临时目录，校验通过后原子 rename 到位
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

define('SITE_BASE', '/home/site');

/* 允许解出来的扩展（网页资源全家桶） */
function pk_allow() {
    static $a = array(
        'html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
        'js' => 1, 'mjs' => 1, 'json' => 1, 'xml' => 1, 'txt' => 1, 'md' => 1,
        'png' => 1, 'jpg' => 1, 'jpeg' => 1, 'gif' => 1, 'webp' => 1, 'avif' => 1,
        'ico' => 1, 'bmp' => 1,
        'woff' => 1, 'woff2' => 1, 'ttf' => 1, 'otf' => 1, 'eot' => 1,
        'mp4' => 1, 'webm' => 1, 'mp3' => 1, 'ogg' => 1, 'wav' => 1,
        'pdf' => 1,
    );
    return $a;
}

/* 限额：单文件 64MB、总计 512MB、最多 2000 个文件 */
define('PK_MAX_FILE', 67108864);
define('PK_MAX_TOTAL', 536870912);
define('PK_MAX_FILES', 2000);

function pk_json($a, $code = 200) {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!fstore_auth()) { pk_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403); }

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_REQUEST[$k])) { $act = (string) $_REQUEST[$k]; break; }
}
$code = preg_replace('/[^a-z0-9-]/', '', strtolower((string) (isset($_REQUEST['c']) ? $_REQUEST['c'] : '')));
if ($code === '') { pk_json(array('ok' => false, 'error' => '缺少短码 c'), 400); }

$idx = fstore_load();
if (!isset($idx[$code])) { pk_json(array('ok' => false, 'error' => '短码不存在'), 404); }

$siteDir = SITE_BASE . '/' . $code;

/* 递归统计目录 */
function pk_stat_dir($dir) {
    $files = 0; $bytes = 0;
    if (!is_dir($dir)) { return array(0, 0); }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $f) {
        if ($f->isFile()) { $files++; $bytes += $f->getSize(); }
    }
    return array($files, $bytes);
}

function pk_rmdir($dir) {
    if (!is_dir($dir)) { return; }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        if ($f->isDir() && !$f->isLink()) { @rmdir($f->getPathname()); }
        else { @unlink($f->getPathname()); }
    }
    @rmdir($dir);
}

/* ---------- 查状态 ---------- */
if ($act === 'packed') {
    list($n, $b) = pk_stat_dir($siteDir);
    pk_json(array('ok' => true, 'c' => $code, 'is_site' => is_dir($siteDir),
        'files' => $n, 'bytes' => $b, 'dir' => $siteDir,
        'url' => '/p/' . $code . '/'));
}

/* ---------- 删掉解包目录 ---------- */
if ($act === 'rmpack') {
    if (!is_dir($siteDir)) { pk_json(array('ok' => false, 'error' => '没有解包目录'), 404); }
    pk_rmdir($siteDir);
    pk_json(array('ok' => true, 'c' => $code, 'removed' => true));
}

/* ---------- 解包 ---------- */
if ($act !== 'unpack') { pk_json(array('ok' => false, 'error' => 'a 必须是 unpack/packed/rmpack'), 400); }

$ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($idx[$code]['e']) ? $idx[$code]['e'] : '')));
if (!in_array($ext, array('zip'), true)) {
    pk_json(array('ok' => false, 'error' => '只能解包 .zip（当前 ' . $ext . '）'), 415);
}
$zipPath = '/home/files/' . $code . '.zip';
if (!is_file($zipPath)) { pk_json(array('ok' => false, 'error' => 'zip 本体不存在'), 404); }
if (!class_exists('ZipArchive')) { pk_json(array('ok' => false, 'error' => '服务器缺少 zip 扩展'), 500); }

$zip = new ZipArchive();
$rc = $zip->open($zipPath);
if ($rc !== true) { pk_json(array('ok' => false, 'error' => 'zip 打不开（损坏或加密，错误码 ' . $rc . '）'), 500); }

if (!is_dir(SITE_BASE)) { @mkdir(SITE_BASE, 0755, true); }
$tmp = SITE_BASE . '/.tmp-' . $code . '-' . bin2hex(random_bytes(4));
if (!@mkdir($tmp, 0755, true)) { $zip->close(); pk_json(array('ok' => false, 'error' => '无法创建临时目录'), 500); }

$allow = pk_allow();
$n = $zip->numFiles;
$written = 0; $bytes = 0; $skipped = array();

for ($i = 0; $i < $n; $i++) {
    if ($written >= PK_MAX_FILES) { $skipped[] = '超出文件数上限 ' . PK_MAX_FILES; break; }

    $name = (string) $zip->getNameIndex($i);
    if ($name === '' || substr($name, -1) === '/') { continue; }   /* 目录条目 */

    /* zip-slip 防线：拒绝绝对路径、.. 段、空字节、反斜杠路径 */
    if (strpos($name, "\0") !== false) { $skipped[] = $name . '（含空字节）'; continue; }
    $name = str_replace('\\', '/', $name);
    if ($name[0] === '/') { $skipped[] = $name . '（绝对路径）'; continue; }
    $parts = explode('/', $name);
    $bad = false;
    foreach ($parts as $p) {
        if ($p === '..' || $p === '.') { $bad = true; break; }
    }
    if ($bad) { $skipped[] = $name . '（路径穿越）'; continue; }

    $e = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
    if ($e === '' || !isset($allow[$e])) { $skipped[] = $name . '（类型不允许）'; continue; }

    $st = @$zip->statIndex($i);
    $sz = $st ? (int) $st['size'] : 0;
    if ($sz > PK_MAX_FILE) { $skipped[] = $name . '（单文件超 64MB）'; continue; }
    if ($bytes + $sz > PK_MAX_TOTAL) { $skipped[] = $name . '（总计超 512MB）'; break; }

    $dest = $tmp . '/' . $name;
    $dir = dirname($dest);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { $skipped[] = $name . '（目录建不出来）'; continue; }

    /* 用流拷贝，绝不把整个文件读进内存（2G 机器） */
    $in = @$zip->getStream($name);
    if (!$in) { $skipped[] = $name . '（读不出内容）'; continue; }
    $out = @fopen($dest, 'wb');
    if (!$out) { @fclose($in); $skipped[] = $name . '（写不进去）'; continue; }
    $got = 0;
    while (!feof($in)) {
        $buf = fread($in, 262144);
        if ($buf === false || $buf === '') { break; }
        $got += strlen($buf);
        if ($got > PK_MAX_FILE) { break; }      /* 声明的 size 可以撒谎，实际字节再兜一层 */
        fwrite($out, $buf);
    }
    fclose($out); fclose($in);
    @chmod($dest, 0644);
    $written++;
    $bytes += $got;
}
$zip->close();

/* 空目录说明压缩包结构不对，直接失败比留个空壳好 */
if ($written === 0) {
    pk_rmdir($tmp);
    pk_json(array('ok' => false, 'error' => '压缩包里没有可用的网页文件',
        'skipped' => array_slice($skipped, 0, 20)), 415);
}

/* 原子替换：旧目录挪开→新目录就位→删旧 */
if (is_dir($siteDir)) {
    $old = SITE_BASE . '/.old-' . $code . '-' . bin2hex(random_bytes(4));
    @rename($siteDir, $old);
    if (!@rename($tmp, $siteDir)) {
        @rename($old, $siteDir);   /* 换不上去就把旧的恢复，别把用户站点搞没 */
        pk_rmdir($tmp);
        pk_json(array('ok' => false, 'error' => '解包目录替换失败'), 500);
    }
    pk_rmdir($old);
} else {
    if (!@rename($tmp, $siteDir)) {
        pk_rmdir($tmp);
        pk_json(array('ok' => false, 'error' => '解包目录就位失败'), 500);
    }
}

/* 入口文件探测，返回给前端直接点 */
$entry = '';
foreach (array('index.html', 'index.htm', 'main.html') as $cand) {
    if (is_file($siteDir . '/' . $cand)) { $entry = $cand; break; }
}
if ($entry === '') {
    foreach ((array) @scandir($siteDir) as $f) {
        if (substr($f, -5) === '.html' || substr($f, -4) === '.htm') { $entry = $f; break; }
    }
}

pk_json(array(
    'ok'      => true,
    'c'       => $code,
    'files'   => $written,
    'bytes'   => $bytes,
    'skipped' => array_slice($skipped, 0, 20),
    'skipped_total' => count($skipped),
    'entry'   => $entry,
    'url'     => '/p/' . $code . '/',
));
