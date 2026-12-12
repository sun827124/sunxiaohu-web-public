<?php
/**
 * 面板二次验证设置页（号主专用，用 secret 进入，本身不受 2FA 门禁——安全阀）
 */
$ADM_MODE = 'valve';
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';

$secret = get_secret();
$q = ($secret !== '') ? ('?secret=' . rawurlencode($secret)) : '';
$st = tfa_state();
$act = isset($_POST['act']) ? (string)$_POST['act'] : '';
$msg = ''; $err = '';

if ($act === 'gen') {
    $st['secret'] = tfa_new_secret();
    $st['issuer'] = 'sunxiaohu.top';
    $st['account'] = 'admin';
    $st['created'] = date('Y-m-d H:i:s');
    $st['recovery'] = tfa_make_recovery(10);
    $st['enabled'] = false;
    tfa_save($st);
    $msg = '密钥已生成。请在验证器 App 手动添加下面密钥，再输入当前 6 位码启用。';
} elseif ($act === 'enable') {
    if (tfa_verify($st['secret'], isset($_POST['code']) ? (string)$_POST['code'] : '')) {
        $st['enabled'] = true; tfa_save($st); tfa_set_ticket($st['secret']);
        $msg = '✅ 二次验证已启用（本设备 40 分钟内免码）。务必保存好恢复码。';
    } else { $err = '动态码不正确'; }
} elseif ($act === 'disable') {
    $okc = tfa_verify($st['secret'], isset($_POST['code']) ? (string)$_POST['code'] : '');
    $okr = tfa_use_recovery($st, isset($_POST['recovery']) ? (string)$_POST['recovery'] : '');
    if ($okc || $okr) { $st['enabled'] = false; tfa_save($st); $msg = '二次验证已关闭。'; }
    else { $err = '需要有效动态码或恢复码才能关闭'; }
} elseif ($act === 'regen') {
    if (tfa_verify($st['secret'], isset($_POST['code']) ? (string)$_POST['code'] : '')) {
        $st['recovery'] = tfa_make_recovery(10); tfa_save($st); $msg = '已重新生成恢复码（旧码作废）。';
    } else { $err = '需要动态码'; }
}

$otp = '';
if ($st['secret'] !== '') {
    $otp = 'otpauth://totp/' . rawurlencode($st['issuer'] . ':' . (isset($st['account']) ? $st['account'] : 'admin'))
         . '?secret=' . $st['secret'] . '&issuer=' . rawurlencode($st['issuer'])
         . '&algorithm=SHA1&digits=6&period=30';
}
function e($x){ return htmlspecialchars((string)$x, ENT_QUOTES); }
?><?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('二次验证设置', adm_style_tfa_setup()); ?>
<?php $ADM_NAV_CUR = 'tfa'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php<?= e($q) ?>">&larr; 返回后台</a>
<div class="card"><h1>🔐 面板二次验证（TOTP）</h1>
<p class="mut">状态：<span class="badge <?= empty($st['enabled'])?'off':'on' ?>"><?= empty($st['enabled'])?'未启用':'已启用' ?></span>
<?php if(!empty($st['created'])): ?> · 创建于 <?= e($st['created']) ?><?php endif; ?></p>
<?php if($msg!==''): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
<?php if($err!==''): ?><div class="err"><?= e($err) ?></div><?php endif; ?>
</div>

<?php if ($st['secret'] === ''): ?>
<div class="card"><h1 style="font-size:15px">第一步：生成密钥</h1>
<p class="mut">点击下方按钮生成一个 TOTP 密钥与 10 个恢复码。<b>建议先在别的设备测试流程无误后再启用</b>，避免把自己锁在外面。</p>
<form method="post"><input type="hidden" name="act" value="gen"><button type="submit">生成密钥</button></form>
</div>
<?php else: ?>

<div class="card"><h1 style="font-size:15px">1) 在验证器 App 添加</h1>
<p class="mut">用手机 Google Authenticator / 微软 Authenticator 等，选“手动输入”，填下面密钥（账户名随意，如 sunxiaohu-admin）：</p>
<div class="k" style="font-size:16px;letter-spacing:1px"><?= e(chunk_split($st['secret'], 4, ' ')) ?></div>
<p class="mut">或整条 otpauth 链接（部分 App 可导入）：</p>
<div class="k" style="font-size:11px"><?= e($otp) ?></div>
</div>

<div class="card"><h1 style="font-size:15px">2) 恢复码（务必另存一份）</h1>
<p class="mut">手机不在身边时用其一登录，每个只能用一次。全部用完点底部“重新生成”。</p>
<table class="rec"><?php $half = intdiv(count($st['recovery']),2)+count($st['recovery'])%2;
for($row=0;$row<$half;$row++): echo '<tr>';
for($col=0;$col<2;$col++){ $idx=$row+$col*$half; if(!isset($st['recovery'][$idx])) continue; $rr=$st['recovery'][$idx];
echo '<td class="'.(!empty($rr['used'])?'used':'').'">'.e($rr['code']).'</td>'; } echo '</tr>'; endfor; ?></table>
</div>

<div class="card"><h1 style="font-size:15px">3) <?= empty($st['enabled'])?'启用':'已启用' ?></h1>
<?php if (empty($st['enabled'])): ?>
<form method="post"><input type="hidden" name="act" value="enable">
<p class="mut">输入验证器当前的 6 位码以启用：</p>
<input name="code" inputmode="numeric" maxlength="6" placeholder="000000" style="max-width:160px">
<button type="submit">启用 2FA</button></form>
<?php else: ?>
<form method="post"><input type="hidden" name="act" value="disable">
<p class="mut">关闭需要动态码或恢复码：</p>
<input name="code" maxlength="6" placeholder="动态码" style="max-width:140px;display:inline-block;width:auto">
<input name="recovery" placeholder="或恢复码" style="max-width:160px;display:inline-block;width:auto">
<button type="submit" class="g">关闭 2FA</button></form>
<form method="post" style="margin-top:10px"><input type="hidden" name="act" value="regen">
<input name="code" maxlength="6" placeholder="动态码" style="max-width:140px;display:inline-block;width:auto">
<button type="submit" class="g">重新生成恢复码</button></form>
<?php endif; ?>
</div>
<p class="mut" style="margin:14px 0">提示：启用后所有后台页需先过动态码；本设置页始终可用 secret 进入（用于紧急关闭）。若连 secret 也忘，可在服务器执行 <code>rm private/tfa.json</code> 重置。</p>
<?php endif; ?>
</div></body></html>
