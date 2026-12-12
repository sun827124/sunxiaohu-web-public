<?php
/**
 * 后台页公共鉴权前言（Wave1 建，Wave6 参数化 · 2026-11-09）
 *
 * include 前可设（都有默认值，老页面零改动）：
 *   $ADM_MODE   'gate'（默认）= panel_guard → tfa_gate → 未登录跳 index
 *               'valve' = 安全阀：不过 2FA 门禁，未登录直接 403（tfa_setup 专用）
 *   $ADM_BACK   非空 = 跳转带 ?back=页面（登录后回跳）
 *   $ADM_SECRET 真值 = 附带 $secret = get_secret()
 *
 * Wave6 统一说明（号主授权的行为变更）：
 *   alert_rules/cockpit 原来是「先跳转后 tfa_gate」且没有种 Cookie —— 已归正为标准序；
 *   friends 原「mysqli 先连接后鉴权」—— 现在先鉴权再连库（省未登录时的 DB 开销）；
 *   tfa_setup 原来没有 panel_guard —— 现在有了（限速保护这个敏感页）。
 */
$__mode = isset($ADM_MODE) ? (string) $ADM_MODE : 'gate';
$__back = isset($ADM_BACK) ? (string) $ADM_BACK : '';

define('MN_CARD', true);
require __DIR__ . '/../api/db.php';
if (is_admin() && !is_admin_cookie()) { admin_cookie_set(12); }
panel_guard();
require_once __DIR__ . '/tfa.php';

if ($__mode === 'valve') {
    if (!admin_authed()) { http_response_code(403); exit('需要管理员权限'); }
} else {
    tfa_gate();
    if (!admin_authed()) {
        header('Location: index.php' . ($__back !== '' ? ('?back=' . urlencode($__back)) : ''));
        exit;
    }
}
if (!empty($ADM_SECRET)) { $secret = get_secret(); }
