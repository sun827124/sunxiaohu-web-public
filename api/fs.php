<?php
/**
 * 文件闪送（私密文件分享）
 *
 * 存储：/home/fs（60G 数据盘）→ 站点目录外，nginx 不直接暴露，只能经 PHP 鉴权后下载
 * 上传：仅管理员（后台页面 / admin API）
 * 下载：知道短码即可下载（链接本身即凭证），支持有效期 + 下载次数上限 + 密码（可选）
 *
 * GET  /api/fs.php?action=list            （管理员）我的分享列表
 * POST /api/fs.php?action=del&id=N        （管理员）删除（同时删文件）
 * GET  /f/<code>                          下载页（HTML）
 * GET  /f/<code>?d=1                      实际文件流
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mn_mail.php';

$STORE = '/home/fs';
$DBF   = dirname(__DIR__) . '/private/fs_index.json';

function fs_read() {
    global $DBF;
    if (!is_readable($DBF)) { return array(); }
    $j = json_decode((string) @file_get_contents($DBF), true);
    return is_array($j) ? $j : array();
}
function fs_write($idx) {
    global $DBF;
    @file_put_contents($DBF . '.tmp', json_encode($idx, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($DBF . '.tmp', 0640);
    @rename($DBF . '.tmp', $DBF);
}
function fs_code() {
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
    do {
        $s = '';
        for ($i = 0; $i < 7; $i++) { $s .= $alpha[random_int(0, strlen($alpha) - 1)]; }
        $exists = false;
        foreach (fs_read() as $k => $_) { if ($k === $s) { $exists = true; break; } }
    } while ($exists);
    return $s;
}
function fs_hsize($b) {
    $u = array('B', 'KB', 'MB', 'GB');
    $i = 0;
    while ($b >= 1024 && $i < 3) { $b /= 1024; $i++; }
    return round($b, $i ? 1 : 0) . ' ' . $u[$i];
}
function fs_page($html, $code = 200) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo $html;
    exit;
}
function fs_shell($title, $body, $code = 200) {
    fs_page('<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
      . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
      . '<title>' . htmlspecialchars($title) . ' · 闪送</title><style>'
      . ':root{--bg:#f5f3ec;--s:#fffdf7;--l:#e5e2d7;--ink:#26251f;--m:#8a877e;--b:#12a150;--bd:#0a7d3b}'
      . '@media(prefers-color-scheme:dark){:root{--bg:#17161a;--s:#212026;--l:#33323a;--ink:#ecead9;--m:#9a978c;--b:#2fbf6a;--bd:#7fe0a8}}'
      . '*{box-sizing:border-box}body{margin:0;padding:40px 16px;background:var(--bg);color:var(--ink);'
      . 'font:14px/1.7 -apple-system,"Segoe UI","Microsoft YaHei",sans-serif;display:flex;justify-content:center;align-items:flex-start;min-height:100vh}'
      . '.c{max-width:420px;width:100%;background:var(--s);border:1px solid var(--l);border-radius:14px;padding:26px 22px}'
      . 'h1{font-size:19px;margin:0 0 4px}.muted{color:var(--m);font-size:12.5px;margin:0 0 16px}'
      . 'dl{margin:0 0 16px;font-size:13px;display:grid;grid-template-columns:70px 1fr;gap:5px 10px}'
      . 'dt{color:var(--m)}dd{margin:0;word-break:break-all}'
      . 'a.btn,button.btn{display:block;text-align:center;text-decoration:none;background:var(--b);color:#fff;border:0;'
      . 'border-radius:10px;padding:12px;font:inherit;font-size:14px;font-weight:600;cursor:pointer;width:100%}'
      . 'input{width:100%;padding:11px;border:1px solid var(--l);border-radius:10px;font:inherit;background:var(--s);color:var(--ink);margin-bottom:10px}'
      . 'i.big{display:block;font-size:40px;text-align:center;margin-bottom:8px;font-style:normal}'
      . '.err{color:#b91c1c;font-size:12.5px;margin-top:10px;text-align:center}'
      . 'footer{margin-top:14px;text-align:center;font-size:11.5px;color:var(--m)}'
      . 'footer a{color:var(--bd);text-decoration:none}</style></head><body><div class="c">'
      . $body . '<footer><a href="https://sunxiaohu.top/">← 返回名片</a></footer></div></body></html>', $code);
}

/* ---------- 下载页 / 文件流 ---------- */
if (isset($_GET['code'])) {
    $code = preg_replace('/[^a-z0-9]/', '', (string) $_GET['code']);
    $idx = fs_read();
    if ($code === '' || !isset($idx[$code])) { fs_shell('链接不存在', '<i class="big">🚫</i><h1>链接不存在</h1><p class="muted">可能已被删除或链接有误。</p>', 404); }
    $it = $idx[$code];
    $file = $STORE . '/' . $it['f'];

    if (!empty($it['exp']) && time() > (int) $it['exp']) { fs_shell('已过期', '<i class="big">⏳</i><h1>链接已过期</h1><p class="muted">分享链接在 ' . date('Y-m-d H:i', (int) $it['exp']) . ' 到期。</p>'); }
    if (isset($it['max']) && (int) $it['max'] > 0 && (int) $it['n'] >= (int) $it['max']) { fs_shell('次数用完', '<i class="big">🔒</i><h1>下载次数已用完</h1><p class="muted">这条链接已被下载 ' . (int) $it['n'] . ' 次。</p>'); }
    if (!is_readable($file)) { fs_shell('文件已不在', '<i class="big">❓</i><h1>文件已不存在</h1><p class="muted">号主可能已清理。</p>', 404); }

    /* 密码校验 */
    if (!empty($it['p'])) {
        $post = json_decode((string) file_get_contents('php://input'), true);
        $try = isset($_POST['pwd']) ? (string) $_POST['pwd'] : (is_array($post) && isset($post['pwd']) ? (string) $post['pwd'] : '');
        if ($try === '' || !hash_equals((string) $it['p'], $try)) {
            fs_shell('需要密码', '<i class="big">🔑</i><h1>需要访问密码</h1>'
              . '<p class="muted">「' . htmlspecialchars($it['n_name']) . '」受密码保护。</p>'
              . '<form method="post"><input type="password" name="pwd" placeholder="请输入密码" autofocus>'
              . '<button class="btn" type="submit">取 文件</button></form>'
              . (isset($_POST['pwd']) ? '<p class="err">密码不对，再试试</p>' : ''));
        }
    }

    /* 下载 */
    if (isset($_GET['d'])) {
        $idx[$code]['n'] = (int) $idx[$code]['n'] + 1;
        $idx[$code]['last'] = time();
        fs_write($idx);
        while (ob_get_level()) { ob_end_clean(); }
        $safe = preg_replace('/[^\x20-\x7e]/u', '', $it['n_name']);
        if ($safe === '') { $safe = 'file'; }
        header('Content-Type: ' . (isset($it['mime']) ? $it['mime'] : 'application/octet-stream'));
        header('Content-Length: ' . filesize($file));
        header('Content-Disposition: attachment; filename="' . addslashes($safe) . '"; filename*=UTF-8\'\'' . rawurlencode($it['n_name']));
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        exit;
    }

    $left = null;
    if (!empty($it['exp'])) {
        $d = ((int) $it['exp'] - time()) / 86400;
        $left = $d >= 1 ? round($d, 1) . ' 天' : max(1, round($d * 24)) . ' 小时';
    }
    fs_shell($it['n_name'], '<i class="big">' . (isset($it['icon']) ? $it['icon'] : '📦') . '</i>'
      . '<h1>' . htmlspecialchars($it['n_name']) . '</h1>'
      . '<p class="muted">号主分享给你的文件</p>'
      . '<dl><dt>大小</dt><dd>' . fs_hsize((int) $it['s']) . '</dd>'
      . (isset($it['max']) && (int) $it['max'] > 0 ? '<dt>剩余次数</dt><dd>' . max(0, (int) $it['max'] - (int) $it['n']) . ' / ' . (int) $it['max'] . '</dd>' : '')
      . ($left !== null ? '<dt>有效期</dt><dd>剩 ' . $left . '</dd>' : '')
      . (!empty($it['p']) ? '<dt>密码</dt><dd>需要</dd>' : '')
      . '</dl>'
      . '<a class="btn" href="/f/' . $code . '?d=1">⬇ 下载文件</a>');
}

