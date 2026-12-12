<?php
/**
 * replay.php —— 现场回放（L6）。
 *
 * 帧由本机 push_agent 每 30 秒存一张：cache/frames/YYYYMMDD/HHMMSS.jpg
 * 局边界来自 hok_events（collect.php 写的 start/end），按时间切片。
 *
 * 纯前端换图，不用视频；站点 CSP 禁外链，全部自己画。
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$day = isset($_GET['d']) ? preg_replace('/\D/', '', (string)$_GET['d']) : date('Ymd');
if (strlen($day) !== 8) {
    $day = date('Ymd');
}

$dayDir = HOK_CACHE . '/frames/' . $day;

/** 列某天的帧（文件名即 HHMMSS）。 */
function list_frames(string $dir, string $day): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (scandir($dir) ?: [] as $f) {
        if (preg_match('/^(\d{6})\.jpg$/', $f, $m)) {
            $out[] = ['t' => $m[1], 'n' => $f, 'sz' => (int)@filesize($dir . '/' . $f)];
        }
    }
    usort($out, fn($a, $b) => strcmp($a['t'], $b['t']));
    foreach ($out as &$r) {
        $r['url'] = '/ai/cache/frames/' . $day . '/' . $r['n'];
        $r['hhmm'] = substr($r['t'], 0, 2) . ':' . substr($r['t'], 2, 2)
            . ':' . substr($r['t'], 4, 2);
    }
    unset($r);
    return $out;
}

$frames = list_frames($dayDir, $day);

/* 有哪些天有帧 */
$days = [];
$base = HOK_CACHE . '/frames';
foreach (is_dir($base) ? (scandir($base) ?: []) : [] as $d) {
    if (preg_match('/^\d{8}$/', $d)) {
        $days[] = $d;
    }
}
rsort($days);

/* 局边界 */
$episodes = [];
try {
    $db = hok_db();
    $r = $db->query(
        "SELECT id, started_at, ended_at, steps, ok, fail
         FROM hok_episodes ORDER BY ended_at DESC LIMIT 30"
    );
    $episodes = $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
} catch (Throwable $e) {
    /* 没库就只按天回放，不影响主功能 */
}

hok_html_head('HOK · 回放');
hok_html_style();
?>
<style>
/* 【2026-11-29 全目录改版】原来这里的按钮内联 padding:6px/字号继承，
   实测点击区只有 15-23px，手机上点不准。统一用 --tap 令牌。 */
#stage{width:100%;max-height:56vh;object-fit:contain;background:#05070a;
  border-radius:8px;display:block}
#tl{width:100%;margin-top:12px;height:var(--tap)}
.frames{max-height:230px;overflow:auto;display:grid;
  grid-template-columns:repeat(auto-fill,minmax(84px,1fr));gap:8px;
  padding:2px}
.frames img{width:100%;border-radius:6px;border:1px solid #28313d;
  cursor:pointer;display:block}
