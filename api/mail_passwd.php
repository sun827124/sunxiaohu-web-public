<?php
/**
 * 邮箱改密码（仅管理员）
 * POST /api/mail_passwd.php {email, pass}
 * 实际写入由 root 侧脚本完成（www-data 无权直接改 vmail 库），
 * 经 sudoers 白名单限定，只能跑这一条命令。
 */
require __DIR__ . '/bootstrap.php';

$raw = file_get_contents('php://input');
$d = json_decode($raw, true);
if (!is_array($d)) { $d = $_POST; }
if (!admin_authed_body($d)) { json_err('需要管理员权限', 403); }

$email = trim((string) ($d['email'] ?? ''));
$pass  = (string) ($d['pass'] ?? '');

if (!preg_match('/^[a-z0-9._%+-]+@sunxiaohu\.top$/i', $email)) { json_err('邮箱不合法'); }
if (strlen($pass) < 8 || strlen($pass) > 64) { json_err('密码需 8-64 位'); }

$cmd = '/usr/bin/sudo -n /usr/bin/python3 /root/mail_passwd.py '
     . escapeshellarg(strtolower($email)) . ' ' . escapeshellarg($pass);
$out = array();
$code = 0;
exec($cmd . ' 2>&1', $out, $code);
$msg = trim(implode(' ', $out));

if ($code === 0) {
    json_out(array('ok' => true, 'email' => $email));
}
json_out(array('ok' => false, 'error' => $msg !== '' ? $msg : ('失败（退出码 ' . $code . '）')), 200);
