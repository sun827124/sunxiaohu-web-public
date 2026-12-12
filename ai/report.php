<?php
/**
 * report.php —— 服务器侧战绩报表（L3）。
 *
 * 只依赖 MySQL；数据由 collect.php 每分钟写入。
 * 图表用原生 canvas 手绘：站点 CSP 是 script-src 'self'，禁止外链 CDN。
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$err = '';
$db = null;
try {
    $db = hok_db();
} catch (Throwable $e) {
    $err = $e->getMessage();
}

/* ---------- AJAX：某局的采样明细 ---------- */
if (isset($_GET['ep'])) {
    $id = (int)$_GET['ep'];
    if ($db === null || $id <= 0) {
        hok_json_out(['ok' => false, 'why' => $err ?: 'bad id']);
    }
    try {
        $st = $db->prepare(
            'SELECT e.started_at, e.ended_at FROM hok_episodes e WHERE e.id = ?'
        );
        $st->bind_param('i', $id);
        $st->execute();
        $ep = $st->get_result()->fetch_assoc();
        $st->close();
        if (!$ep) {
            hok_json_out(['ok' => false, 'why' => 'not found']);
        }
        $st = $db->prepare(
            'SELECT ts,scene,action,fps,step_ms,step_no FROM hok_metrics
             WHERE ts >= ? AND ts <= ? ORDER BY ts ASC LIMIT 2000'
        );
        $st->bind_param('ss', $ep['started_at'], $ep['ended_at']);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        hok_json_out(['ok' => true, 'rows' => $rows, 'ep' => $ep]);
    } catch (Throwable $e) {
        hok_json_out(['ok' => false, 'why' => $e->getMessage()]);
    }
}

