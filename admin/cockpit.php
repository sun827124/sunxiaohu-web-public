<?php
/**
 * 安全驾驶舱（cockpit）—— 一屏总览，下钻到各专项页
 *
 * 数据全部来自现成 JSON（只读聚合，无重查询）：
 *   hp_stats（趋势/分类/TOP）· pipeline（看门狗）· rs_watch（真实站取证）
 *   cowrie_stats（SSH）· attacker_stories（AI 叙事）· hp_lures（最新战果）
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';

$BASE = dirname(__DIR__);
$secret = get_secret();
$jq = htmlspecialchars((string)$secret, ENT_QUOTES);

function cj($p) {
    if (!is_readable($p)) { return array(); }
    $j = json_decode((string) @file_get_contents($p), true);
    return is_array($j) ? $j : array();
}

$stats  = cj($BASE . '/private/hp_stats.json');
$pipe   = cj($BASE . '/private/pipeline.json');
$rsw    = cj($BASE . '/private/rs_watch.json');
$cw     = cj($BASE . '/private/cowrie_stats.json');
$stories = cj($BASE . '/private/attacker_stories.json');
$prf = cj($BASE . '/private/attacker_profiles.json');
$profiles = (array)($prf['profiles'] ?? array());
$scanner_clusters = (array)($prf['scanner_clusters'] ?? array());
/* 全站攻击时段分布（合并所有来源的小时分布） */
$hour_hist = array_fill(0, 24, 0);
foreach ($profiles as $ap) {
    foreach ((array)($ap['hours'] ?? array()) as $hh => $cnt) {
        $hour_hist[(int)$hh] += (int)$cnt;
    }
}
$hour_max = max($hour_hist) ?: 1;
/* 头号攻击者（剔除号主） */
$top_actors = array();
foreach ($profiles as $ap) {
    if (!empty($ap['owner'])) { continue; }
    $top_actors[] = $ap;
}
usort($top_actors, function ($a, $b) { return ($b['score'] ?? 0) <=> ($a['score'] ?? 0); });
$top_actors = array_slice($top_actors, 0, 3);

$amap_n = 0;
foreach (($stats['ips'] ?? array()) as $s) {
    if (!empty($s['geo_country']) && empty($s['is_owner'])) { $amap_n++; }
}

/* 24h 趋势（timeline 48 桶 × 30min）*/
$tl = (array)($stats['timeline'] ?? array());
$tlMax = 1;
foreach ($tl as $b) { if ((int)($b['c'] ?? 0) > $tlMax) { $tlMax = (int)$b['c']; } }