.frames img:hover{border-color:#58a6ff}
.daychip{display:inline-flex;align-items:center;justify-content:center;
  min-height:var(--tap);padding:0 16px;border:1px solid #28313d;
  border-radius:20px;margin:0 8px 8px 0;font-size:var(--fs-sm);
  color:var(--txt)}
.daychip.on{border-color:#58a6ff;color:#58a6ff;background:#16283d}
.btnrow{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.btnrow button{min-height:var(--tap);min-width:var(--tap);
  padding:0 18px;background:#1b2330;color:var(--txt);
  border:1px solid #28313d;border-radius:9px;cursor:pointer;
  font-family:inherit;font-size:var(--fs-sm);font-weight:500}
.btnrow button:hover{border-color:#58a6ff}
.btnrow button:active{transform:scale(.97)}
</style>
</head><body>
<h1>HOK 现场回放</h1>
<div class="sub">
  每 30 秒存一帧，按天归档，保留 60 天。
  <a href="/ai/">&larr; 回看板</a> · <a href="/ai/report.php">报表</a>
</div>

<div class="card">
  <h2>选择日期</h2>
  <?php if (!$days): ?>
    <div class="note c-dim">还没有任何帧。等本机 push_agent 跑起来、累计到第一张（最多 30 秒）后刷新。</div>
  <?php else: ?>
    <?php foreach ($days as $d): ?>
      <a class="daychip <?= $d === $day ? 'on' : '' ?>" href="replay.php?d=<?= $d ?>"><?= $d ?></a>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php if ($frames): ?>
<div class="card">
  <h2><?= $day ?> · 共 <?= count($frames) ?> 帧</h2>
  <img id="stage" src="<?= htmlspecialchars($frames[0]['url']) ?>" alt="frame">
  <input id="tl" type="range" min="0" max="<?= count($frames) - 1 ?>" value="0">
  <div class="note">
    第 <b id="idx">1</b> / <?= count($frames) ?> 帧 ·
    时刻 <b id="clock"><?= htmlspecialchars($frames[0]['hhmm']) ?></b> ·
    尺寸 <b id="fsize"><?= round($frames[0]['sz'] / 1024, 1) ?></b> KB
    <div class="btnrow">
      <button id="play">▶ 播放</button>
      <button id="prev">⏮ 上一帧</button>
      <button id="next">⏭ 下一帧</button>
    </div>
  </div>
  <div class="frames" id="strip"></div>
</div>
<?php endif; ?>

<div class="card">
  <h2>对局记录（来自 MySQL）</h2>
  <?php if (!$episodes): ?>
    <div class="note c-dim">暂无对局记录。</div>
  <?php else: ?>
  <div class="tablewrap">
  <table>
    <thead><tr><th>开始</th><th>结束</th><th>步数</th><th>成功/失败</th></tr></thead>
    <tbody>
      <?php foreach ($episodes as $e): ?>
      <tr><td><?= htmlspecialchars((string)$e['started_at']) ?></td>
          <td><?= htmlspecialchars((string)$e['ended_at']) ?></td>
          <td><?= (int)$e['steps'] ?></td>
          <td><?= (int)$e['ok'] ?> / <?= (int)$e['fail'] ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<?php if ($frames): ?>
<script>
const F = <?= json_encode($frames, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const stage = document.getElementById('stage');
const tl = document.getElementById('tl');
const idxEl = document.getElementById('idx');
const clockEl = document.getElementById('clock');
const sizeEl = document.getElementById('fsize');
const strip = document.getElementById('strip');

F.forEach((f, i) => {
  const im = document.createElement('img');
  im.src = f.url; im.title = f.hhmm; im.loading = 'lazy';
  im.onclick = () => show(i);
  strip.appendChild(im);
});

function show(i){
  i = Math.max(0, Math.min(F.length - 1, i|0));
  const f = F[i];
  stage.src = f.url;
  tl.value = i;
  idxEl.textContent = i + 1;
  clockEl.textContent = f.hhmm;
  sizeEl.textContent = (f.sz / 1024).toFixed(1);
  document.querySelectorAll('#strip img').forEach((im, k) => {
    im.style.borderColor = (k === i) ? '#58a6ff' : '#28313d';
  });
}
tl.oninput = () => show(+tl.value);
document.getElementById('prev').onclick = () => show(+tl.value - 1);
document.getElementById('next').onclick = () => show(+tl.value + 1);

let timer = null;
document.getElementById('play').onclick = (e) => {
  if(timer){ clearInterval(timer); timer = null; e.target.textContent = '▶ 播放'; return; }
  e.target.textContent = '⏸ 暂停';
  timer = setInterval(() => {
    let i = +tl.value + 1;
    if(i >= F.length){ i = 0; }
    show(i);
  }, 600);
};
show(0);
</script>
<?php endif; ?>
<script src="/ai/nav.js"></script>
</body></html>
