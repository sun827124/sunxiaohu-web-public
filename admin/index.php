<?php
/* 入口：加载动作与数据层，然后渲染模板（模板与拆分前完全一致） */
require __DIR__ . '/_adm_data.php';
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>数字名片 · 管理后台</title>
<!-- 设计系统：Tailwind CSS v4（MIT）本地构建产物，无外部 CDN 依赖 -->
<!-- 样式分流：认 @layer 的浏览器用新版；不认的（Chrome<99 / Safari<15.4）必须用降级版
     —— 它们会把 @layer 整块丢弃，新版等于零样式。document.write 在解析期同步注入，
     老到 IE 都认，且不会出现「先裸奔再上色」的闪烁。 -->
<script>
(function(){
  var ok = false;
  try {
    ok = (typeof CSSLayerBlockRule === 'function') ||
         (!!(window.CSS && CSS.supports) && CSS.supports('@layer a;'));
  } catch (e) { ok = false; }
  document.write('<link rel="stylesheet" href="' +
                 (ok ? '../css/app.css?v=61' : '../css/app.legacy.css?v=40') + '">');
})();
</script>
<noscript><link rel="stylesheet" href="../css/app.legacy.css?v=61"></noscript>
<script>
/* 主题预置，避免闪白 */
(function(){
  try {
    var t = localStorage.getItem('mn_admin_theme');
    if (t === 'dark' || t === 'light') document.documentElement.setAttribute('data-theme', t);
  } catch (e) {}
})();
</script>
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="theme2.css">
</head>
<body class="bg-canvas bg-aura text-ink font-sans p-5 tall:p-7 leading-relaxed">
<div class="adm-shell">

  <div class="adm-top">
    <div>
      <h1 class="adm-title">📋 数字名片 · 管理后台</h1>
      <div class="adm-sub">
        数据库 <code><?php echo htmlspecialchars($cfg['name']); ?></code> · PHP <?php echo PHP_VERSION; ?> · <?php echo date('Y-m-d H:i:s'); ?>
        · <a href="#export">📤 导出数据</a>
        · <a class="adm-danger" href="<?php echo adm_url(array('clear' => 'visits')); ?>" onclick="return confirm('确认清空全部访客记录？此操作不可恢复。')">清空访客记录</a>
        · <a class="adm-danger" href="<?php echo adm_url(array('owner' => 'clean')); ?>" onclick="return confirm('只清除站主自己 IP 的历史访问记录，先把统计里属于你自己的那部分擦掉。继续？')">清掉我自己的记录</a>
        · <a href="../" target="_blank" rel="noopener" style="color:#06AD56;">查看前台 ↗</a>
        · <a class="adm-danger" href="index.php?logout=1">退出登录</a>
      </div>
      <?php /* ADM-NAV */ $ADM_NAV_CUR = 'index'; include __DIR__ . '/nav.php'; ?>

    </div>
    <div class="flex items-center gap-2">
      <button type="button" id="themeBtn" class="adm-theme" title="切换深浅色" onclick="toggleTheme()">🌙</button>
      <a class="adm-btn ghost" href="<?php echo adm_url(); ?>">刷新</a>
    </div>
  </div>

  <?php if ($msg): ?><div class="adm-notice"><?php echo $msg; ?></div><?php endif; ?>

  <div class="adm-cards">
    <div class="adm-card hero"><div class="adm-card-n"><?php echo $total_visits; ?></div><div class="adm-card-l">总访问次数</div></div>
    <div class="adm-card"><div class="adm-card-n"><?php echo $total_uv; ?></div><div class="adm-card-l">独立访客（UV）</div>
      <div class="adm-card-d">共 <?php echo $ip_total; ?> 个 IP</div>
    </div>
    <div class="adm-card"><div class="adm-card-n blue"><?php echo $today_visits; ?></div><div class="adm-card-l">今日访问</div>
      <div class="adm-card-d">今日 <?php echo $today_uv; ?> 个 IP · 昨日 <?php echo $yesterday_uv; ?> 个</div>
    </div>
    <div class="adm-card"><div class="adm-card-n gray"><?php echo $total_cmts; ?></div><div class="adm-card-l">留言总数</div>
      <div class="adm-card-d">
        <?php if ($cmt_pending > 0): ?><a href="<?php echo adm_url(array('cf' => 'pending', 'cpage' => 1)); ?>#comments" style="color:#E5484D;font-weight:700;"><?php echo $cmt_pending; ?> 条待回复</a><?php else: ?>全部已回复 ✅<?php endif; ?>
        <?php if ($cmt_hidden > 0): ?> · <a href="<?php echo adm_url(array('cf' => 'hidden', 'cpage' => 1)); ?>#comments"><?php echo $cmt_hidden; ?> 条已隐藏</a><?php endif; ?>
      </div>
    </div>
  </div>

<div class="adm-sec" data-rt="games">
  <h2>🎮 游戏好友管理</h2>
  <div class="adm-bar">
    <input class="adm-input" type="text" id="gName" placeholder="游戏名称（光遇/王者…）">
    <div class="adm-icon-input">
      <input class="adm-input" type="text" id="gIcon" placeholder="图标 emoji / 图片URL">
      <button type="button" class="adm-btn ghost mini" id="gIconUploadBtn" onclick="document.getElementById('gIconFile').click()">上传图标</button>
      <input type="file" id="gIconFile" accept="image/png,image/jpeg,image/gif,image/webp" class="hidden" onchange="uploadIcon(this)">
      <span id="gIconPreview" class="adm-icon-preview"></span>
    </div>
    <select class="adm-select" id="gType">
      <option value="link">链接型</option>
      <option value="id">ID 型</option>
    </select>
    <input class="adm-input" type="text" id="gValue" placeholder="链接(http开头) 或 游戏ID/昵称">
    <input class="adm-input" type="text" id="gNote" placeholder="说明（选填）">
    <button class="adm-btn" id="gSubmitBtn" onclick="saveGame()">添加</button>
    <button class="adm-btn ghost hidden" id="gCancelBtn" onclick="cancelEdit()">取消</button>
  </div>
  <div class="adm-scroll">
  <table class="adm-table">
    <thead><tr><th style="width:76px;">顺序</th><th>常玩</th><th>图标</th><th>名称</th><th>类型</th><th>链接 / ID</th><th>说明</th><th>操作</th></tr></thead>
    <tbody>
    <?php
      $gcount = count($games);
      foreach ($games as $gi => $g):
        $isImg = preg_match('#^(https?://|/uploads/|uploads/)#i', (string)$g['icon']);
        $gfav  = !empty($g['featured']);
    ?>
    <tr<?php echo $gfav ? ' class="adm-row-featured"' : ''; ?>>
      <td>
        <span class="adm-move">
          <button type="button" class="adm-mv" title="与上一条互换位置" onclick="moveGame(<?php echo (int)$g['id']; ?>,'up')"<?php echo $gi === 0 ? ' disabled' : ''; ?>>↑</button>
          <button type="button" class="adm-mv" title="与下一条互换位置" onclick="moveGame(<?php echo (int)$g['id']; ?>,'down')"<?php echo $gi === $gcount - 1 ? ' disabled' : ''; ?>>↓</button>
        </span>
      </td>
      <td>
        <button type="button" class="adm-star<?php echo $gfav ? ' on' : ''; ?>"
                title="<?php echo $gfav ? '取消常玩' : '标记为常玩（前台排在最前）'; ?>"
                onclick="featureGame(<?php echo (int)$g['id']; ?>, <?php echo $gfav ? 0 : 1; ?>)">★</button>
      </td>
      <td style="font-size:18px;"><?php if ($isImg): ?><img class="adm-icon-thumb" src="<?php echo htmlspecialchars($g['icon']); ?>" alt=""><?php else: echo htmlspecialchars($g['icon'] ?: '🎮'); endif; ?></td>
      <td class="font-semibold" style="white-space:nowrap;"><?php echo htmlspecialchars($g['name']); ?></td>
      <td><span class="adm-pill"><?php echo $g['type'] === 'link' ? '链接' : 'ID'; ?></span></td>
      <td><code class="adm-code" style="word-break:break-all;"><?php echo htmlspecialchars($g['value']); ?></code></td>
      <td class="text-muted"><?php echo htmlspecialchars($g['note']); ?></td>
      <td style="white-space:nowrap;">
        <a class="adm-btn blue mini" href="javascript:;" onclick="editGame(<?php echo (int)$g['id']; ?>, this)">编辑</a>
        <a class="adm-btn red mini" href="javascript:;" onclick="delGame(<?php echo (int)$g['id']; ?>)">删除</a>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (empty($games)): ?><tr><td colspan="8" class="adm-empty">暂无游戏，添加一个吧</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
  <div class="adm-hint">
    「链接型」点击跳转邀请链接；「ID 型」显示游戏 ID 供访客复制后到游戏内搜索。访客在主页「游戏」入口看到此列表。
    <b>一次性链接失效后点「编辑」直接替换新链接即可。</b>图标支持 emoji、图片 URL，或「上传图标」本地图片。
    <br>★「常玩」的游戏会固定排在最前（前台在游戏页顶部单独一组），组内顺序由 ↑↓ 决定；
    <b>本列表的上下顺序就是你/访客看到的顺序。</b>
  </div>
