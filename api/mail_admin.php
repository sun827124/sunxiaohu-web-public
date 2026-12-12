<?php
/**
 * 邮箱管理接口（仅管理员）
 * POST /api/mail_admin.php {action, ...}
 *   create  {email:<前缀>, pass, name, fwd}
 *   delete  {email}
 *   rename  {email, new_email:<新前缀>}
 *   setname {email, name}
 *   passwd  {email, pass}
 *   list    {}
 * 实际写入由 root 侧脚本完成（参数走 stdin，不出现在进程列表）。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mn_mail.php';

$raw = file_get_contents('php://input');
$d = json_decode($raw, true);
if (!is_array($d)) { $d = $_POST; }
if (!admin_authed_body($d)) { json_err('需要管理员权限', 403); }

$action = (string) ($d['action'] ?? '');
$ALLOWED = array('create', 'delete', 'rename', 'setname', 'passwd', 'list');
if (!in_array($action, $ALLOWED, true)) { json_err('参数错误'); }

/* 组装给 root 脚本的 JSON（只放白名单字段，避免注入多余键） */
$payload = array();
if ($action === 'list') {
    $payload = array();
} elseif ($action === 'create') {
    $payload = array(
        'email' => (string) ($d['email'] ?? ''),
        'pass'  => (string) ($d['pass'] ?? ''),
        'name'  => mb_substr(trim((string) ($d['name'] ?? '')), 0, 60),
        'fwd'   => (string) ($d['fwd'] ?? ''),
    );
} elseif ($action === 'rename') {
    $payload = array('email' => (string) ($d['email'] ?? ''),
                     'new_email' => (string) ($d['new_email'] ?? ''));
} elseif ($action === 'setname') {
    $payload = array('email' => (string) ($d['email'] ?? ''),
                     'name' => (string) ($d['name'] ?? ''));
} else {
    $payload = array('email' => (string) ($d['email'] ?? ''));
    if ($action === 'passwd') { $payload['pass'] = (string) ($d['pass'] ?? ''); }
}

/* PHP 空 array() 会被编码成 JSON 数组 []，而 root 脚本要求 object → list 显式给 {} */
$json = ($action === 'list') ? '{}' : json_encode($payload, JSON_UNESCAPED_UNICODE);

/* 参数经 stdin 传递：命令行里只有固定的 action，不含任何用户数据 */
$cmd = 'printf %s ' . escapeshellarg(base64_encode($json))
     . ' | /usr/bin/base64 -d | /usr/bin/sudo -n /usr/bin/python3 /root/mail_admin.py '
     . escapeshellarg($action) . ' 2>&1';

$out = array();
$code = 0;
exec($cmd, $out, $code);
$text = trim(implode("\n", $out));

$j = json_decode($text, true);

if ($action === 'list') {
    if ($code === 0 && is_array($j)) { json_out(array('ok' => true, 'boxes' => $j)); }
    json_out(array('ok' => false, 'error' => $text !== '' ? $text : ('失败（' . $code . '）')), 200);
}

if ($code === 0 && is_array($j) && !empty($j['ok'])) {
    /* 清单由 root 脚本自己在 finally 里刷新（www-data 无权跑别的 root 命令） */
    json_out(array('ok' => true) + $j);
}

json_out(array('ok' => false, 'error' => $text !== '' ? $text : ('失败（退出码 ' . $code . '）')), 200);