/** 跑一条查询，出错返回空数组并记下原因。 */
function q(mysqli $db, string $sql, array $args = []): array
{
    try {
        if (!$args) {
            $r = $db->query($sql);
            return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
        }
        $st = $db->prepare($sql);
        $st->bind_param(str_repeat('s', count($args)), ...$args);
        $st->execute();
        $r = $st->get_result();
        $rows = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
        $st->close();
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

$today = date('Y-m-d');
$weekAgo = date('Y-m-d', strtotime('-6 days'));

$overview = [];
$episodes = [];
$series = [];
$freshness = ['push_age' => hok_push_age(), 'last_metric' => null];

if ($db) {
    $overview = q($db,
        "SELECT
            SUM(ended_at >= CONCAT(?, ' 00:00:00')) AS today_n,
            SUM(ended_at >= CONCAT(?, ' 00:00:00')) AS week_n,
            COUNT(*) AS total_n,
            SUM(steps) AS total_steps,
            SUM(ok) AS total_ok, SUM(fail) AS total_fail,
            AVG(avg_fps) AS avg_fps, AVG(avg_step_ms) AS avg_ms
         FROM hok_episodes", [$today, $weekAgo])[0] ?? [];

    $episodes = q($db,
        "SELECT id, started_at, ended_at, mode, steps, ok, fail,
                attacks, skills, moves, kills, deaths,
                avg_fps, avg_step_ms, min_level, max_temp
         FROM hok_episodes ORDER BY ended_at DESC LIMIT 50");

    /* 曲线：最近 500 条 metrics + device 对齐 */
    $series = q($db,
        "SELECT ts, fps, step_ms, running FROM hok_metrics
         ORDER BY ts DESC LIMIT 500");
    $series = array_reverse($series);

    $freshness['last_metric'] = q($db, "SELECT MAX(ts) m FROM hok_metrics")[0]['m'] ?? null;
}

$devSeries = [];
if ($db) {
    $devSeries = q($db,
        "SELECT ts, level, temp FROM hok_device ORDER BY ts DESC LIMIT 500");
    $devSeries = array_reverse($devSeries);
}

$n  = (int)($overview['total_n'] ?? 0);
$okAll = (int)($overview['total_ok'] ?? 0);
$failAll = (int)($overview['total_fail'] ?? 0);
$rate = ($okAll + $failAll) > 0 ? round($okAll / ($okAll + $failAll) * 100, 1) : 0;

hok_html_head('HOK · 战绩报表');
hok_html_style();
?>
</head><body>
<h1>HOK 真机战绩 · 服务器侧报表</h1>
<div class="sub">
  数据来源：本机 push_agent → 服务器 cache/state.json →
  <code>collect.php</code>（cron 每分钟）→ MySQL。
  最近一条 metrics：<b><?= htmlspecialchars((string)($freshness['last_metric'] ?? '—')) ?></b> ·
  推送心跳：<?= $freshness['push_age'] < 180 ? '<span class="c-ok">正常</span>' : '<span class="c-bad">已停 ' . (int)$freshness['push_age'] . 's</span>' ?>
  · <a href="/ai/">&larr; 回看板</a>
</div>

<?php if ($err !== ''): ?>
<div class="card" style="border-color:#5a2a2a">
  <h2 class="c-bad">数据库不可用</h2>
  <div class="note"><?= htmlspecialchars($err) ?></div>
</div>
<?php endif; ?>

<div class="card">
  <h2>概览</h2>
  <div class="kpis">
    <div class="kpi"><div class="k">今日局数</div><div class="v c-acc"><?= (int)($overview['today_n'] ?? 0) ?></div></div>
    <div class="kpi"><div class="k">近 7 日</div><div class="v c-acc"><?= (int)($overview['week_n'] ?? 0) ?></div></div>
    <div class="kpi"><div class="k">累计局数</div><div class="v"><?= $n ?></div></div>
    <div class="kpi"><div class="k">总步数</div><div class="v"><?= (int)($overview['total_steps'] ?? 0) ?></div></div>
    <div class="kpi"><div class="k">成功率</div><div class="v <?= $rate >= 90 ? 'c-ok' : ($rate >= 70 ? 'c-warn' : 'c-bad') ?>"><?= $rate ?>%</div></div>
    <div class="kpi"><div class="k">平均 fps</div><div class="v"><?= round((float)($overview['avg_fps'] ?? 0), 2) ?></div></div>
    <div class="kpi"><div class="k">平均决策</div><div class="v"><?= round((float)($overview['avg_ms'] ?? 0)) ?>ms</div></div>
  </div>
</div>

<div class="card">
  <h2>曲线（最近 500 个采样点）</h2>
  <div class="note">fps</div>
  <canvas id="cFps" width="900" height="150"></canvas>
  <div class="note">决策耗时 ms</div>
  <canvas id="cMs" width="900" height="150"></canvas>
  <div class="note">电量 % / 温度 ℃</div>
  <canvas id="cBat" width="900" height="150"></canvas>
</div>

<div class="card">
  <h2>对局明细（最近 50 局，点一行看该局采样）</h2>
  <div class="tablewrap">
  <table id="epTable">
    <thead><tr>
      <th>开始</th><th>结束</th><th>模式</th><th>步数</th>
      <th>成功/失败</th><th>普攻/技能/移动</th><th>击杀/死亡</th>
      <th>fps</th><th>决策ms</th><th>最低电</th><th>最高温</th>
    </tr></thead>
    <tbody>
    <?php if (!$episodes): ?>
      <tr><td colspan="11" class="c-dim">还没有对局记录（跑一局后由 collect.php 自动写入）</td></tr>
    <?php else: foreach ($episodes as $e): ?>
      <tr class="eb" data-id="<?= (int)$e['id'] ?>">
        <td><?= htmlspecialchars((string)$e['started_at']) ?></td>
        <td><?= htmlspecialchars((string)$e['ended_at']) ?></td>
        <td><?= htmlspecialchars((string)$e['mode']) ?></td>
        <td><?= (int)$e['steps'] ?></td>
        <td><?= (int)$e['ok'] ?> / <?= (int)$e['fail'] ?></td>
        <td><?= (int)$e['attacks'] ?> / <?= (int)$e['skills'] ?> / <?= (int)$e['moves'] ?></td>
        <td><?= (int)$e['kills'] ?> / <?= (int)$e['deaths'] ?></td>
        <td><?= round((float)$e['avg_fps'], 2) ?></td>
        <td><?= round((float)$e['avg_step_ms']) ?></td>
        <td><?= (int)$e['min_level'] ?>%</td>
        <td><?= round((float)$e['max_temp'], 1) ?>℃</td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  </div>
  <div class="note" id="epDetail"></div>
</div>

<script>
// 【历史脏数据兜底】
//   2026-11 之前的 fps 有 14564 / 16312 这种值：real_stream 每次 180 秒续流时
//   把 n_last 归零，而 seq 是跨重启累计的，于是第一秒算出天文数字，被 collect.php
//   写进了 hok_metrics。源头已修（基线改用当前 seq + 夹到 0~120），但历史行还在库里。
//   这里在展示层过滤：fps 超过 120 一律视为无效（真机 screenrecord 不可能超过 60）。
const RAW_FPS = <?= json_encode(array_map(fn($r) => (float)$r['fps'], $series)) ?>;
const S_FPS = RAW_FPS.map(v => (isFinite(v) && v >= 0 && v <= 120) ? v : null);
const S_MS  = <?= json_encode(array_map(fn($r) => (float)$r['step_ms'], $series)) ?>;
const S_TS  = <?= json_encode(array_map(fn($r) => substr((string)$r['ts'], 11, 5), $series)) ?>;
const D_LV  = <?= json_encode(array_map(fn($r) => (float)$r['level'], $devSeries)) ?>;
const D_TP  = <?= json_encode(array_map(fn($r) => (float)$r['temp'], $devSeries)) ?>;

function draw(id, arrs, colors, opts){
  const cv = document.getElementById(id);
  if(!cv) return;
  const dpr = window.devicePixelRatio || 1;
  const w = cv.clientWidth || 900;
  // 【必须读实际高度，不能写死 150】
  //   CSS 里 canvas 高度是 clamp(120px,18vh,190px)，手机上只有 120px。
  //   写死 150 会让绘图区比显示区高 30px，底部轴标注被裁掉，
  //   看起来像"1.0 和 16:46 叠在一起"——其实是画在可视区外面了。
  const h = cv.clientHeight || 150;
  cv.width = w * dpr; cv.height = h * dpr;
  const g = cv.getContext('2d');
  g.scale(dpr, dpr);
  g.clearRect(0,0,w,h);
  // 【绘图区与标注区必须分开】
  //   原来网格和曲线一直画到 h-16，轴标注也画在同一行 → 曲线穿过文字，
  //   看上去像"数字和时间黏在一起"。现在留出底部 18px 专给标注。
  const PAD_T = 8, PAD_B = 18;
  const plotH = Math.max(20, h - PAD_T - PAD_B);
  // 网格
  g.strokeStyle = '#232c38'; g.lineWidth = 1;
  for(let i=0;i<=4;i++){
    const y = PAD_T + plotH * i/4;
    g.beginPath(); g.moveTo(0,y); g.lineTo(w,y); g.stroke();
  }
  // 【只统计正数】fps / 决策耗时永远 >= 0；
  //   出现过 -1747.8 这种轴下限，是因为把 0 也纳入范围后
  //   又被 pad 拉到了负数，看起来像"负数 fps"。
  //   注意：isFinite(null) 在 JS 里是 true（null 变成 0），所以必须显式判类型，
  //   否则过滤掉的脏数据会被当成 0 画出来，仍然是一根针。
  const ok = v => (typeof v === 'number' && isFinite(v) && v > 0);
  let lo = Infinity, hi = -Infinity;
  arrs.forEach(a => a.forEach(v => {
    if(ok(v)){ lo = Math.min(lo,v); hi = Math.max(hi,v); }
  }));
  if(!isFinite(lo) || lo === hi){ lo = 0; hi = 1; }
  const pad = (hi - lo) * 0.12 || 1;
  lo -= pad; hi += pad;
  if(lo < 0) lo = 0;                 // 下限永不为负
  if(hi <= lo) hi = lo + 1;
  const N = Math.max(...arrs.map(a => a.length), 1);
  const xOf = i => (N <= 1 ? 0 : (i / (N - 1)) * w);
  const yOf = v => PAD_T + plotH * (1 - (v - lo) / (hi - lo));
  arrs.forEach((arr, k) => {
    g.strokeStyle = colors[k]; g.lineWidth = 1.6; g.beginPath();
    let started = false;
    arr.forEach((v, i) => {
      // 断点：无效值不画，同时断开线段（避免把断点连成直线）
      if(!(typeof v === 'number' && isFinite(v))){ started = false; return; }
      const x = xOf(i), y = yOf(v);
      if(!started){ g.moveTo(x,y); started = true; } else { g.lineTo(x,y); }
    });
    g.stroke();
  });
  // 轴标注：数值上/下角，时间戳只在底部一行、不与数值同列
  g.fillStyle = '#8d97a6';
  g.font = '11px ui-monospace,Consolas,monospace';
  g.textBaseline = 'top';
  const hiTxt = hi.toFixed(1), loTxt = lo.toFixed(1);
  // 数值画在左上 / 左下（叠在网格上但垫了底色，避免与曲线糊在一起）
  g.fillStyle = 'rgba(11,14,19,.78)';
  const hw = g.measureText(hiTxt).width + 8;
  const lw = g.measureText(loTxt).width + 8;
  g.fillRect(0, PAD_T, hw, 14);
  g.fillRect(0, PAD_T + plotH - 14, lw, 14);
  g.fillStyle = '#8d97a6';
  g.fillText(hiTxt, 4, PAD_T);
  g.fillText(loTxt, 4, PAD_T + plotH - 13);
  if(opts && opts.label && S_TS.length){
    // 时间戳独占底部标注带（PAD_B=18），绝不与数值同 y
    const ty = h - PAD_B + 3;
    g.fillText(S_TS[0], 4, ty);
    const lastTxt = S_TS[S_TS.length-1];
    g.fillText(lastTxt, w - g.measureText(lastTxt).width - 4, ty);
  }
}
draw('cFps', [S_FPS], ['#58a6ff'], {label:1});
draw('cMs',  [S_MS ], ['#d29922'], {label:1});
draw('cBat', [D_LV, D_TP], ['#3fb950', '#f85149'], {label:1});

document.querySelectorAll('tr.eb').forEach(tr => {
  tr.onclick = async () => {
    const id = tr.dataset.id;
    const box = document.getElementById('epDetail');
    box.textContent = '读取第 ' + id + ' 局…';
    try{
      const r = await fetch('report.php?ep=' + encodeURIComponent(id));
      const d = await r.json();
      if(!d.ok){ box.textContent = '无数据'; return; }
      const rows = d.rows.map(x =>
        `<tr><td>${x.ts}</td><td>${x.scene||''}</td><td>${x.action||''}</td>`
        + `<td>${x.fps}</td><td>${x.step_ms}</td><td>${x.step_no}</td></tr>`).join('');
      box.innerHTML = `<b>第 ${id} 局</b> 共 ${d.rows.length} 条采样`
        + `<div class="tablewrap"><table><thead><tr><th>时间</th><th>界面</th><th>动作</th><th>fps</th><th>决策ms</th><th>步</th></tr></thead>`
        + `<tbody>${rows}</tbody></table></div>`;
    }catch(e){ box.textContent = '读取失败：' + e; }
  };
});
</script>
<script src="nav.js"></script>
</body></html>