</div>

<div class="adm-sec">
  <h2>📈 访客趋势（独立 IP）</h2>
  <div class="adm-seg">
    <?php foreach (array(7 => '近 7 天', 30 => '近 30 天', 90 => '近 90 天') as $rk => $rl): ?>
      <a class="<?php echo $range === $rk ? 'on' : ''; ?>" href="<?php echo adm_url(array('range' => $rk)); ?>#trend"><?php echo $rl; ?></a>
    <?php endforeach; ?>
    <span class="n" style="padding:5px 10px;">区间内共 <?php echo $trend_sum; ?> 个独立 IP 日</span>
  </div>
  <div id="trend" class="adm-chart-wrap" style="height:230px;"><canvas id="trendChart"></canvas></div>
</div>

<div class="adm-sec">
  <h2>🧩 访客分布（近 <?php echo $range; ?> 天）</h2>
  <div class="adm-chart-grid">
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">设备类型</h3>
      <div class="adm-chart-wrap" style="height:190px;"><canvas id="deviceChart"></canvas></div>
    </div>
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">浏览器</h3>
      <div class="adm-chart-wrap" style="height:190px;"><canvas id="browserChart"></canvas></div>
    </div>
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">操作系统</h3>
      <div class="adm-chart-wrap" style="height:190px;"><canvas id="osChart"></canvas></div>
    </div>
  </div>
  <div class="adm-chart-grid2">
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">地区 TOP</h3>
      <div class="adm-chart-wrap" style="height:210px;"><canvas id="regionChart"></canvas></div>
    </div>
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">运营商 TOP</h3>
      <div class="adm-chart-wrap" style="height:210px;"><canvas id="ispChart"></canvas></div>
    </div>
  </div>
</div>

<div class="adm-sec">
  <h2>🕒 时段与来源（近 <?php echo $range; ?> 天）</h2>
  <div class="adm-chart-grid2">
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">时段分布（0–23 点 · 峰值高亮）</h3>
      <div class="adm-chart-wrap" style="height:210px;"><canvas id="hourChart"></canvas></div>
    </div>
    <div class="adm-chart-cell">
      <h3 class="adm-chart-title">来源页面 TOP</h3>
      <div class="adm-chart-wrap" style="height:210px;"><canvas id="refChart"></canvas></div>
    </div>
  </div>
  <div class="adm-hint" style="margin-top:2px;">
    区间内<b>直接打开</b>（收藏夹 / 地址栏 / 桌面图标，没带来源页）共
    <b><?php echo $ref_direct; ?></b> 次 —— 这部分不出现在右图里，它本来就没有来源。
  </div>
</div>

<div class="adm-sec">
  <h2>🙈 统计排除 · 站主自己的 IP</h2>
  <div class="adm-hint" style="margin-top:0;">
    命中名单的 IP 访问本站时 <b>不计入访客统计</b>——访问量、UV、7 天趋势、设备/地区分布都不会被自己的刷新刷高。
    你每次登录后台，服务端会自动把当前 IP 记进名单，所以通常无需手动添加。
    家用宽带 IP 会变，支持 <code>114.96.*</code> 这类前缀写法，一次排除一整个网段。
  </div>
  <div class="adm-hint" style="margin-top:8px;">
    当前访问 IP：<code><?php echo htmlspecialchars($my_ip_now); ?></code>
    <?php if ($owner_is_hit): ?>
      <span class="adm-tag" style="background:#8b5cf6;margin-left:6px;">已在名单内 · 不计入统计</span>
    <?php else: ?>
      <span class="adm-tag" style="background:#ff9f0a;margin-left:6px;">未排除 · 会计入统计</span>
    <?php endif; ?>
  </div>

  <div class="adm-bar" style="margin-top:14px;">
    <input class="adm-input" id="ownerIpInput" type="text" spellcheck="false"
           placeholder="IP 或前缀，例：114.96.29.96 ／ 114.96.*" style="flex:1;min-width:200px;"
           onkeydown="if(event.key==='Enter'){event.preventDefault();addOwnerIp();}">
    <button class="adm-btn" onclick="addOwnerIp()">加入名单</button>
    <button class="adm-btn ghost" onclick="location.href='<?php echo adm_url(array('owner' => 'addcur')); ?>'">加入当前 IP（<?php echo htmlspecialchars($my_ip_now); ?>）</button>
    <?php if ($owner_left > 0): ?>
      <button class="adm-btn red" onclick="if(confirm('将删除名单内 IP 的全部历史访问记录，不可恢复。继续？'))location.href='<?php echo adm_url(array('owner' => 'clean')); ?>'">清除自己的历史记录（<?php echo $owner_left; ?> 个 IP）</button>
    <?php endif; ?>
  </div>

  <?php if (empty($owner_list)): ?>
  <div class="adm-hint">名单为空：目前没有任何 IP 被排除在统计之外。可在上方输入框添加。</div>
<?php else: ?>
  <table style="width:100%;border-collapse:collapse;font-size:12.5px;margin-top:10px">
    <tr style="color:var(--m);text-align:left">
      <th style="padding:5px 6px;width:34px"><input type="checkbox" id="wlAll" title="全选" onclick="wlToggleAll(this)"></th>
      <th style="padding:5px 6px">IP / 前缀</th>
      <th style="padding:5px 6px;width:78px">类型</th>
      <th style="padding:5px 6px;width:200px">操作</th>
    </tr>
    <?php foreach ($owner_list as $o): $isWild = strpos($o, '*') !== false; ?>
    <tr style="border-top:1px solid #e5e3da">
      <td style="padding:5px 6px"><input type="checkbox" class="wlPick" value="<?php echo htmlspecialchars($o); ?>"></td>
      <td style="padding:5px 6px"><code><?php echo htmlspecialchars($o); ?></code></td>
      <td style="padding:5px 6px">
        <?php if ($isWild): ?>
          <span class="adm-tag" style="background:#eef2ff;color:#3730a3">通配符</span>
        <?php else: ?>
          <span class="adm-tag" style="background:#f3f4f6;color:var(--m)">精确</span>
        <?php endif; ?>
      </td>
      <td style="padding:5px 6px">
        <a class="adm-btn ghost" style="padding:2px 8px;font-size:11.5px"
           href="index.php?secret=<?php echo $q($secret); ?>&owner=del&ip=<?php echo $q($o); ?>"
           onclick="return confirm('把 <?php echo htmlspecialchars($o); ?> 移出排除名单？\n（只移出名单，不会删除它的历史访问记录）')">移出</a>
        <a class="adm-btn ghost" style="padding:2px 8px;font-size:11.5px"
           href="#" onclick="wlEdit('<?php echo $q($o); ?>');return false;">编辑</a>
        <?php if ($isWild): ?>
          <a class="adm-btn ghost" style="padding:2px 8px;font-size:11.5px"
             href="index.php?secret=<?php echo $q($secret); ?>&owner=del&ip=<?php echo $q($o); ?>&vq="
             onclick="return confirm('改为精确匹配？这会先移出通配符 <?php echo htmlspecialchars($o); ?>')">改精确</a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  <div style="display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap">
    <button class="adm-btn red" style="padding:4px 12px;font-size:12px" onclick="wlDelBatch()">删除选中</button>
    <span class="mut" style="font-size:11.5px" id="wlCount">共 <?php echo count($owner_list); ?> 条</span>
  </div>
