<?php
/**
 * 面板二次验证（TOTP / RFC 6238）
 *
 * 状态文件 private/tfa.json：
 *   { enabled:bool, secret:base32, issuer, recovery:[{code,used}], created }
 * 校验通过后种 cookie TFAC（HMAC 绑定 IP+secret，2h 有效），避免每页都要码。
 *
 * 用法（在需要二次验证的入口）：
 *   require_once __DIR__ . '/tfa.php';
 *   tfa_gate();            // 未通过则渲染验证码页并 exit
 */

define('TFA_F', dirname(__DIR__) . '/private/tfa.json');
define('TFA_COOKIE', 'TFAC');
define('TFA_WINDOW', 2400);      /* 前后各 40 分钟容错（两步） */

function tfa_state() {
    if (is_readable(TFA_F)) {
        $j = json_decode((string) @file_get_contents(TFA_F), true);
        if (is_array($j)) {
            $j += array('enabled' => false, 'secret' => '', 'recovery' => array());
            return $j;
        }
    }
    return array('enabled' => false, 'secret' => '', 'issuer' => 'sunxiaohu.top', 'recovery' => array());
}

function tfa_save($st) {
    $tmp = TFA_F . '.tmp';
    @file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($tmp, 0640);
    @chown($tmp, 33); @chgrp($tmp, 33);
    @rename($tmp, TFA_F);
}

/* ---- base32 ---- */
function tfa_b32_decode($s) {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', (string)$s));
    $bits = '';
    foreach (str_split($s) as $ch) {
        $i = strpos($alpha, $ch);
        if ($i === false) { continue; }
        $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
        $out .= chr(bindec(substr($bits, $i, 8)));
    }
    return $out;
}
function tfa_b32_encode($bin) {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $ch) { $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT); }
    $out = '';
    for ($i = 0; $i < strlen($bits); $i += 5) {
        $chunk = substr($bits, $i, 5);
        if (strlen($chunk) < 5) { $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT); }
        $out .= $alpha[bindec($chunk)];
    }
    return $out;
}
function tfa_new_secret($bytes = 20) {
    return tfa_b32_encode(random_bytes($bytes));
}

/* ---- HOTP / TOTP ---- */
function tfa_hotp($key_bin, $counter, $digits = 6) {
    /* 8 字节大端计数器 */
    $ct = '';
    for ($i = 7; $i >= 0; $i--) { $ct .= chr(($counter >> ($i * 8)) & 0xFF); }
    $h = hash_hmac('sha1', $ct, $key_bin, true);
    $off = ord($h[strlen($h) - 1]) & 0x0F;
    $val = ((ord($h[$off]) & 0x7F) << 24) | (ord($h[$off + 1]) << 16)
         | (ord($h[$off + 2]) << 8) | ord($h[$off + 3]);
    return str_pad((string)($val % (int) pow(10, $digits)), $digits, '0', STR_PAD_LEFT);
}
function tfa_totp($secret_b32, $ts = null, $step = 30, $digits = 6) {
    $ts = $ts === null ? time() : $ts;
    return tfa_hotp(tfa_b32_decode($secret_b32), (int) floor($ts / $step));
}
function tfa_verify($secret_b32, $code, $ts = null) {
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== 6) { return false; }
    $ts = $ts === null ? time() : $ts;
    $step = 30;
    $cur = (int) floor($ts / $step);
    foreach (array(-1, 0, 1) as $skew) {
        if (hash_equals(tfa_hotp(tfa_b32_decode($secret_b32), $cur + $skew), $code)) { return true; }
    }
    return false;
}

/* ---- 会话票据（避免每页输码）---- */
function tfa_ticket($secret) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '-';
    return substr(hash_hmac('sha256', 'tfa|' . $ip . '|' . $secret, $secret), 0, 32);
}
function tfa_has_ticket($secret) {
    if (!isset($_COOKIE[TFA_COOKIE])) { return false; }
    return hash_equals(tfa_ticket($secret), (string)$_COOKIE[TFA_COOKIE]);
}
function tfa_set_ticket($secret) {
    setcookie(TFA_COOKIE, tfa_ticket($secret), time() + TFA_WINDOW, '/', '', false, true);
}

