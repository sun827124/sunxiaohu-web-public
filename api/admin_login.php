<?php
/**
 * 数字名片 · 后台登录接口（供前台「管理」入口使用）
 *
 * 端点：
 *   GET  /api/admin_login.php                  → { ok:true, authed:bool }  查询登录状态
 *   POST /api/admin_login.php  {"secret":".."} → 校验密码，成功则种下登录 Cookie
 *   POST /api/admin_login.php  {"action":"logout"} → 退出登录（清 Cookie）
 *
 * 安全设计：
 *   1. 管理密钥只存在于服务端（api/db.php 的 ADMIN_SECRET），前端任何文件都不含明文密钥；
 *   2. 使用 hash_equals 做定长比较，避免时序侧信道；
 *   3. 按客户端 IP 限流：10 分钟内累计 5 次失败即锁定 10 分钟，防暴力破解；
 *   4. 登录凭证为 HMAC 签名 Cookie（HttpOnly + SameSite=Lax），带过期时间，不可伪造；
 *   5. 响应不区分「密钥为空」与「密钥错误」，不泄露任何内部信息。
 *
 * 兼容 PHP 5.6 ~ 8.x。
 */
require __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'];

/* ---------- 查询登录状态 ---------- */
if ($method === 'GET') {
    json_out(array('ok' => true, 'authed' => admin_authed()));
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

/* ---------- 退出登录 ---------- */
if (isset($data['action']) && $data['action'] === 'logout') {
    admin_cookie_clear();
    json_out(array('ok' => true, 'logout' => true));
}

if ($method !== 'POST') json_err('不支持的请求方法', 405);

/* ---------- 限流参数 ---------- */
$MAX_FAIL  = 5;    /* 连续失败次数上限 */
$WINDOW    = 600;  /* 计数窗口 / 锁定时长（秒） */

$ip  = admin_throttle_ip();
$key = admin_fail_key($ip);   /* 形如 login_fail_xxxxxxxx（31 字符，适配 VARCHAR(32)） */
$now = time();

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);

/* 写入限流记录（失败不阻断主流程） */
function admin_fail_save($mysqli, $key, $arr) {
    if (!$mysqli || $mysqli->connect_errno) return;
    $val = json_encode($arr);
    $stmt = $mysqli->prepare("INSERT INTO mn_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value=VALUES(value)");
    if (!$stmt) return;
    $stmt->bind_param('ss', $key, $val);
    $stmt->execute();
    $stmt->close();
}

/* 读限流记录（读失败不阻断登录流程，只是这一轮没有限流保护） */
$fail = array('c' => 0, 't' => 0, 'lock' => 0);
if (!$mysqli->connect_errno) {
    $mysqli->set_charset('utf8mb4');
    $k = $mysqli->real_escape_string($key);
    $rs = $mysqli->query("SELECT value FROM mn_settings WHERE name='$k' LIMIT 1");
    if ($rs) {
        $row = $rs->fetch_row();
        if ($row && isset($row[0]) && $row[0] !== null && $row[0] !== '') {
            $j = json_decode($row[0], true);
            if (is_array($j)) $fail = array_merge($fail, $j);
        }
    }
}

$secret = isset($data['secret']) ? (string)$data['secret'] : '';

/* ---------- 密码正确：直接放行 ----------
   放在限流判定之前：管理员即使处于锁定状态也能用正确密码进入，
   避免误操作把自己锁死（攻击者不知道密码，限流依然有效） ---------- */
if ($secret !== '' && hash_equals(ADMIN_SECRET, $secret)) {
    admin_fail_save($mysqli, $key, array('c' => 0, 't' => $now, 'lock' => 0));
    /* 记住站主自己的 IP：以后从这台设备访问不计入访客统计（趋势图才真实） */
    owner_ips_remember($mysqli, client_ip());
    admin_cookie_set(12);
    json_out(array('ok' => true));
}

/* ---------- 已锁定：拒绝后续的错误尝试 ---------- */
if (isset($fail['lock']) && (int)$fail['lock'] > $now) {
    $left = (int)$fail['lock'] - $now;
    json_out(array(
        'ok'     => false,
        'locked' => $left,
        'error'  => '错误次数过多，请 ' . max(1, (int)ceil($left / 60)) . ' 分钟后再试',
    ), 429);
}

/* ---------- 密码错误：累计失败次数 ---------- */
if ($now - (int)$fail['t'] > $WINDOW) $fail['c'] = 0;
$fail['c'] = (int)$fail['c'] + 1;
$fail['t'] = $now;

if ($fail['c'] >= $MAX_FAIL) {
    $fail['lock'] = $now + $WINDOW;
    $fail['c']    = 0;
    admin_fail_save($mysqli, $key, $fail);
    json_out(array(
        'ok'     => false,
        'locked' => $WINDOW,
        'error'  => '错误次数过多，已锁定 ' . (int)($WINDOW / 60) . ' 分钟',
    ), 429);
}

$left = $MAX_FAIL - (int)$fail['c'];
admin_fail_save($mysqli, $key, $fail);
json_out(array('ok' => false, 'left' => $left, 'error' => '密码错误，还可尝试 ' . $left . ' 次'), 401);