<?php endif; ?>

<script>
function wlToggleAll(cb){
  var list = document.querySelectorAll('.wlPick');
  for (var i=0;i<list.length;i++) list[i].checked = cb.checked;
}
function wlDelBatch(){
  var picks = [];
  var list = document.querySelectorAll('.wlPick');
  for (var i=0;i<list.length;i++) if (list[i].checked) picks.push(list[i].value);
  if (!picks.length){ alert('先勾选要删除的条目'); return; }
  if (!confirm('把选中的 ' + picks.length + ' 个条目移出排除名单？\n（只移出名单，不会删除历史访问记录）')) return;
  var qs = 'index.php?secret=<?php echo $q($secret); ?>&owner=delbatch';
  for (var j=0;j<picks.length;j++) qs += '&ips[]=' + encodeURIComponent(picks[j]);
  location.href = qs;
}
function wlEdit(ip){
  var v = prompt('编辑条目：' + ip + '\n\n可以改成精确 IP 或通配符前缀（例 114.96.*）', ip);
  if (v === null) return;
  v = (v||'').trim();
  if (!v || v === ip) return;
  location.href = 'index.php?secret=<?php echo $q($secret); ?>&owner=edit&oldip='
                + encodeURIComponent(ip) + '&newip=' + encodeURIComponent(v);
}
</script>
</div>

