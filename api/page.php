<?php
/**
 * 文件库 · 网页直出 v2（2026-12-09 新增 A1 多文件支持）
 *
 * 号主要的是「传个网页上去，在浏览器里就能看」。单文件版只能跑一个裸 html，
 * 真网页都有 style.css / app.js / 图片在同级目录，所以这里支持两种形态：
 *
 *   GET /p/<code>            → 单文件直出（原行为）
 *   GET /p/<code>/<path...>  → 站点目录直出（zip 解包后整站可跑，css/js/图片相对路径全生效）
 *
 * 站点目录：/home/site/<code>/   （在 /home 分区上，与 /home/files 同盘；
 *            站点目录外、nginx 不直出，只有这个文件会读它）
 *
 * 四条硬约束，任何一条不满足就 404（不给"存在但没权限"的信号）：
 *   1. 只认号主（后台 Cookie / ?secret= / X-Admin-Secret）
 *   2. 只认白名单扩展（网页类）；非网页类走 /p/<code>/ 一律 404
 *   3. 路径规范化后必须仍在 /home/site/<code>/ 内（防 ../ 穿越）
 *   4. 不执行任何服务端脚本：.php/.py/.sh 等在这里一律 404 ——
 *      想在服务端跑代码请走 /api/run.php（那有超时与沙箱约束）
 *
 * 沙箱 CSP（2026-12-09 实测修正）：
 *   原来只写 `sandbox allow-scripts`。安全，但 sandbox 不带 allow-same-origin 时
 *   页面变成**不透明源**，server 层 CSP 的 `default-src 'self'` 就不匹配任何 URL ——
 *   实测整站的 css/js/图片全被拦，页面裸奔成一堆黑字。
 *   所以必须加 allow-same-origin。代价是页内 JS 能读 document.cookie，
 *   但 /p/ 本身只认号主登录、内容也是号主自己传的，等同「自己的页面操作自己的站」。
 *   仍不给 allow-top-navigation：防止上传页把整个标签页跳走。
 */
define('PAGE_CSP',
    'sandbox allow-scripts allow-same-origin allow-popups allow-forms allow-modals');
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

define('PAGE_SITE_DIR', '/home/site');

/* 能在浏览器里直接渲染的扩展 → MIME */
$WEB = array(
    'html' => 'text/html; charset=utf-8', 'htm' => 'text/html; charset=utf-8',
    'xhtml' => 'application/xhtml+xml; charset=utf-8',
    'svg' => 'image/svg+xml', 'css' => 'text/css; charset=utf-8',
    'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
    'json' => 'application/json; charset=utf-8', 'txt' => 'text/plain; charset=utf-8',
    'xml' => 'application/xml; charset=utf-8',
    'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
    'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
    'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mp3' => 'audio/mpeg',
    'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
    'pdf' => 'application/pdf',
);

function p_404() {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo 'not found';
    exit;
}

if (!fstore_auth()) { p_404(); }

/* ---------- 解析请求：/p/<code> 或 /p/<code>/<sub> ---------- */
/* nginx 把 /p/xxx 重写成 ?c=xxx；子路径由 page.php 自己从 REQUEST_URI 解 */
$rawUri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
$sub = '';
if (preg_match('#^/p/([a-z0-9-]{2,24})(?:/(.*))?$#', parse_url($rawUri, PHP_URL_PATH) ?: '', $m)) {
    $code = $m[1];
    $sub  = isset($m[2]) ? (string) $m[2] : '';
} else {
    $code = preg_replace('/[^a-z0-9-]/', '', strtolower((string) (isset($_GET['c']) ? $_GET['c'] : (isset($_GET['code']) ? $_GET['code'] : ''))));
}
if ($code === '') { p_404(); }

$idx = fstore_load();
if (!isset($idx[$code])) { p_404(); }

/* 子路径模式：必须存在解包目录 */
$siteDir = PAGE_SITE_DIR . '/' . $code;
$useDir  = ($sub !== '' || is_dir($siteDir));

if ($useDir && is_dir($siteDir)) {
    /* ---------- 目录模式：按子路径取文件 ---------- */
    $rel = $sub === '' ? 'index.html' : $sub;
    /* 规范化：解码后禁止 .. 与空字节，禁止绝对路径 */
    $rel = rawurldecode($rel);
    if ($rel === '' || strpos($rel, "\0") !== false) { p_404(); }
    $rel = ltrim(str_replace('\\', '/', $rel), '/');
    /* index 兜底：/p/<code>/dir/ → dir/index.html */
    if (substr($rel, -1) === '/') { $rel .= 'index.html'; }

    $full = $siteDir . '/' . $rel;
    $real = realpath($full);
    $realRoot = realpath($siteDir);
    if ($real === false || $realRoot === false) { p_404(); }
    /* 穿越防线：真实路径必须仍在站点根之下（realpath 已经解掉 ../ 与软链） */
    if (strpos($real, $realRoot . '/') !== 0) { p_404(); }
    if (!is_file($real) || !is_readable($real)) { p_404(); }

    $ext = strtolower((string) pathinfo($real, PATHINFO_EXTENSION));
    /* 服务端脚本绝不在这里直出（那等于把上传的 php 变成可执行后端） */
    if (in_array($ext, array('php', 'php3', 'php4', 'php5', 'phtml', 'phar', 'py', 'sh', 'bash',
                             'rb', 'pl', 'pm', 'lua', 'cgi', 'fcgi', 'asp', 'aspx', 'jsp'), true)) {
        p_404();
    }
    if (!isset($WEB[$ext])) { p_404(); }

    $size = (int) @filesize($real);
    header('Content-Type: ' . $WEB[$ext]);
    header('Content-Length: ' . $size);
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Content-Security-Policy: ' . PAGE_CSP);
    header('Cache-Control: private, max-age=0, no-store');

    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') { exit; }
    $fp = @fopen($real, 'rb');
    if (!$fp) { p_404(); }
    while (!feof($fp)) {
        $buf = fread($fp, 262144);
        if ($buf === false || $buf === '') { break; }
        echo $buf;
        flush();
        if (connection_aborted()) { break; }
    }
    fclose($fp);
    exit;
}

/* ---------- 单文件模式（原有行为） ---------- */
if ($sub !== '') { p_404(); }   /* 有子路径但没有站点目录 → 没有这个文件 */

$ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($idx[$code]['e']) ? $idx[$code]['e'] : '')));
if (!isset($WEB[$ext])) { p_404(); }

$file = '/home/files/' . $code . '.' . $ext;
if (!is_file($file)) { p_404(); }
$real = realpath($file);
if ($real === false || strpos($real, '/home/files/') !== 0) { p_404(); }

$size = (int) @filesize($real);
header('Content-Type: ' . $WEB[$ext]);
header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
/* 沙箱：脚本可跑，但拿不到 Cookie 也就不能代你操作后台。
   ⚠ 只写 sandbox，不重复声明源策略 —— server 层已发严格 CSP，浏览器取交集。 */
header('Content-Security-Policy: ' . PAGE_CSP);
header('Cache-Control: private, max-age=0, no-store');

if ($_SERVER['REQUEST_METHOD'] === 'HEAD') { exit; }

$fp = @fopen($real, 'rb');
if (!$fp) { p_404(); }
while (!feof($fp)) {
    $buf = fread($fp, 262144);
    if ($buf === false || $buf === '') { break; }
    echo $buf;
    flush();
    if (connection_aborted()) { break; }
}
fclose($fp);