/* ---- 恢复码 ---- */
function tfa_make_recovery($n = 10) {
    $out = array();
    for ($i = 0; $i < $n; $i++) {
        $out[] = array('code' => strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)), 'used' => 0);
    }
    return $out;
}
function tfa_use_recovery(&$st, $code) {
    $code = strtoupper(trim((string)$code));
    if ($code === '') { return false; }
    foreach ($st['recovery'] as $i => $r) {
        if (empty($r['used']) && hash_equals((string)$r['code'], $code)) {
            $st['recovery'][$i]['used'] = 1;
            $st['recovery'][$i]['used_at'] = date('Y-m-d H:i:s');
            return true;
        }
    }
    return false;
}

/* ---- 门禁：未过 2FA 则渲染输入页并 exit ---- */
function tfa_gate() {
    $st = tfa_state();
    if (empty($st['enabled']) || $st['secret'] === '') { return; }          /* 未启用 = 放行 */
    if (function_exists('admin_authed') && !admin_authed()) { return; }     /* 未登录交给页面原鉴权 */
    if (tfa_has_ticket($st['secret'])) { return; }                          /* 本设备已验过 */

    /* 回跳目标：当前 path + query（保留 secret），去掉 code 参数 */
    $path = isset($_SERVER['REQUEST_URI']) ? strtok((string)$_SERVER['REQUEST_URI'], '?') : '/admin/';
    $keep = array();
    foreach (explode('&', (string)(isset($_SERVER['QUERY_STRING']) ? $_SERVER['QUERY_STRING'] : '')) as $kv) {
        if ($kv === '' || strpos($kv, 'code=') === 0 || strpos($kv, 'recovery=') === 0) { continue; }
        $keep[] = $kv;
    }
    $back = $path . ($keep ? '?' . implode('&', $keep) : '');

    $code = isset($_POST['code']) ? (string)$_POST['code'] : '';
    $rc   = isset($_POST['recovery']) ? (string)$_POST['recovery'] : '';
    $err  = '';
    if ($code !== '') {
        if (tfa_verify($st['secret'], $code)) { tfa_set_ticket($st['secret']); header('Location: ' . $back); exit; }
        $err = '动态码不正确';
    } elseif ($rc !== '') {
        if (tfa_use_recovery($st, $rc)) { tfa_save($st); tfa_set_ticket($st['secret']); header('Location: ' . $back); exit; }
        $err = '恢复码无效或已使用';
    }

    http_response_code(200);
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
      . '<meta name="viewport" content="width=device-width,initial-scale=1">'
      . '<meta name="robots" content="noindex"><title>二次验证</title><style>'
      . 'body{margin:0;font:14px/1.6 -apple-system,"Segoe UI","Microsoft YaHei",sans-serif;background:#f5f6f8;color:#1f2328;display:flex;min-height:100vh;align-items:center;justify-content:center}'
      . '.c{background:var(--s);border:1px solid var(--l);border-radius:12px;padding:26px;width:340px}'
      . 'h1{font-size:16px;margin:0 0 6px}p{font-size:12.5px;color:var(--m);margin:0 0 14px}'
      . 'input{width:100%;padding:9px 10px;border:1px solid var(--l);border-radius:8px;font:15px ui-monospace,Consolas,monospace;text-align:center;box-sizing:border-box}'
      . 'button{width:100%;margin-top:10px;padding:9px;border:0;border-radius:8px;background:#2563eb;color:#fff;font:14px inherit;cursor:pointer}'
      . '.e{color:#b91c1c;font-size:12.5px;margin:0 0 10px}.s{margin-top:14px}input.rc{font-size:13px;letter-spacing:1px}'
      . '</style></head><body><div class="c"><h1>&#128272; 二次验证</h1>'
      . '<p>该面板已启用动态口令保护，请输入验证器 App 中的 6 位码。</p>'
      . ($err !== '' ? '<p class="e">' . htmlspecialchars($err) . '</p>' : '')
      . '<form method="post" action="' . htmlspecialchars($back) . '"><input name="code" inputmode="numeric" maxlength="6" placeholder="000000" autofocus>'
      . '<button type="submit">验 证</button></form>'
      . '<form method="post" action="' . htmlspecialchars($back) . '" class="s"><input name="recovery" class="rc" placeholder="或一次性恢复码">'
      . '<button type="submit" style="background:#6b7280">使用恢复码</button></form>'
      . '</div></body></html>';
    exit;
}