<div class="adm-sec">
  <h2>👀 访客记录</h2>

  <?php
    /* 筛选按钮：全部 / 今天 / 手机端 / 微信内 / 有来源 / 本人
       计数用「当前筛选条件下还能选到的数量」意义不大，这里只标「本人」有几条。 */
    $vf_tabs = array(
        'all'    => '全部',
        'today'  => '今天',
        'mobile' => '手机端',
        'wechat' => '微信内',
        'ref'    => '有来源',
        'owner'  => '👤 本人',
        'scanner'  => '🚨 扫描器',
        'noscan'   => '🧹 排除蜜罐',
    );
  ?>
  <form class="adm-bar" method="get" action="index.php">
    <input type="hidden" name="secret" value="<?php echo htmlspecialchars($secret); ?>">
    <input type="hidden" name="range" value="<?php echo $range; ?>">
    <input type="hidden" name="vf" value="<?php echo htmlspecialchars($vf); ?>">
    <input type="hidden" name="cq" value="<?php echo htmlspecialchars($cq); ?>">
    <input type="hidden" name="cf" value="<?php echo htmlspecialchars($cf); ?>">
    <input class="adm-input" type="search" name="vq" value="<?php echo htmlspecialchars($vq); ?>"
           placeholder="按 IP 搜索，如 114.96 或 114.96.29.96" style="flex:1;min-width:190px;">
    <button class="adm-btn" type="submit">搜索</button>
    <?php if ($vq !== '' || $vf !== 'all'): ?>
      <a class="adm-btn ghost" href="<?php echo adm_url(array('vq' => null, 'vf' => null)); ?>#visitors">清除筛选</a>
    <?php endif; ?>
  </form>

  <div class="adm-seg">
    <?php foreach ($vf_tabs as $vk => $vl): ?>
      <a class="<?php echo $vf === $vk ? 'on' : ''; ?>" href="<?php echo adm_url(array('vf' => $vk)); ?>#visitors"><?php echo $vl; ?></a>
    <?php endforeach; ?>
  </div>

  <div id="visitors" class="adm-hint" style="margin:0 0 12px;">
    <?php /* HP-HINT */ if ($scanner_count > 0): ?>
    <span style="display:inline-block;padding:2px 10px;border-radius:999px;background:#fef3c7;color:#92400e;font-weight:600;">🚨 蜜罐捕获 <?php echo $scanner_count; ?> 个扫描源<?php echo count($hp_banned) ? '，其中 ' . count($hp_banned) . ' 个已封禁' : ''; ?></span>
    <a href="honeypot.php<?php echo isset($_GET['secret']) ? '?secret=' . htmlspecialchars((string)$_GET['secret']) : ''; ?>" style="color:#92400e;">查看它们探了什么 →</a><br>
    <?php endif; ?>
    命中 <b><?php echo $total_visits_all; ?></b> 个 IP<?php if ($vq !== ''): ?>（IP 含「<?php echo htmlspecialchars($vq); ?>」）<?php endif; ?>
    <?php if ($v_more > 0): ?>· 明细最多展开前 <b><?php echo $vcap; ?></b> 个，还有 <?php echo $v_more; ?> 个未展示（用搜索缩小范围）<?php endif; ?>
    · <a href="#export" style="color:#06AD56;">导出当前筛选结果 ↓</a>
  </div>

  <?php if (empty($groups)): ?>
    <div class="adm-empty"><?php echo ($vq !== '' || $vf !== 'all') ? '这个筛选条件下没有访客记录' : '暂无访客记录'; ?></div>
  <?php else: ?>
  <div class="adm-scroll">
  <table class="adm-table">
    <thead>
    <tr>
      <th style="width:24px;"></th><th>IP</th><th>访问次数</th><th>最近时间</th><th>地区</th><th>运营商</th><th>设备</th><th>浏览器</th><th>系统</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($groups as $ip => $g): $tg = tag(isset($g['kind']) ? $g['kind'] : ''); $g_owner = owner_ip_is($owner_set_all, $ip); ?>
    <tr class="adm-ip-row" onclick="toggleGroup(this)">
      <td><span class="adm-arrow">▸</span></td>
      <td><code class="adm-code"><?php echo htmlspecialchars($ip); ?></code><?php /* HP-BADGE */ $sc = isset($g['scanner']) ? $g['scanner'] : null; $bn = isset($hp_banned[$ip]) ? $hp_banned[$ip] : null;
          if ($bn): ?> <span class="adm-tag" style="background:#b91c1c;">⛔ 已封禁</span><?php endif;
          if ($sc): ?> <span class="adm-tag" style="background:#f59e0b;color:#3b2600" title="探测过 <?php echo (int)(isset($sc['path_kinds'])?$sc['path_kinds']:count((array) (isset($sc['paths'])?$sc['paths']:array()))); ?> 种假路径 / 共 <?php echo (int)(isset($sc['hits'])?$sc['hits']:0); ?> 次">🚨 扫描器<?php echo $sc['hits'] ? '×' . (int)$sc['hits'] : ''; ?></span><?php endif;
          if ($g_owner): ?> <span class="adm-tag" style="background:#8b5cf6;">本人</span><?php elseif (!$sc): ?> <a class="adm-owner-link" href="<?php echo adm_url(array('owner' => 'add', 'ip' => $ip)); ?>" title="把自己的这个 IP 排除出统计" onclick="event.stopPropagation();return confirm('把 <?php echo htmlspecialchars($ip); ?> 加入排除名单？')">排除</a><?php endif; ?></td>
      <?php /* HP-COL */ if (!empty($g['scanner']) && (int)$g['cnt'] === 0): ?>
      <td><b style="color:#b45309;" title="没有访问过任何真实页面，只碰假路径">0 次真实访问</b></td>
      <?php else: ?>
      <td><b style="color:#06AD56;"><?php echo (int)$g['cnt']; ?></b></td>
      <?php endif; ?>
      <td style="white-space:nowrap;"><?php echo htmlspecialchars($g['last_at']); ?></td>
      <?php /* HP-GEO */ if (!empty($g['scanner']) && empty($g['country'])): ?>
      <td style="color:#b45309;">— 未访问真实页面</td>
      <?php else: ?>
      <td><?php echo htmlspecialchars((!empty($g['country']) ? $g['country'].' ' : '') . (!empty($g['region']) ? $g['region'].' ' : '') . (!empty($g['city']) ? $g['city'] : '')) ?: '未知'; ?></td>
      <?php endif; ?>
      <td><?php echo htmlspecialchars(!empty($g['isp']) ? $g['isp'] : '—'); ?></td>
      <td><?php echo htmlspecialchars(!empty($g['device']) ? $g['device'] : '—'); ?></td>
      <td><?php echo htmlspecialchars(!empty($g['browser']) ? $g['browser'] : '—'); ?></td>
      <td><?php echo htmlspecialchars(!empty($g['os']) ? $g['os'] : '—'); ?></td>
    </tr>
    <tr class="adm-ip-detail">
      <td colspan="9">
        <div class="adm-detail-wrap">
          <?php /* HP-DETAIL */ if (!empty($g['scanner']) && empty($g['details'])): $scd = $g['scanner']; ?>
          <div class="adm-detail-meta" style="color:#92400e">🚨 纯扫描器 · 未访问任何真实页面 · 探测 <b><?php echo (int)(isset($scd['hits'])?$scd['hits']:0); ?></b> 次<?php if (!empty($scd['last'])): ?> · 最近 <?php echo htmlspecialchars($scd['last']); ?><?php endif; ?> · <a href="honeypot.php" style="color:#92400e">蜜罐详情 →</a></div>
          <?php if (!empty($scd['ua'])): ?><div style="margin:4px 0 6px;font-size:11.5px;color:var(--m)">身份：<code class="adm-code"><?php echo htmlspecialchars($scd['ua']); ?></code></div><?php endif; ?>
          <?php if (!empty($scd['paths'])): $hp_cats = array(); ?>
          <div class="adm-scroll"><table class="adm-sub-table">
            <thead><tr><th>探测的假路径</th><th>次数</th><th>类型</th></tr></thead><tbody>
            <?php foreach ($scd['paths'] as $pp):
                $l = strtolower((string) $pp[0]);
                if (strpos($l, 'wp-') !== false || strpos($l, 'xmlrpc') !== false) $c = 'WordPress';
                elseif (strpos($l, 'phpmyadmin') !== false || strpos($l, 'admin') !== false) $c = '后台面板';
                elseif (strpos($l, '.env') !== false || strpos($l, 'id_rsa') !== false || strpos($l, '.aws') !== false) $c = '密钥泄露';
                elseif (strpos($l, '.git') !== false || strpos($l, '.svn') !== false) $c = '代码仓库';
                elseif (substr($l, -4) === '.sql' || strpos($l, 'backup') !== false || substr($l, -4) === '.zip') $c = '备份文件';
                elseif (strpos($l, 'shell') !== false || strpos($l, 'eval') !== false || strpos($l, 'phpunit') !== false) $c = 'Webshell';
                elseif (strpos($l, 'actuator') !== false || strpos($l, 'vendor') !== false || strpos($l, 'druid') !== false) $c = '应用漏洞';
                else $c = '其它探测';
                $hp_cats[$c] = isset($hp_cats[$c]) ? $hp_cats[$c] + 1 : 1; ?>
            <tr><td><code class="adm-code"><?php echo htmlspecialchars($pp[0]); ?></code></td><td><?php echo (int) $pp[1]; ?></td><td><?php echo $c; ?></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <?php if ($hp_cats): ?><div style="margin-top:6px;font-size:11.5px;color:var(--m)">分类：<?php foreach ($hp_cats as $hp_ck => $hp_cv) echo '<span class="adm-tag" style="background:#fef3c7;color:#92400e;margin-right:4px">' . $hp_ck . ' ×' . $hp_cv . '</span>'; ?></div><?php endif; ?>
          <?php endif; ?>
          <?php else: ?>
          <div class="adm-detail-meta">首次访问：<?php echo htmlspecialchars($g['first_at']); ?> · 最近访问：<?php echo htmlspecialchars($g['last_at']); ?> · <span class="adm-tag <?php echo htmlspecialchars(isset($g['kind'])?$g['kind']:''); ?>"><?php echo $tg[0]; ?></span><?php if (!empty($g['scanner'])): ?> · <span class="adm-tag" style="background:#f59e0b;color:#3b2600">⚠ 该 IP 同时被蜜罐捕获</span><?php endif; ?></div>
          <?php endif; ?>
          <div class="adm-scroll">
          <table class="adm-sub-table">
            <thead><tr><th>时间</th><th>页面</th><th>停留</th><th>设备</th><th>浏览器</th><th>系统</th><th>屏幕</th><th>新访客</th><th>UA / 来源</th></tr></thead>
            <tbody>
            <?php foreach ($g['details'] as $d): $dur = (int)$d['duration']; ?>
            <tr>
              <td style="white-space:nowrap;"><?php echo htmlspecialchars($d['created_at']); ?></td>
              <td><code class="adm-code"><?php echo htmlspecialchars($d['path'] ?: '/'); ?></code></td>
              <td style="white-space:nowrap;"><?php if ($dur >= 60){ echo floor($dur/60).'分'.($dur%60).'秒'; } elseif ($dur > 0){ echo $dur.'秒'; } else { echo '—'; } ?></td>
              <td><?php echo htmlspecialchars($d['device'] ?: '—'); ?></td>
              <td><?php echo htmlspecialchars($d['browser'] ?: '—'); ?></td>
              <td><?php echo htmlspecialchars($d['os'] ?: '—'); ?></td>
              <td><?php echo htmlspecialchars($d['screen'] ?: '—'); ?><?php if (!empty($d['tz'])) echo '<br><span class="text-muted" style="font-size:11px;">' . htmlspecialchars($d['tz']) . '</span>'; ?></td>
              <td><?php echo !empty($d['is_new']) ? '<span class="adm-tag" style="background:#ff9f0a;">🆕 首次</span>' : '—'; ?></td>
              <td><code class="adm-code" style="font-size:11px;"><?php echo htmlspecialchars($d['ua'] ?: '(无 UA)'); ?><?php if ($d['ref']) echo '<br>来源：' . htmlspecialchars($d['ref']); ?><?php if (!empty($d['lang'])) echo '<br>语言：' . htmlspecialchars($d['lang']); ?></code></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<div class="adm-sec" id="comments" data-rt="comments">
  <h2>💬 留言管理</h2>

  <?php
    $cf_tabs = array(
        'all'     => '全部',
        'pending' => '待回复',
        'replied' => '已回复',
        'pinned'  => '⭐ 置顶',
        'hidden'  => '已隐藏',
    );
  ?>
  <form class="adm-bar" method="get" action="index.php">
    <input type="hidden" name="secret" value="<?php echo htmlspecialchars($secret); ?>">
    <input type="hidden" name="range" value="<?php echo $range; ?>">
    <input type="hidden" name="cf" value="<?php echo htmlspecialchars($cf); ?>">
    <input type="hidden" name="vq" value="<?php echo htmlspecialchars($vq); ?>">
    <input type="hidden" name="vf" value="<?php echo htmlspecialchars($vf); ?>">
    <input class="adm-input" type="search" name="cq" value="<?php echo htmlspecialchars($cq); ?>"
           placeholder="搜索留言内容 / 昵称 / IP" style="flex:1;min-width:200px;">
    <button class="adm-btn" type="submit">搜索</button>
    <?php if ($cq !== ''): ?>
      <a class="adm-btn ghost" href="<?php echo adm_url(array('cq' => null, 'cpage' => 1)); ?>#comments">清除关键词</a>
    <?php endif; ?>
  </form>

  <div class="adm-seg">
    <?php foreach ($cf_tabs as $ck => $cl): ?>
      <a class="<?php echo $cf === $ck ? 'on' : ''; ?>" href="<?php echo adm_url(array('cf' => $ck, 'cpage' => 1)); ?>#comments"><?php echo $cl; ?></a>
    <?php endforeach; ?>
  </div>

  <div class="adm-hint" style="margin:0 0 12px;">
    当前命中 <b><?php echo $cmt_total; ?></b> 条<?php if ($cq !== ''): ?>（关键词「<?php echo htmlspecialchars($cq); ?>」）<?php endif; ?>
    · 第 <?php echo $cpage; ?> / <?php echo $cpages; ?> 页
    <br>「<b>置顶</b>」的留言固定显示在留言板最上方（前台单独一组，不参与滚动分页）；「<b>隐藏</b>」的留言访客看不到，但你自己仍可回复、随时恢复。
  </div>

  <?php if (empty($comments) && $cmt_total === 0): ?>
    <div class="adm-empty"><?php echo ($cq !== '' || $cf !== 'all') ? '这个筛选条件下没有留言' : '暂无留言'; ?></div>
  <?php else: ?>

  <form method="post" action="<?php echo adm_url(); ?>#comments">
    <input type="hidden" name="cpage" value="<?php echo $cpage; ?>">

    <div class="adm-batch">
      <label class="sel" style="display:flex;align-items:center;gap:7px;cursor:pointer;">
        <input type="checkbox" id="cmtAll" style="width:15px;height:15px;accent-color:#07C160;cursor:pointer;">
        全选本页 · 已选 <b id="cmtSel">0</b> 条
      </label>
      <button type="submit" class="bi" name="batch" value="pin">置顶</button>
      <button type="submit" class="bi" name="batch" value="unpin">取消置顶</button>
      <button type="submit" class="bi" name="batch" value="hide">隐藏</button>
      <button type="submit" class="bi" name="batch" value="show">取消隐藏</button>
      <button type="submit" class="bi danger" name="batch" value="del" onclick="return confirm('确认删除勾选的留言？此操作不可恢复。')">删除</button>
    </div>

    <div class="adm-scroll">
    <table class="adm-table">
      <thead><tr><th class="adm-cbx"></th><th>ID</th><th>状态</th><th>昵称</th><th>内容</th><th>IP</th><th>时间</th><th>操作</th></tr></thead>
      <tbody>
      <?php
        foreach ($comments as $c):
          $c_pin  = !empty($c['pinned']);
          $c_hid  = !empty($c['hidden']);
          $c_rep  = !empty($c['reply']);
          $rowcls = $c_hid ? 'adm-row-hidden' : ($c_pin ? 'adm-row-featured' : '');
      ?>
      <tr class="<?php echo $rowcls; ?>">
        <td class="adm-cbx"><input type="checkbox" class="cmt-cbx" name="ids[]" value="<?php echo (int)$c['id']; ?>"></td>
        <td class="text-muted">#<?php echo (int)$c['id']; ?></td>
        <td style="white-space:nowrap;">
          <?php if ($c_pin): ?><span class="adm-tag" style="background:#ff9f0a;">⭐ 置顶</span> <?php endif; ?>
          <?php if ($c_hid): ?><span class="adm-tag" style="background:#9ca3af;">已隐藏</span> <?php endif; ?>
          <?php if ($c_rep): ?><span class="adm-tag" style="background:#07C160;">已回复</span><?php else: ?><span class="adm-tag" style="background:#E5484D;">待回复</span><?php endif; ?>
          <?php if (!empty($c['likes'])): ?><span class="adm-tag" style="background:#12B7F5;">👍 <?php echo (int)$c['likes']; ?></span><?php endif; ?>
        </td>
        <td class="font-semibold" style="white-space:nowrap;"><?php echo htmlspecialchars($c['nick']); ?></td>
        <td>
          <div><?php echo nl2br(htmlspecialchars($c['text'])); ?></div>
          <?php if ($c_rep): ?>
          <div class="adm-reply-mini">💬 <b>已回复</b>：<?php echo nl2br(htmlspecialchars($c['reply'])); ?><?php if ($c['reply_at']) echo '<span class="rt">' . htmlspecialchars($c['reply_at']) . '</span>'; ?></div>
          <?php endif; ?>
        </td>
        <td><code class="adm-code"><?php echo htmlspecialchars($c['ip']); ?></code></td>
        <td class="text-muted" style="white-space:nowrap;"><?php echo htmlspecialchars($c['created_at']); ?></td>
        <td style="white-space:nowrap;">
          <a class="adm-btn mini" href="javascript:;" onclick="showReplyForm(<?php echo (int)$c['id']; ?>, this)">回复</a>
          <a class="adm-btn ghost mini" href="javascript:;" onclick="setFlags(<?php echo (int)$c['id']; ?>, {pinned:<?php echo $c_pin ? 0 : 1; ?>}, this)"><?php echo $c_pin ? '取消置顶' : '置顶'; ?></a>
          <a class="adm-btn ghost mini" href="javascript:;" onclick="setFlags(<?php echo (int)$c['id']; ?>, {hidden:<?php echo $c_hid ? 0 : 1; ?>}, this)"><?php echo $c_hid ? '恢复显示' : '隐藏'; ?></a>
          <a class="adm-btn red mini" href="<?php echo adm_url(array('del' => (int)$c['id'])); ?>" onclick="return confirm('确认删除这条留言？此操作不可恢复。')">删除</a>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($comments)): ?><tr><td colspan="8" class="adm-empty">本页没有留言</td></tr><?php endif; ?>
      </tbody>
    </table>
    </div>
  </form>

  <?php if ($cpages > 1):
    /* 页码只显示首尾 + 当前页附近 ±2，中间用省略号 —— 页多了也不会撑破一行 */
    $plink = function($n, $label = null) use ($cpage) {
        $t = ($label === null) ? (string)$n : $label;
        if ((int)$n === (int)$cpage) return '<span class="pg cur">' . $t . '</span>';
        return '<a href="' . adm_url(array('cpage' => $n)) . '#comments">' . $t . '</a>';
    };
    $win = array();
    for ($i = 1; $i <= $cpages; $i++) {
        if ($i === 1 || $i === $cpages || abs($i - $cpage) <= 2) $win[] = $i;
    }
  ?>
  <div class="adm-pager">
    <?php echo $plink(max(1, $cpage - 1), '‹ 上一页'); ?>
    <?php
      $prev = 0;
      foreach ($win as $i) {
          if ($prev && $i - $prev > 1) echo '<span class="gap">…</span>';
          echo $plink($i);
          $prev = $i;
      }
    ?>
    <?php echo $plink(min($cpages, $cpage + 1), '下一页 ›'); ?>
    <span class="gap" style="margin-left:6px;">共 <?php echo $cmt_total; ?> 条 / <?php echo $cpages; ?> 页</span>
  </div>
  <?php endif; ?>

  <?php endif; ?>