/* 最新战果 8 条 */
$lures = array();
$lf = $BASE . '/private/hp_lures.jsonl';
if (is_readable($lf)) {
    $lines = file($lf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach (array_slice($lines, -60) as $ln) {
        $d = json_decode($ln, true);
        if (is_array($d) && empty($d['owner'])) { $lures[] = $d; }
    }
    $lures = array_slice(array_reverse($lures), 0, 8);
}

/* 健康灯 */
$pipe_ok = !empty($pipe['healthy']);
$pipe_txt = $pipe_ok ? ('全部 ' . (int)($pipe['total'] ?? 0) . ' 个环节正常') : ('故障 ' . count((array)($pipe['fails'] ?? array())) . ' 项');
$integ_bad = !empty($rsw['integrity']['new_count']) || !empty($rsw['integrity']['changed_count']) || !empty($rsw['integrity']['removed_count']);

/* 深度攻击者（叙事数 + Cowrie 成功数 + 真站载荷 IP 数）*/
$deep_n = count($stories);
$ssh_succ = (int)($cw['total_success'] ?? 0);
$rs_ips = count((array)($rsw['guard'] ?? array()));
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('安全驾驶舱', adm_style_cockpit(), null, 'noindex,nofollow'); ?>
<?php $ADM_NAV_CUR = 'cockpit'; include __DIR__ . '/nav.php'; ?>
<div data-rt="ck">
<h1>🛡 安全驾驶舱 <span class="mut" style="font-size:12px;font-weight:400">sunxiaohu.top · 观察体系（不处置）</span></h1>
<div class="mut">数据更新于 <?= htmlspecialchars((string)($stats['generated'] ?? '—')) ?> · 纯只读聚合，处置动作一概没有</div>

<div class="grid">
  <div class="kpi <?= $pipe_ok ? 'good' : 'bad' ?>">
    <div class="v"><span class="dot <?= $pipe_ok ? 'g' : 'r' ?>"></span><?= $pipe_ok ? '正常' : '故障' ?></div>
    <div class="l">监控管线 · <?= htmlspecialchars($pipe_txt) ?></div>
  </div>
  <div class="kpi"><div class="v"><?= (int)($stats['last_24h'] ?? 0) ?></div><div class="l">24h 诱饵命中</div></div>
  <div class="kpi"><div class="v"><?= (int)($stats['total_ips'] ?? 0) ?></div><div class="l">累计攻击源 IP</div></div>
  <div class="kpi <?= $rs_ips ? 'warn' : '' ?>"><div class="v"><?= $rs_ips ?></div><div class="l">真实站载荷攻击者</div></div>
  <div class="kpi <?= $ssh_succ ? 'bad' : '' ?>"><div class="v"><?= $ssh_succ ?></div><div class="l">SSH 蜜罐登录成功</div></div>
  <div class="kpi"><div class="v"><?= $deep_n ?></div><div class="l">AI 叙事画像</div></div>
  <div class="kpi <?= $top_actors ? 'warn' : '' ?>">
    <div class="v" style="font-size:15px;line-height:1.5"><?= $top_actors ? htmlspecialchars((string)$top_actors[0]['ip']) : '—' ?></div>
    <div class="l">头号攻击者（<?= $top_actors ? (int)$top_actors[0]['score'] : 0 ?> 分 · <?= $top_actors ? count((array)($top_actors[0]['layers'] ?? array())) : 0 ?> 层）</div>
  </div>
</div>

<div class="sec">
  <h2>📈 24 小时攻击趋势（30 分钟粒度）<a href="honeypot.php?secret=<?= $jq ?>">诱饵战果 →</a></h2>
  <div class="chart">
    <?php foreach ($tl as $b): $h = max(2, (int)round((int)($b['c'] ?? 0) / $tlMax * 64)); ?>
    <i style="height:<?= $h ?>px" title="<?= htmlspecialchars((string)($b['t'] ?? '')) ?> · <?= (int)($b['c'] ?? 0) ?> 次"></i>
    <?php endforeach; ?>
  </div>
  <div class="mut" style="margin-top:5px">
    峰值 <?= $tlMax ?> 次/30min ·
    <?php $cs = (array)($stats['cats'] ?? array()); arsort($cs); $i = 0;
    foreach ($cs as $c => $n) { if ($i++ >= 5) break; echo htmlspecialchars($c) . '×' . (int)$n . ($i < 6 && $i < count($cs) ? ' · ' : ''); } ?>
  </div>
</div>

<div class="sec">
  <h2>⏰ 攻击时段分布（全部来源合并）<a href="honeypot.php?secret=<?= $jq ?>">攻击者档案 →</a></h2>
  <div style="display:flex;gap:2px;align-items:flex-end;height:70px">
    <?php foreach ($hour_hist as $h => $cnt): $hh = $cnt ? max(3, (int)round($cnt / $hour_max * 70)) : 2; ?>
    <i title="<?= sprintf('%02d', $h) ?>时 · <?= (int)$cnt ?> 次" style="flex:1;height:<?= $hh ?>px;border-radius:2px 2px 0 0;background:<?= $cnt ? 'linear-gradient(180deg,#f6c177,#dc2626)' : '#e5e7eb' ?>"></i>
    <?php endforeach; ?>
  </div>
  <div class="mut" style="display:flex;justify-content:space-between;font-size:10.5px;margin-top:3px">
    <span>0时</span><span>6时</span><span>12时</span><span>18时</span><span>23时</span>
  </div>
  <?php if (!empty($top_actors)): ?>
  <div style="margin-top:10px;border-top:1px solid #f3f4f6;padding-top:9px">
    <b style="font-size:12.5px">🎯 头号攻击者</b>
    <?php foreach ($top_actors as $ta): ?>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:5px;font-size:12px">
      <code><?= htmlspecialchars((string)$ta['ip']) ?></code>
      <span class="pill amber"><?= (int)$ta['score'] ?> 分</span>
      <span class="mut"><?= htmlspecialchars((string)($ta['ua_family'] ?? '')) ?></span>
      <?php foreach ((array)($ta['layers'] ?? array()) as $ln => $lc): ?>
      <span class="pill" style="font-size:10px;<?= $ln === '真实站载荷' ? 'background:#fee2e2;color:#b91c1c' : '' ?>"><?= htmlspecialchars((string)$ln) ?></span>
      <?php endforeach; ?>
      <span class="mut"><?= htmlspecialchars((string)($ta['rhythm'] ?? '')) ?></span>
    </div>
    <?php endforeach; ?>
    <?php if (!empty($scanner_clusters)): ?>
    <div style="margin-top:7px;font-size:12px;color:#92400e">
      🕸 检测到 <?= count($scanner_clusters) ?> 个扫描器集群（同一 UA + 相同路径组合的不同 IP）：
      <?php $ci = 0; foreach ($scanner_clusters as $sc): if ($ci++ >= 3) break; ?>
      <b><?= (int)$sc['n'] ?> IP</b> 共用 <code class="inl"><?= htmlspecialchars(mb_substr((string)$sc['ua'], 0, 32)) ?></code><?php if ($ci < 3) echo '、'; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<div class="grid" style="grid-template-columns:1fr 1fr;gap:14px">
<div class="sec" style="margin-top:0">
  <h2>🏯 真实站点 <a href="honeypot.php?secret=<?= $jq ?>#rs">取证详情 →</a></h2>
  <?php if ($integ_bad): ?>
  <div class="fails">⚠ 文件完整性变动：<?= htmlspecialchars(json_encode(array_merge(
      (array)($rsw['integrity']['added'] ?? array()),
      (array)($rsw['integrity']['changed'] ?? array()),
      (array)($rsw['integrity']['removed'] ?? array())), JSON_UNESCAPED_SLASHES)) ?></div>
  <?php else: ?>
  <div style="font-size:12.5px"><span class="dot g"></span>基线 <?= (int)($rsw['integrity']['files'] ?? 0) ?> 文件无变动</div>
  <?php endif; ?>
  <table>
    <tr><th>IP</th><th>载荷</th><th>类型</th></tr>
    <?php foreach (array_slice((array)($rsw['guard'] ?? array()), 0, 4) as $g): ?>
    <tr><td><code><?= htmlspecialchars($g['ip']) ?></code><?= !empty($g['owner']) ? ' <span class="pill">号主</span>' : '' ?></td>
        <td><?= (int)$g['n'] ?></td>
        <td><?php foreach (array_slice(array_keys((array)($g['sigs'] ?? array())), 0, 3) as $s): ?><span class="pill amber"><?= htmlspecialchars($s) ?></span> <?php endforeach; ?></td></tr>
    <?php endforeach; ?>
    <?php if (empty($rsw['guard'])): ?><tr><td colspan="3" class="mut">真实 API 近期未被投喂载荷 ✓</td></tr><?php endif; ?>
  </table>
</div>

<div class="sec" style="margin-top:0">
  <h2>🔑 SSH 蜜罐（2222） <a href="honeypot.php?secret=<?= $jq ?>#ssh">命令流 →</a></h2>
  <table>
    <tr><th>IP</th><th>尝试</th><th>成功</th><th>命令</th></tr>
    <?php foreach (array_slice((array)($cw['ips'] ?? array()), 0, 4) as $ci): ?>
    <tr><td><code><?= htmlspecialchars($ci['ip']) ?></code></td>
        <td><?= (int)$ci['tries'] ?></td>
        <td><?= !empty($ci['succ']) ? '<b style="color:#b91c1c">' . (int)$ci['succ'] . '</b>' : 0 ?></td>
        <td><?= (int)$ci['cmds'] ?></td></tr>
    <?php endforeach; ?>
    <?php if (empty($cw['ips'])): ?><tr><td colspan="4" class="mut">暂无外网爆破记录（刚上线，等着呢）</td></tr><?php endif; ?>
  </table>
</div>
</div>

<div class="grid" style="grid-template-columns:1fr 1fr;gap:14px">
<div class="sec" style="margin-top:0">
  <h2>🎣 最新战果 <a href="honeypot.php?secret=<?= $jq ?>">全部 →</a></h2>
  <table>
  <?php foreach ($lures as $l): ?>
    <tr><td class="mut" style="white-space:nowrap"><?= htmlspecialchars(substr((string)($l['time'] ?? ''), 11, 5)) ?></td>
        <td><span class="pill <?= in_array($l['type'] ?? '', array('ssh_cowrie_login','shell_use','eval_post'), true) ? 'red' : 'amber' ?>"><?= htmlspecialchars((string)($l['type'] ?? '?')) ?></span></td>
        <td><code><?= htmlspecialchars((string)($l['ip'] ?? '')) ?></code></td>
        <td class="mut" style="max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= htmlspecialchars(mb_substr((string)($l['path'] ?? $l['url'] ?? $l['cmd'] ?? $l['user'] ?? ''), 0, 36)) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$lures): ?><tr><td class="mut">暂无新战果</td></tr><?php endif; ?>
  </table>
</div>

<div class="sec" style="margin-top:0">
  <h2>🎭 AI 叙事 <a href="honeypot.php?secret=<?= $jq ?>#story">全部 →</a></h2>
  <?php $i = 0; foreach ($stories as $sip => $ss): if ($i++ >= 2) break; ?>
  <div class="story"><b><code><?= htmlspecialchars($sip) ?></code></b> · <?= (int)$ss['events'] ?> 事件
  <div style="margin-top:3px;color:#4b5563"><?= htmlspecialchars(mb_substr(wordwrap((string)$ss['story'], 200, "\n", true), 0, 200)) ?>…</div></div>
  <?php endforeach; ?>
  <?php if (!$stories): ?><div class="mut">暂无深度攻击者叙事</div><?php endif; ?>
</div>
</div>

<?php if (!$pipe_ok && !empty($pipe['fails'])): ?>
<div class="sec" style="border-color:#fecaca;background:var(--s)5f5">
  <h2 style="color:#b91c1c">⚠ 管线故障明细</h2>
  <?php foreach ((array)$pipe['fails'] as $f): ?><div class="fails">· <?= htmlspecialchars($f) ?></div><?php endforeach; ?>
</div>
<?php endif; ?>

</div>
<div class="nav">
  <a href="honeypot.php?secret=<?= $jq ?>">🍯 蜜罐详情</a>
  <a href="index.php?secret=<?= $jq ?>">📋 主后台</a>
  <a href="tfa_setup.php?secret=<?= $jq ?>">🔐 2FA 设置</a>
  <a href="../api/export.php?secret=<?= $jq ?>&type=ioc" download>📥 IoC 导出</a>
  <a href="system.php?secret=<?= $jq ?>">🖥️ 服务器</a>
</div>
</div></body>
</html>
