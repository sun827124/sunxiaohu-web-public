<?php
/**
 * 告警规则管理（号主面板）
 *  · 列出全部规则，实时开关 / 改阈值 / 改冷却
 *  · 显示每条规则的当前值与最近命中时间
 *  · 保存到 private/alert_rules.json（引擎 5 分钟一读）
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';

$BASE = dirname(__DIR__);
$RF = $BASE . '/private/alert_rules.json';
$HF = $BASE . '/private/alert_history.json';
$secret = get_secret();
$q = ($secret !== '') ? ('?secret=' . rawurlencode($secret)) : '';

$rules = is_readable($RF) ? (json_decode((string) @file_get_contents($RF), true) ?: array()) : array();
if (!is_array($rules) || !$rules) { $rules = array(); }
$hist = is_readable($HF) ? (json_decode((string) @file_get_contents($HF), true) ?: array()) : array();

$msg = '';
if (isset($_POST['save']) && admin_authed()) {
    $new = array();
    foreach ($rules as $r) {
        $id = (string)$r['id'];
        $r['enabled'] = isset($_POST['en_' . $id]) && $_POST['en_' . $id] === '1';
        $r['threshold'] = isset($_POST['th_' . $id]) ? max(0, (int)$_POST['th_' . $id]) : (int)($r['threshold'] ?? 1);
        $r['cooldown_min'] = isset($_POST['cd_' . $id]) ? max(0, (int)$_POST['cd_' . $id]) : (int)($r['cooldown_min'] ?? 30);
        $new[] = $r;
    }
    $tmp = $RF . '.tmp';
    file_put_contents($tmp, json_encode($new, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    chmod($tmp, 0640); @chown($tmp, 0); @chgrp($tmp, 33);
    rename($tmp, $RF);
    $msg = '规则已保存，引擎将在 5 分钟内生效。';
    $rules = $new;
}
function e($x) { return htmlspecialchars((string)$x, ENT_QUOTES); }
$sevColor = array('critical' => '#b91c1c', 'high' => '#c2410c', 'medium' => '#92400e', 'low' => '#4b5563');
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('告警规则', adm_style_alert_rules()); ?>
<?php $ADM_NAV_CUR = 'arules'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php<?= e($q) ?>">&larr; 返回后台</a>
<div class="card"><h1>🔔 告警规则引擎</h1>
<p class="mut">规则存在服务器 <code>private/alert_rules.json</code>，引擎每 5 分钟评估一次；命中即发邮件（按规则冷却）。<b>只发信，不做任何处置</b>。</p>
<?php if ($msg !== ''): ?><div class="msg"><?= e($msg) ?></div><?php endif; ?>
</div>

<div class="card">
<form method="post">
<table>
<tr><th>规则</th><th>指标</th><th>阈值</th><th>冷却(分)</th><th>启用</th><th>最近命中</th></tr>
<?php foreach ($rules as $r):
  $id = (string)$r['id'];
  $h = $hist[$id] ?? array();
  $sv = (string)($r['severity'] ?? 'medium');
?>
<tr>
  <td><b><?= e($r['name'] ?? $id) ?></b><div class="hist"><?= e($id) ?></div></td>
  <td class="hist"><?= e($r['metric'] ?? '') ?> <?= e($r['op'] ?? '') ?><br>
      <span class="sev" style="background:<?= $sevColor[$sv] ?? '#4b5563' ?>"><?= e($sv) ?></span></td>
  <td><input type="number" name="th_<?= e($id) ?>" value="<?= (int)($r['threshold'] ?? 1) ?>" min="0"></td>
  <td><input type="number" name="cd_<?= e($id) ?>" value="<?= (int)($r['cooldown_min'] ?? 30) ?>" min="0"></td>
  <td><label class="sw"><input type="checkbox" name="en_<?= e($id) ?>" value="1"<?= !empty($r['enabled']) ? ' checked' : '' ?>>
      <span class="<?= !empty($r['enabled']) ? 'on' : 'off' ?>"><?= !empty($r['enabled']) ? '开' : '关' ?></span></label></td>
  <td class="hist"><?= !empty($h['last_time']) ? e($h['last_time']) . '<br>值=' . (int)($h['last_value'] ?? 0) . ' 次数=' . (int)($h['count'] ?? 0) : '未触发' ?></td>
</tr>
<?php endforeach; ?>
</table>
<div style="margin-top:12px"><button type="submit" name="save" value="1">保存规则</button></div>
</form>
</div>

<div class="card"><h1 style="font-size:15px">说明</h1>
<p class="mut">
· <b>指标</b>：可取 cowrie(登录成功数)、lures:类型、rs_attacks:签名、canary、integrity、pipeline、trend、stats、profiles<br>
· <b>阈值</b>：窗口内达到该值即触发（窗口长度见 alert_rules.json 的 window_min）<br>
· <b>冷却</b>：同规则两次触发之间的最小间隔（分钟），防轰炸<br>
· <b>金丝雀规则默认关闭</b>——已有 canary_alert.py 每分钟专职发送，避免重复
</p></div>
</div></body></html>