</div>

<div class="adm-sec" id="notes">
  <h2>📝 随手记</h2>
  <div class="adm-hint" style="margin-top:0;">
    在这里写一句话，<b>关于页顶部就会多一段「现在」</b> —— 不用改代码、不用重新部署。
    手机上打开后台也能记，一句话就行。最新一条显示为「现在」，下面再列最多 4 条更早的。
  </div>

  <form method="post" action="<?php echo adm_url(); ?>#notes" class="adm-bar" style="margin:14px 0 16px;">
    <input type="text" name="note_text" maxlength="120" class="adm-input" autocomplete="off"
           placeholder="比如：这周在打三角洲，晚上十点后在线"
           style="flex:1;min-width:220px;">
    <button type="submit" name="note_add" value="1" class="adm-btn">记下来</button>
  </form>

  <?php
    $note_rows = adm_rows($mysqli, "SELECT id, body, created_at FROM mn_notes ORDER BY id DESC LIMIT 10");
    if (empty($note_rows)):
  ?>
    <div class="adm-hint" style="margin:0;">还没有任何随手记 —— 写下第一条，关于页才会出现「现在」区块。</div>
  <?php else: ?>
    <div style="border-top:1px solid var(--tw-line);">
      <?php foreach ($note_rows as $nr): ?>
      <div style="display:flex;gap:12px;align-items:flex-start;padding:12px 0;border-bottom:1px solid var(--tw-line);">
        <div style="flex:1;min-width:0;">
          <div style="font-size:13.5px;line-height:1.75;word-break:break-word;"><?php echo htmlspecialchars($nr['body']); ?></div>
          <div class="adm-hint" style="margin:4px 0 0;"><?php echo htmlspecialchars(date('Y-m-d H:i', strtotime($nr['created_at']))); ?></div>
        </div>
        <a class="adm-btn red mini" href="<?php echo adm_url(array('delnote' => (int)$nr['id'])); ?>#notes"
           onclick="return confirm('删除这条随手记？')">删除</a>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="adm-hint">最多显示最近 10 条；更早的仍留在库里，只是页面不再显示。</div>
  <?php endif; ?>
</div>