/* ---------- 管理接口 ---------- */
$method = $_SERVER['REQUEST_METHOD'];
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST + (isset($_GET['action']) ? array('action' => $_GET['action']) : array()); }
$action = isset($data['action']) ? (string) $data['action'] : (isset($_GET['action']) ? (string) $_GET['action'] : '');

if (!admin_authed()) {
    $s = isset($_GET['secret']) ? (string) $_GET['secret'] : (isset($data['secret']) ? (string) $data['secret'] : '');
    if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) { json_err('需要管理员登录', 403); }
}

if ($action === 'list') {
    $idx = fs_read();
    $out = array();
    foreach ($idx as $c => $it) {
        $out[] = array('code' => $c, 'name' => $it['n_name'], 'size' => (int) $it['s'],
                       'n' => (int) $it['n'], 'max' => isset($it['max']) ? (int) $it['max'] : 0,
                       'exp' => isset($it['exp']) ? (int) $it['exp'] : 0, 'has_pwd' => !empty($it['p']),
                       'created' => isset($it['c_at']) ? date('Y-m-d H:i', $it['c_at']) : '-',
                       'url' => 'https://sunxiaohu.top/f/' . $c);
    }
    usort($out, function ($a, $b) { return $b['created'] < $a['created'] ? -1 : 1; });
    json_out(array('ok' => true, 'list' => $out, 'used_bytes' => array_sum(array_column($out, 'size'))));
}

if ($action === 'del') {
    $code = preg_replace('/[^a-z0-9]/', '', (string) ($_POST['code'] ?? $data['code'] ?? $_GET['code'] ?? ''));
    $idx = fs_read();
    if ($code === '' || !isset($idx[$code])) { json_err('不存在'); }
    @unlink($STORE . '/' . $idx[$code]['f']);
    unset($idx[$code]);
    fs_write($idx);
    json_out(array('ok' => true));
}

if ($action === 'mkpwd') {
    /* 给已有链接改密码：{code, pwd} */
    $code = preg_replace('/[^a-z0-9]/', '', (string) ($data['code'] ?? ''));
    $idx = fs_read();
    if (!isset($idx[$code])) { json_err('不存在'); }
    $pw = trim((string) ($data['pwd'] ?? ''));
    $idx[$code]['p'] = $pw === '' ? '' : $pw;
    fs_write($idx);
    json_out(array('ok' => true, 'has_pwd' => $pw !== ''));
}

json_err('未知 action');