<div class="adm-sec" id="content">
  <h2>✏️ 前台内容</h2>
  <div class="adm-hint" style="margin-top:0;">
    这些文案存在数据库里，前台页面读到就会替换掉页面自带的文字 —— <b>改一句话不用改代码、不用重新部署。</b>
    <br><b>留空 = 用页面内置的默认值</b>（每个输入框的灰色提示文字就是那个默认值，清空并保存即可还原）。
    标签类支持逗号分隔，中英文逗号、换行都行。
  </div>

  <?php
    /* 前台文案表单：字段 / 中文标签 / 控件类型 / 说明 */
    $FORM_FIELDS = array(
        array('card_name',      '名片 · 名字',       'input',    '首页大标题，也是分享卡片上的标题'),
        array('card_region',    '名片 · 地区',       'input',    '显示在名字下方，格式随意，如「安徽 阜阳」'),
        array('card_signature', '名片 · 一句话签名', 'input',    '名字下方带引号的那一行'),
        array('wx_id',          '微信 · 微信号',     'input',    '微信面板上的微信号 + 复制按钮'),
        array('wx_name',        '微信 · 昵称',       'input',    '关于页「微信名称」那一行'),
        array('qq_number',      'QQ · 号码',         'input',    '只能填数字（4–20 位）'),
        array('qq_nick',        'QQ · 昵称',         'input',    '关于页「QQ 昵称」那一行'),
        array('qq_share',       'QQ · 加好友链接',   'input',    'http(s) 开头，「一键加好友」跳转的目标'),
        array('about_text',     '关于我 · 正文',     'textarea', '关于我这一段，换行会保留'),
        array('about_tags',     '关于我 · 标签',     'csv',      '关于我下面的小圆标签'),
        array('wall_quote',     '个性墙 · 一句话',   'input',    '关于页个性墙的大字'),
        array('wall_tags',      '个性墙 · 标签',     'csv',      '个性墙的表情标签'),
    );
  ?>
  <div class="adm-form">
    <?php
      foreach ($FORM_FIELDS as $f):
        $fk = $f[0]; $flabel = $f[1]; $ftype = $f[2]; $fdesc = $f[3];
        $cur = $cv($fk);
        $ph  = isset($DEFAULTS[$fk]) ? $DEFAULTS[$fk] : '';
    ?>
    <div class="adm-field<?php echo ($ftype === 'input') ? '' : ' wide'; ?>">
      <label for="cf_<?php echo $fk; ?>"><?php echo $flabel; ?><code><?php echo $fk; ?></code></label>
      <?php if ($ftype === 'textarea'): ?>
        <textarea id="cf_<?php echo $fk; ?>" data-cfg="<?php echo $fk; ?>" placeholder="<?php echo htmlspecialchars($ph); ?>"><?php echo htmlspecialchars($cur); ?></textarea>
      <?php else: ?>
        <input type="text" id="cf_<?php echo $fk; ?>" data-cfg="<?php echo $fk; ?>" spellcheck="false"
               value="<?php echo htmlspecialchars($cur); ?>" placeholder="<?php echo htmlspecialchars($ph); ?>">
      <?php endif; ?>
      <div class="hint"><?php echo $fdesc; ?><?php if ($ftype === 'csv'): ?> · <b>逗号分隔</b><?php endif; ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="adm-save">
    <button type="button" class="adm-btn" id="cfgSaveBtn" onclick="saveContent()">保存前台内容</button>
    <button type="button" class="adm-btn ghost" onclick="location.href='<?php echo adm_url(); ?>#content'">放弃修改</button>
    <span class="state" id="cfgState"></span>
  </div>
</div>

<div class="adm-sec" id="export">
  <h2>📤 导出数据</h2>
  <div class="adm-hint" style="margin-top:0;">
    四张表<b>目前没有任何自动备份</b> —— 手滑删库、换主机、空间到期都不可逆。
    建议隔一段时间点一下这里，把文件存到自己的电脑或网盘上。CSV 带 UTF-8 BOM，Excel 直接打开中文不乱码。
  </div>

  <div class="adm-dl">
    <a href="../api/export.php?type=visits&amp;secret=<?php echo $q($secret); ?>">
      <div class="dt">📄 访客记录 CSV</div>
      <div class="dd">每次访问一行：IP、归属地、运营商、设备、浏览器、系统、页面、停留时长、来源、UA。</div>
    </a>
    <?php if ($vq !== '' || $vf !== 'all'): ?>
    <a href="../api/export.php?type=visits&amp;secret=<?php echo $q($secret); ?>&amp;vq=<?php echo $q($vq); ?>&amp;vf=<?php echo $q($vf); ?>">
      <div class="dt">🔎 导出当前筛选结果</div>
      <div class="dd">只导出上面访客区当前筛选出的 <b><?php echo $total_visits_all; ?></b> 个 IP 的记录。</div>
    </a>
    <?php endif; ?>
    <a href="../api/export.php?type=comments&amp;secret=<?php echo $q($secret); ?>">
      <div class="dt">💬 留言 CSV</div>
      <div class="dd">每条留言一行：昵称、内容、主人回复、置顶 / 隐藏状态、IP、UA、时间。</div>
    </a>
    <a href="../api/export.php?type=all&amp;secret=<?php echo $q($secret); ?>">
      <div class="dt">🗄️ 全库 JSON 备份</div>
      <div class="dd">四张表全量数据（访客 / 留言 / 配置 / 游戏），可用于恢复或迁移到别的主机。</div>
    </a>
    <a href="../api/install.php?secret=<?php echo $q($secret); ?>" target="_blank" rel="noopener"
       onclick="return confirm('重新执行建表与补列语句。不会删除已有数据，用于首次初始化或升级表结构。继续？')">
      <div class="dt">🛠️ 初始化 / 升级数据库</div>
      <div class="dd">建表 + 补齐缺失的列，幂等操作，不删数据。新开标签页打开。</div>
    </a>
  </div>

  <div class="adm-hint">⚠️ 导出文件里含访客 IP 等他人数据，<b>请勿外发</b>。</div>
</div>

  <?php
    /* 页面修改时间：动态页直接读服务器文件系统 mtime，最准确 */
    $mt = @filemtime(__FILE__);
    if (!$mt) $mt = time();
  ?>
  <footer class="page-mtime">本页面最后更新：<time datetime="<?php echo date('c', $mt); ?>"><?php echo date('Y-m-d H:i', $mt); ?></time></footer>

</div><!-- /adm-shell -->
<!-- Chart.js 4.5.1（MIT 许可，本地引入，不依赖外部 CDN） -->
<script src="../js/chart.umd.min.js?v=61"></script>
<script>
/* ---- 深浅色切换（后台独立于前台，存 localStorage） ---- */
function applyTheme(t){
  document.documentElement.setAttribute('data-theme', t);
  var b = document.getElementById('themeBtn');
  if (b) b.textContent = (t === 'dark') ? '☀️' : '🌙';
  try { localStorage.setItem('mn_admin_theme', t); } catch (e) {}
}
function toggleTheme(){
  var cur = document.documentElement.getAttribute('data-theme');
  applyTheme(cur === 'dark' ? 'light' : 'dark');
}
(function(){
  var t = document.documentElement.getAttribute('data-theme');
  if (!t) t = (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
  var b = document.getElementById('themeBtn');
  if (b) b.textContent = (t === 'dark') ? '☀️' : '🌙';
})();

function toggleGroup(row) {
  row.classList.toggle('open');
  var next = row.nextElementSibling;
  if (next && next.classList.contains('adm-ip-detail')) {
    next.classList.toggle('open');
  }
}

/* ---- 统计排除：把输入框里的 IP / 前缀加入站主名单 ---- */
function addOwnerIp(){
  var el = document.getElementById('ownerIpInput');
  var v  = el ? (el.value || '').trim() : '';
  if (!v) { if (el) el.focus(); return; }
  /* 用服务端生成的链接做模板，这样当前视图参数（range/cq/cf/…）会被带上，
     加完 IP 回到页面时筛选条件不丢 */
  var tpl = <?php echo json_encode(adm_url(array('owner' => 'add', 'ip' => '__IP__'))); ?>;
  location.href = tpl.replace('__IP__', encodeURIComponent(v));
}

/* ---- 留言回复 ---- */
var ADMIN_SECRET = <?php echo json_encode($secret); ?>;
var GAMES_DATA = <?php echo json_encode($games, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;

/* ============================================================
 * 游戏：排序 / 常玩
 * 走后端 api/games.php（同一套鉴权与校验），改完刷新页面看结果。
 * ========================================================== */
/* 原地替换单个区块：保住滚动位置与其它区块状态（号主铁律：绝不整页重载） */
function rtRefresh(region){
  if (!region) return;
  var box = document.querySelector('[data-rt="' + region + '"]');
  if (!box) return;
  var y = window.scrollY || document.documentElement.scrollTop || 0;
  fetch(location.pathname + location.search, {credentials:'same-origin', cache:'no-store'})
    .then(function(r){ return r.ok ? r.text() : ''; })
    .then(function(html){
      if (!html) return;
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var fresh = doc.querySelector('[data-rt="' + region + '"]');
      if (!fresh) return;
      box.innerHTML = fresh.innerHTML;
      window.scrollTo(0, y);           /* 内容高度可能变，回来再校正一次 */
    })
    .catch(function(){ });
}

function gPost(body, onOk){
  fetch('../api/games.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok) onOk(d);
      else alert((d && d.error) || '操作失败');
    }).catch(function(){ alert('网络错误，请重试'); });
}
function moveGame(id, dir){
  gPost({ action:'move', id:id, dir:dir }, function(d){
    /* moved=0 表示已经在最前 / 最后了，没必要刷新 */
    if (d.moved) rtRefresh('games');
    else alert(d.note || '已经到头了');
  });
}
function featureGame(id, on){
  gPost({ action:'feature', id:id, featured:on }, function(){ rtRefresh('games'); });
}

/* ============================================================
 * 留言：置顶 / 隐藏开关 + 批量勾选
 * ========================================================== */
function setFlags(id, flags, el){
  var body = { action:'setflags', id:id };
  for (var k in flags){
    if (Object.prototype.hasOwnProperty.call(flags, k)) body[k] = flags[k];
  }
  if (el) el.style.opacity = '.4';
  fetch('../api/comment.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok) rtRefresh('comments');
      else { if (el) el.style.opacity = ''; alert((d && d.error) || '操作失败'); }
    }).catch(function(){ if (el) el.style.opacity = ''; alert('网络错误，请重试'); });
}

/* 全选 / 单选联动 + 已选计数（纯前端，实际提交走表单 POST） */
(function(){
  var all = document.getElementById('cmtAll');
  var cnt = document.getElementById('cmtSel');
  if (!all || !cnt) return;

  function boxes(){ return Array.prototype.slice.call(document.querySelectorAll('.cmt-cbx')); }
  function sync(){
    var bs = boxes(), n = 0;
    bs.forEach(function(b){ if (b.checked) n++; });
    cnt.textContent = n;
    all.checked = (bs.length > 0 && n === bs.length);
    all.indeterminate = (n > 0 && n < bs.length);
  }
  all.addEventListener('change', function(){
    boxes().forEach(function(b){ b.checked = all.checked; });
    sync();
  });
  document.addEventListener('change', function(e){
    if (e.target && e.target.classList && e.target.classList.contains('cmt-cbx')) sync();
  });
  sync();
})();

/* ============================================================
 * 前台内容保存
 * 收集所有 [data-cfg] 输入框，整批交给 api/settings.php 的批量模式。
 * 留空的字段会被存成空串 —— 前端读到空串就回落到页面内置默认值。
 * ========================================================== */
function saveContent(){
  var btn = document.getElementById('cfgSaveBtn');
  var st  = document.getElementById('cfgState');
  if (!btn || !st) return;

  var items = {};
  Array.prototype.forEach.call(document.querySelectorAll('[data-cfg]'), function(el){
    items[el.getAttribute('data-cfg')] = el.value;
  });

  btn.disabled = true;
  st.className = 'state';
  st.textContent = '保存中…';

  fetch('../api/settings.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ items: items })
  }).then(function(r){ return r.json(); })
    .then(function(d){
      btn.disabled = false;
      if (d && d.ok){
        var n = 0;
        for (var k in d.saved){ if (Object.prototype.hasOwnProperty.call(d.saved, k)) n++; }
        st.className = 'state ok';
        st.textContent = '✓ 已保存 ' + n + ' 项，前台刷新即可看到';
      } else {
        st.className = 'state err';
        st.textContent = '✗ ' + ((d && d.error) || '保存失败');
      }
    }).catch(function(){
      btn.disabled = false;
      st.className = 'state err';
      st.textContent = '✗ 网络错误，请重试';
    });
}

/* ---- 游戏好友管理 ---- */
var editId = 0; /* 0 = 新增；>0 = 编辑中 */

function renderIconPreview(val){
  var p = document.getElementById('gIconPreview');
  if (!p) return;
  var v = (val || '').trim();
  if (/^(https?:\/\/|\/uploads\/|uploads\/)/i.test(v)){
    p.innerHTML = '<img src="' + v.replace(/"/g, '&quot;') + '" alt="">';
    p.classList.remove('empty');
  } else if (v){
    p.textContent = v;
    p.classList.remove('empty');
  } else {
    p.textContent = '';
    p.classList.add('empty');
  }
}

function editGame(id, btn){
  var g = null;
  for (var i = 0; i < GAMES_DATA.length; i++){ if (GAMES_DATA[i].id == id){ g = GAMES_DATA[i]; break; } }
  if (!g){ alert('未找到该游戏'); return; }
  editId = id;
  document.getElementById('gName').value = g.name;
  document.getElementById('gIcon').value = g.icon;
  document.getElementById('gType').value = g.type;
  document.getElementById('gValue').value = g.value;
  document.getElementById('gNote').value = g.note;
  renderIconPreview(g.icon);
  document.getElementById('gSubmitBtn').textContent = '保存修改';
  document.getElementById('gCancelBtn').classList.remove('hidden');
  document.getElementById('gName').focus();
  window.scrollTo({ top:0, behavior:'smooth' });
}

function cancelEdit(){
  editId = 0;
  document.getElementById('gName').value = '';
  document.getElementById('gIcon').value = '';
  document.getElementById('gType').value = 'link';
  document.getElementById('gValue').value = '';
  document.getElementById('gNote').value = '';
  renderIconPreview('');
  document.getElementById('gSubmitBtn').textContent = '添加';
  document.getElementById('gCancelBtn').classList.add('hidden');
}

function saveGame(){
  var name  = document.getElementById('gName').value.trim();
  var icon  = document.getElementById('gIcon').value.trim();
  var type  = document.getElementById('gType').value;
  var value = document.getElementById('gValue').value.trim();
  var note  = document.getElementById('gNote').value.trim();
  if (!name){ alert('请输入游戏名称'); return; }
  if (!value){ alert('请输入链接或 ID'); return; }
  var action = editId > 0 ? 'update' : 'add';
  var body = { action:action, name:name, icon:icon, type:type, value:value, note:note };
  if (action === 'update') body.id = editId;
  fetch('../api/games.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body)
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok){ rtRefresh('games'); }
      else { alert((d && d.error) || '保存失败'); }
    }).catch(function(){ alert('网络错误，请重试'); });
}

function uploadIcon(input){
  var f = input.files && input.files[0];
  if (!f) return;
  if (f.size > 2 * 1024 * 1024){ alert('图片过大（最大 2MB）'); input.value = ''; return; }
  var fd = new FormData();
  fd.append('file', f);
  document.getElementById('gIconUploadBtn').textContent = '上传中…';
  document.getElementById('gIconUploadBtn').disabled = true;
  fetch('../api/upload.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    body: fd
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok){
        document.getElementById('gIcon').value = d.url;
        renderIconPreview(d.url);
      } else {
        alert((d && d.error) || '上传失败');
      }
    }).catch(function(){ alert('上传失败，请重试'); })
    .then(function(){
      document.getElementById('gIconUploadBtn').textContent = '上传图标';
      document.getElementById('gIconUploadBtn').disabled = false;
      input.value = '';
    });
}

function delGame(id){
  if (!confirm('确认删除该游戏？')) return;
  fetch('../api/games.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action:'delete', id:id })
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok){ rtRefresh('games'); }
      else { alert((d && d.error) || '删除失败'); }
    }).catch(function(){ alert('网络错误，请重试'); });
}
function closeReplyForm(){
  var f = document.querySelector('.reply-form-row');
  if (f) f.parentNode.removeChild(f);
}
function showReplyForm(id, btn){
  closeReplyForm();
  var tr = btn.closest('tr');
  var formRow = document.createElement('tr');
  formRow.className = 'adm-rf-row';
  var td = document.createElement('td');
  td.colSpan = 8;   /* 与留言表列数一致（勾选框 / ID / 状态 / 昵称 / 内容 / IP / 时间 / 操作） */
  td.innerHTML =
    '<div class="adm-reply-form">' +
      '<textarea id="replyText" placeholder="输入回复内容…（会展示在留言板该条留言下方）"></textarea>' +
      '<div style="white-space:nowrap;">' +
        '<button class="adm-rf-ok" onclick="submitReply(' + id + ')">提交</button>' +
        '<button class="adm-rf-cancel" onclick="closeReplyForm()">取消</button>' +
      '</div>' +
    '</div>';
  formRow.appendChild(td);
  tr.parentNode.insertBefore(formRow, tr.nextSibling);
  var ta = document.getElementById('replyText');
  if (ta) ta.focus();
}
function submitReply(id){
  var ta = document.getElementById('replyText');
  var text = ta ? ta.value.trim() : '';
  if (!text){ alert('回复内容不能为空'); return; }
  fetch('../api/comment.php?secret=' + encodeURIComponent(ADMIN_SECRET), {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ action: 'reply', id: id, reply: text })
  }).then(function(r){ return r.json(); })
    .then(function(d){
      if (d && d.ok){ rtRefresh('comments'); }
      else { alert((d && d.error) || '回复失败'); }
    }).catch(function(){ alert('网络错误，请重试'); });
}

/* 图标输入实时预览 */
document.getElementById('gIcon').addEventListener('input', function(){
  renderIconPreview(this.value);
});
renderIconPreview('');

/* ---- 访客数据可视化：Chart.js 4.5.1（MIT） ---- */
(function(){
  if (typeof Chart === 'undefined') return;
  Chart.defaults.font.family = '-apple-system,"PingFang SC","Microsoft YaHei",system-ui,sans-serif';
  Chart.defaults.font.size = 12;
  Chart.defaults.color = '#888';
  var PALETTE = ['#07C160','#12B7F5','#FF9F0A','#7C5CFF','#FF6B6E','#00C2C7','#F0932B','#3FCBFF','#0AD97B','#C77DFF'];

  var TREND = <?php echo json_encode($trend, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
  var DIST = {
    device:  <?php echo json_encode($dist_device,  JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
    browser: <?php echo json_encode($dist_browser, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
    os:      <?php echo json_encode($dist_os,      JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
    region:  <?php echo json_encode($dist_region,  JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>,
    isp:     <?php echo json_encode($dist_isp,     JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>
  };
  var HOUR = <?php echo json_encode($hour_dist, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;
  var REF  = <?php echo json_encode($ref_dist,  JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); ?>;

  function emptyBox(el, msg){
    if (el && el.parentNode) el.parentNode.innerHTML = '<div class="adm-empty">' + msg + '</div>';
  }
  function toXY(list, emptyLabel){
    var labels = [], data = [];
    (list || []).forEach(function(d){
      labels.push((d.v === '' || d.v === null) ? (emptyLabel || '未知') : d.v);
      data.push(parseInt(d.c, 10) || 0);
    });
    return { labels: labels, data: data };
  }

  /* ① 7 天趋势柱状图：渐变填充 + 圆角 */
  var tEl = document.getElementById('trendChart');
  if (tEl){
    var labels = [], data = [];
    TREND.forEach(function(t){ labels.push(String(t.day).slice(5)); data.push(parseInt(t.count, 10) || 0); });
    var g = tEl.getContext('2d').createLinearGradient(0, 0, 0, 210);
    g.addColorStop(0, '#0AD97B'); g.addColorStop(1, '#06AD56');
    new Chart(tEl, {
      type: 'bar',
      data: { labels: labels, datasets: [{ label:'独立访客', data: data, backgroundColor: g, borderRadius: 8, borderSkipped: false, maxBarThickness: 48 }] },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: { backgroundColor:'rgba(28,32,38,.92)', padding:10, cornerRadius:8, displayColors:false,
            callbacks: { label: function(c){ return c.parsed.y + ' 个独立 IP'; } } }
        },
        scales: {
          x: { grid:{ display:false }, border:{ display:false } },
          y: { beginAtZero:true, ticks:{ precision:0, stepSize:1 }, grid:{ color:'#f0f1f3' }, border:{ display:false } }
        }
      }
    });
  }

  /* ② 三个环形图：设备 / 浏览器 / 操作系统 */
  function doughnut(id, list){
    var el = document.getElementById(id);
    if (!el) return;
    var d = toXY(list);
    if (!d.data.length){ emptyBox(el, '暂无数据'); return; }
    new Chart(el, {
      type: 'doughnut',
      data: { labels: d.labels, datasets: [{ data: d.data, backgroundColor: PALETTE, borderWidth: 2, borderColor: '#fff', hoverOffset: 6 }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '62%',
        plugins: {
          legend: { position:'bottom', labels:{ boxWidth:9, boxHeight:9, padding:9, usePointStyle:true, pointStyle:'circle' } },
          tooltip: { backgroundColor:'rgba(28,32,38,.92)', padding:10, cornerRadius:8,
            callbacks: { label: function(c){ return c.label + '：' + c.parsed + ' 次'; } } }
        }
      }
    });
  }
  doughnut('deviceChart', DIST.device);
  doughnut('browserChart', DIST.browser);
  doughnut('osChart', DIST.os);

  /* ③ 横向条形图：地区 / 运营商 */
  function hbar(id, list, color){
    var el = document.getElementById(id);
    if (!el) return;
    var d = toXY(list, '未知');
    if (!d.data.length){ emptyBox(el, '暂无数据'); return; }
    new Chart(el, {
      type: 'bar',
      data: { labels: d.labels, datasets: [{ data: d.data, backgroundColor: color, borderRadius: 6, borderSkipped: false, maxBarThickness: 22 }] },
      options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: {
          legend: { display:false },
          tooltip: { backgroundColor:'rgba(28,32,38,.92)', padding:10, cornerRadius:8, displayColors:false,
            callbacks: { label: function(c){ return c.parsed.x + ' 次'; } } }
        },
        scales: {
          x: { beginAtZero:true, ticks:{ precision:0, stepSize:1 }, grid:{ color:'#f0f1f3' }, border:{ display:false } },
          y: { grid:{ display:false }, border:{ display:false }, ticks:{ autoSkip:false } }
        }
      }
    });
  }
  hbar('regionChart', DIST.region, '#12B7F5');
  hbar('ispChart', DIST.isp, '#FF9F0A');

  /* ④ 时段分布：24 根细柱，峰值那根单独用实心品牌绿高亮 */
  var hEl = document.getElementById('hourChart');
  if (hEl){
    var hLabels = [], hData = [], peak = 0, peakV = -1;
    HOUR.forEach(function(t){
      hLabels.push(t.h);
      var v = parseInt(t.c, 10) || 0;
      hData.push(v);
      if (v > peakV){ peakV = v; peak = t.h; }
    });
    if (peakV <= 0){
      emptyBox(hEl, '区间内还没有访问');
    } else {
      new Chart(hEl, {
        type: 'bar',
        data: { labels: hLabels, datasets: [{
          data: hData,
          backgroundColor: hData.map(function(v, i){ return i === peak ? '#07C160' : 'rgba(7,193,96,.26)'; }),
          borderRadius: 4, borderSkipped: false, maxBarThickness: 16
        }] },
        options: {
          responsive: true, maintainAspectRatio: false,
          plugins: {
            legend: { display: false },
            tooltip: { backgroundColor:'rgba(28,32,38,.92)', padding:10, cornerRadius:8, displayColors:false,
              callbacks: {
                title: function(c){ return c[0].label + ':00 – ' + c[0].label + ':59'; },
                label: function(c){ return c.parsed.y + ' 次访问'; }
              } }
          },
          scales: {
            x: { grid:{ display:false }, border:{ display:false },
                 ticks:{ maxRotation:0, autoSkip:true, callback:function(v,i){ return i % 3 === 0 ? i : ''; } } },
            y: { beginAtZero:true, ticks:{ precision:0, stepSize:1 }, grid:{ color:'#f0f1f3' }, border:{ display:false } }
          }
        }
      });
    }
  }
  hbar('refChart', REF, '#7C5CFF');
})();
</script>
</body>
</html>
