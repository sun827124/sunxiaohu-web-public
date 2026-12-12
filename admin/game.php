<?php
/**
 * 后台 · 🎮 游戏状态（QQ 扫码登录 · 守护进程版）
 *
 * ⚠ 关键修复历史（2026-11-01）：
 *   最初 `--start` 是「开浏览器 → 截图 → 立刻退出」，进程 4 秒就没了、chromium 也被关，
 *   于是二维码是「僵尸码」—— 用户扫了没有任何进程接收 QQ 回调，登录永远完不成；
 *   且有效期只有几秒。现在改为**常驻守护进程**：
 *     · qq_login.py --daemon 长期持有浏览器，二维码有效期 300 秒（5 分钟）
 *     · 本页只写请求文件 / 读状态文件，不再每次拉浏览器
 *     · 浏览器只在会话结束时关闭（2G 小机器不能常驻泄漏）
 */
require __DIR__ . '/page_head.php';

$BASE = dirname(__DIR__);
$PROV_F = $BASE . '/private/game_providers.json';
$STATUS_F = $BASE . '/api/game_status.json';
$GAMEDIR = '/opt/gamestatus';

function gj($f, $d = array()) {
    $j = @json_decode((string) @file_get_contents($f), true);
    return is_array($j) ? $j : $d;
}
/** 调 qq_login.py 的 CLI（守护进程类操作，很快，不会卡） */
function qqcli($args, $timeout = 25) {
    $dir = '/opt/gamestatus';
    $out = array(); $rc = 1;
    exec('cd ' . $dir . ' && timeout ' . (int) $timeout . ' /usr/bin/python3 ' . $args . ' 2>&1', $out, $rc);
    return trim(implode("\n", $out));
}
function run_py($args, $timeout = 120) {
    $dir = '/opt/gamestatus';
    $out = array(); $rc = 1;
    exec('cd ' . $dir . ' && timeout ' . (int) $timeout . ' /usr/bin/python3 ' . $args . ' 2>&1', $out, $rc);
    return array(trim(implode("\n", $out)), $rc);
}

$flash = '';
/* 心跳条目删除（hide = 清数据 + 进屏蔽名单，手机再报也不入库；unhide 撤销）
   直接文件操作，不绕 HTTP 自请求（open_basedir / allow_url_fopen 限制） */
if (isset($_POST['a']) && in_array((string) $_POST['a'], array('hide', 'unhide'), true)) {
    $hk = preg_replace('/[^a-z0-9_]/', '', (string) ($_POST['prov'] ?? ''));
    $HID_F = $BASE . '/private/hb_hidden.json';
    $HB_F  = $BASE . '/private/heartbeat.json';
    if ($hk !== '') {
        $hb = @json_decode((string) @file_get_contents($HB_F), true) ?: array();
        $hidden = array('keys' => array());
        if (is_readable($HID_F)) {
            $hj = @json_decode((string) @file_get_contents($HID_F), true);
            if (isset($hj['keys']) && is_array($hj['keys'])) { $hidden['keys'] = $hj['keys']; }
            elseif (is_array($hj)) { $hidden['keys'] = array_fill_keys(array_values($hj), ''); }
        }
        if ((string) $_POST['a'] === 'hide') {
            $_nm = trim((string) ($_POST['name'] ?? ''));
            if ($_nm === '' && isset($hb[$hk]['name'])) { $_nm = trim((string) $hb[$hk]['name']); }
            $hidden['keys'][$hk] = $_nm;
            /* 同名多键（dy 与 comssandroidugcaweme 都叫抖音）：一并屏蔽，删除才干净 */
            if ($_nm !== '') {
                foreach ($hb as $_k0 => $_v0) {
                    if ($_k0 !== $hk && is_array($_v0) && trim((string) ($_v0['name'] ?? '')) === $_nm) { $hidden['keys'][$_k0] = $_nm; }
                }
            }
            foreach (array_keys($hidden['keys']) as $_kd) { unset($hb[$_kd]); }
            @file_put_contents($HB_F . '.tmp', json_encode($hb, JSON_UNESCAPED_UNICODE));
            @chmod($HB_F . '.tmp', 0640);
            if (is_file($HB_F . '.tmp')) { @rename($HB_F . '.tmp', $HB_F); }
            $gs = @json_decode((string) @file_get_contents($STATUS_F), true) ?: array();
            foreach (array_keys($hidden['keys']) as $_kd) { unset($gs['providers'][$_kd]); }
            @file_put_contents($STATUS_F . '.tmp', json_encode($gs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            @chmod($STATUS_F . '.tmp', 0644);
            if (is_file($STATUS_F . '.tmp')) { @rename($STATUS_F . '.tmp', $STATUS_F); }
            $msg = '已删除并屏蔽（手机再上报也不会出现；可在下方恢复）';
        } else {
            $_nm2 = isset($hidden['keys'][$hk]) ? (string) $hidden['keys'][$hk] : '';
            unset($hidden['keys'][$hk]);
            if ($_nm2 !== '') {
                foreach ($hidden['keys'] as $_k3 => $_n3) { if ((string) $_n3 === $_nm2) { unset($hidden['keys'][$_k3]); } }
            }
            $msg = '已取消屏蔽，下次心跳会重新出现';
        }
        @file_put_contents($HID_F . '.tmp', json_encode($hidden, JSON_UNESCAPED_UNICODE));
        @chmod($HID_F . '.tmp', 0640);
        if (is_file($HID_F . '.tmp')) { @rename($HID_F . '.tmp', $HID_F); }
        $flash = $hk . '：' . $msg;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['a'] ?? '';
    if ($a === 'qqstart' || $a === 'qqstatus') {
        /* D-多游戏：选中的游戏键（默认 wzry） */
        $prov_key = isset($_POST['prov']) && preg_match('/^[a-z0-9_]{2,12}$/', (string) $_POST['prov'])
                    ? (string) $_POST['prov'] : 'wzry';
    }
    if ($a === 'qqstart') {
        /* 守护进程没跑就拉起来；必须以 www-data 身份（否则它写的状态文件属主是 root，后台读不到） */
        $pid = 0;
        $pf = '/opt/gamestatus/qq_daemon.pid';
        if (is_readable($pf)) { $j = json_decode((string) @file_get_contents($pf), true); $pid = (int) ($j['pid'] ?? 0); }
        $alive = false;
        if ($pid > 0) { $alive = (bool) @posix_kill($pid, 0); }
        if (!$alive) {
            exec('cd /opt/gamestatus && nohup /usr/bin/python3 auth/hok_qq.py --daemon'
                 . ' >> /opt/gamestatus/qq_daemon.log 2>&1 &');
            usleep(1200000);   /* 等它写出 pid 文件 */
        }
        $r = qqcli('auth/hok_qq.py --start --provider ' . $prov_key, 30);
        $j = json_decode($r, true);
        $flash = is_array($j) ? ('✓ ' . ($j['msg'] ?? '已通知生成')) : ('出码通知失败：' . mb_substr($r, 0, 200));
    } elseif ($a === 'qqstatus') {
        header('Content-Type: application/json; charset=utf-8');
        $r = qqcli('auth/hok_qq.py --status', 20);
        $j = json_decode($r, true);
        echo json_encode(is_array($j) ? $j : array('state' => 'error', 'msg' => mb_substr($r, 0, 200)),
                         JSON_UNESCAPED_UNICODE);
        exit;
    } elseif ($a === 'qqstop') {
        $r = qqcli('auth/hok_qq.py --stop', 15);
        $flash = '已停止扫码会话（释放浏览器内存）';
    } elseif ($a === 'fetch') {
        list($txt, $rc) = run_py('fetch.py', 90);
        $flash = '已执行抓取：' . mb_substr($txt, -160);
    } elseif ($a === 'saveprov') {
        $cfg = gj($PROV_F, array('providers' => array()));
        $cfg['providers'] = isset($cfg['providers']) && is_array($cfg['providers']) ? $cfg['providers'] : array();
        $pk = isset($_POST['prov']) && preg_match('/^[a-z0-9_]{2,12}$/', (string) $_POST['prov'])
              ? (string) $_POST['prov'] : 'wzry';
        $cur = $cfg['providers'][$pk] ?? array();
        foreach (array('token', 'userid', 'camp_id', 'qq_openid', 'qq_access_token') as $k) {
            $v = trim((string) ($_POST[$k] ?? ''));
            if ($v !== '') { $cur[$k] = $v; }
        }
        $cur['type'] = 'camp_hok';
        $cur['label'] = $cur['label'] ?? '王者荣耀';
        if (!empty($_POST['enabled'])) { $cur['enabled'] = true; }
        $cfg['providers'][$pk] = $cur;
        @file_put_contents($PROV_F, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($PROV_F, 0660);
        $flash = '营地凭据已保存';
    } elseif ($a === 'savedf') {
        $cfg = gj($PROV_F, array('providers' => array()));
        $cur = $cfg['providers']['sjz'] ?? array('label' => '三角洲行动', 'type' => 'df_api');
        $tk = trim((string) ($_POST['df_token'] ?? ''));
        $ft = trim((string) ($_POST['framework_token'] ?? ''));
        if ($tk !== '') { $cur['df_token'] = $tk; }
        if ($ft !== '') { $cur['framework_token'] = $ft; }
        $cur['type'] = 'df_api';
        if (!empty($_POST['df_enabled'])) { $cur['enabled'] = true; } else { $cur['enabled'] = false; }
        $cfg['providers']['sjz'] = $cur;
        @file_put_contents($PROV_F, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($PROV_F, 0660);
        $flash = '三角洲凭据已保存（df_token ' . strlen((string) ($cur['df_token'] ?? '')) . ' 位）';
    } elseif ($a === 'disableprov') {
        $cfg = gj($PROV_F, array('providers' => array()));
        $cfg['providers']['wzry']['enabled'] = false;
        @file_put_contents($PROV_F, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($PROV_F, 0660);
        $flash = '已关闭服务端抓取（回到手机心跳）';
    }
}

$gstat = gj($STATUS_F, array());
$prov = gj($PROV_F, array('providers' => array()));
$wzry = $prov['providers']['wzry'] ?? array();
$tk = (string) ($wzry['token'] ?? '');
$mask = $tk === '' ? '（未配置）' : (substr($tk, 0, 6) . '…' . substr($tk, -4) . '（' . strlen($tk) . ' 位）');
$SRC = array('camp_api' => '营地接口（服务端抓取）', '手机心跳' => '手机上报');
/* 三角洲凭据状态文案（模板里直接输出，避免在 HTML 中塞复杂表达式） */
$dfs = $prov['providers']['sjz'] ?? array();
$dfT = (string) ($dfs['df_token'] ?? '');
$dfF = (string) ($dfs['framework_token'] ?? '');
$dfState = 'API Token ' . ($dfT === '' ? '未填' : (substr($dfT, 0, 6) . '…(' . strlen($dfT) . '位)'))
         . ' · frameworkToken ' . ($dfF === '' ? '未填' : (substr($dfF, 0, 6) . '…(' . strlen($dfF) . '位)'))
         . ' · 状态 ' . (!empty($dfs['enabled']) ? '已启用' : '未启用');
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('游戏状态 · 数字名片后台', adm_style_files()); ?><p><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'game'; include __DIR__ . '/nav.php'; ?>
<h1>🎮 游戏状态</h1>
<p class="sub">在线状态来源：<b>营地接口（服务端直连抓取）</b> 与 <b>手机上报</b>。营地接口可用时优先，失败自动降级回手机心跳。</p>

<?php if ($flash !== ''): ?><div class="flash"><?= htmlspecialchars($flash) ?></div><?php endif; ?>

<div data-rt="gs">
<div class="sec">
  <h2>各游戏当前状态 <span class="pill">数据生成于 <?= htmlspecialchars($gstat['generated'] ?? '—') ?></span></h2>
  <table>
    <tr><th>游戏</th><th>状态</th><th>来源</th><th>时间</th><th>说明</th><th style="width:64px"></th></tr>
    <?php
    $provs = is_array($gstat['providers'] ?? null) ? $gstat['providers'] : array();
    /* B-去重：delta 与 sjz 指向同一个「三角洲行动」（前者是被禁用的空壳 provider），只显示一行 */
    $HIDE = array('delta');
    foreach ($provs as $hk => $hp) {
        if (in_array($hk, $HIDE, true)) { continue; }
        /* 与状态页同规则：MacroDroid 未替换的模板变量、测试名不展示 */
        $_nm0 = trim((string) (($hp['label'] ?? '') !== '' ? $hp['label'] : $hk));
        if (strpos($_nm0, '{') !== false || strpos($_nm0, '}') !== false) { continue; }
        if ($_nm0 === '你好' || $_nm0 === 'test' || $_nm0 === '测试') { continue; }
        $p = $hp; $k = $hk;
        $d = is_array($p['data'] ?? null) ? $p['data'] : array();
        $online = array_key_exists('online', $d) ? $d['online'] : null;
        $srcKey = $d['source'] ?? '手机心跳';
        $upd = (string) ($p['updated'] ?? '');
        $ts = $upd !== '' ? (strtotime($upd) ?: 0) : 0;
        $age = $ts ? round((time() - $ts) / 60) . ' 分钟前' : '';
        /* B-诚实显示：心跳超过 15 分钟没报 → 不是「离线」，而是「没有数据」。
           原来看起来像在线判断，实际只是数据源断了（三角洲心跳停了 23 小时却显示"离线"，误导） */
        $noData = ($srcKey !== 'camp_api') && (!empty($p['stale']) || ($ts && (time() - $ts) > 900));
        $stale = $noData;
        $cls = $stale ? 'stale' : ($online === true ? 'on' : ($online === false ? 'off' : ''));
        if ($noData) {
            $label = '未连接';                      /* 数据源停了，不能谎称离线 */
        } else {
            $label = $online === true ? ($d['online_text'] ?? '在线')
                   : ($online === false ? ($d['online_text'] ?? '离线') : '未知');
        }
    ?>
    <tr>
      <td><?= htmlspecialchars($p['label'] ?? $k) ?> <span class="mut">(<?= htmlspecialchars($k) ?>)</span></td>
      <td><span class="pill <?= $cls ?>"><?= htmlspecialchars($label) ?></span>
          <?php if ($stale): ?><span class="mut" style="font-size:11.5px">· 数据源已停，不是真离线</span><?php endif; ?></td>
      <td><span class="pill <?= $SRC[$srcKey] ? 'api' : '' ?>"><?= htmlspecialchars($SRC[$srcKey] ?? $srcKey) ?></span></td>
      <td class="mut"><?= htmlspecialchars($upd ?: '—') ?><?= $age ? "（{$age}）" : '' ?></td>
      <td class="mut"><?= htmlspecialchars(mb_substr((string) ($p['note'] ?? ''), 0, 60)) ?></td>
      <td><form method="post" style="margin:0" onsubmit="return confirm('删除并屏蔽「<?= htmlspecialchars($k) ?>」？手机再上报也不会出现。')">
        <input type="hidden" name="a" value="hide"><input type="hidden" name="prov" value="<?= htmlspecialchars($k) ?>"><input type="hidden" name="name" value="<?= htmlspecialchars($p['label'] ?? $k) ?>">
        <button class="gray" style="padding:2px 9px;font-size:11.5px">删除</button></form></td>
    </tr>
    <?php } ?>
  </table>
  <form method="post" class="row"><input type="hidden" name="a" value="fetch">
    <button class="gray">🔄 立即抓取一次</button><span class="mut" style="font-size:11.5px">（cron 每 5 分钟自动抓）</span>
  </form>
</div>

</div>
<div class="sec" data-rt="hh">
  <h2>🚫 已屏蔽的心跳条目 <span class="pill">删除过的应用在这里恢复</span></h2>
  <?php
  $hidden = array('keys' => array());
  $hf = $BASE . '/private/hb_hidden.json';
  if (is_readable($hf)) {
      $hj2 = @json_decode((string) @file_get_contents($hf), true);
      if (isset($hj2['keys']) && is_array($hj2['keys'])) { $hidden['keys'] = $hj2['keys']; }
      elseif (is_array($hj2)) { $hidden['keys'] = array_fill_keys(array_values($hj2), ''); }
  }
  if (!$hidden['keys']) { ?>
    <div class="mut">没有屏蔽项。</div>
  <?php } else { ?>
    <table>
      <tr><th>key</th><th>名称</th><th style="width:110px">操作</th></tr>
      <?php foreach ($hidden['keys'] as $hk2 => $hn2) { ?>
      <tr><td><?= htmlspecialchars($hk2) ?></td>
        <td class="mut"><?= htmlspecialchars($hn2 !== '' ? $hn2 : '（仅 key）') ?></td>
        <td><form method="post" style="margin:0">
          <input type="hidden" name="a" value="unhide"><input type="hidden" name="prov" value="<?= htmlspecialchars($hk2) ?>">
          <button class="gray" style="padding:2px 9px;font-size:11.5px">取消屏蔽</button></form></td></tr>
      <?php } ?>
    </table>
  <?php } ?>
</div>

<div class="sec">
  <h2>🔐 用手机 QQ 扫码登录 <span class="pill">你的账号都是 QQ，走这个</span></h2>
  <p class="sub" style="margin:0 0 8px">当前凭据 <code class="inl"><?= htmlspecialchars($mask) ?></code>
     · 服务端抓取：<b><?= !empty($wzry['enabled']) ? '已开启' : '未开启' ?></b></p>
  <form method="post" class="row" id="qqForm">
    <input type="hidden" name="a" value="qqstart">
    <?php
    /* D-多游戏：只有 type=camp_hok 的才能走扫码（三角洲走第三方 df-api，另有区块） */
    $scanG = array();
    foreach ((array) ($prov['providers'] ?? array()) as $pk => $pv) {
        if (($pv['type'] ?? '') === 'camp_hok') { $scanG[$pk] = $pv['label'] ?? $pk; }
    }
    if (!$scanG) { $scanG = array('wzry' => '王者荣耀'); }
    ?>
    <label class="mut">游戏
      <select name="prov" id="scanProv" style="font:inherit;padding:6px 8px;border:1px solid var(--l);border-radius:8px;background:var(--s)">
        <?php foreach ($scanG as $pk => $pl): ?>
        <option value="<?= htmlspecialchars($pk) ?>"><?= htmlspecialchars($pl) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button>① 生成二维码</button>
    <span class="mut" style="font-size:11.5px">服务器会在后台开浏览器打开 QQ 授权页并截图二维码（约 10 秒）</span>
  </form>

  <div class="qqbox" id="qqBox" style="display:none">
    <div id="qrWrap"><span class="mut" style="font-size:12px">生成中…</span></div>
    <div>
      <ol class="steps">
        <li>打开手机 QQ → 扫左边的二维码</li>
        <li>手机上点「确认登录」</li>
        <li>本页会自动检测；成功后凭据自动保存</li>
      </ol>
      <div id="qrState" class="mut">正在生成二维码…</div>
      <div class="row">
        <button type="button" class="gray" id="btnAgain">重新生成</button>
        <button type="button" class="gray" id="btnStop">停止并释放浏览器</button>
      </div>
    </div>
  </div>
<script>
  (function(){
    var box  = document.getElementById('qqBox');
    var wrap = document.getElementById('qrWrap');
    var st   = document.getElementById('qrState');
    var form = document.getElementById('qqForm');
    var again= document.getElementById('btnAgain');
    var stopB= document.getElementById('btnStop');
    var SECRET = '<?= htmlspecialchars(urlencode(get_secret())) ?>';
    var timer = null, done = false, lastImg = '';
    function SEL(){ var e = document.getElementById('scanProv'); return e ? e.value : 'wzry'; }

    function say(t, c){ st.textContent = t; st.className = c || 'mut'; }
    function showBox(){ box.style.display = 'flex'; }
    function imgOrCreate(){
      var im = wrap.querySelector('img');
      if (!im) {
        wrap.innerHTML = '';
        im = new Image(); im.alt = 'QQ 扫码登录';
        im.style.width = '176px'; im.style.height = '175px';
        wrap.appendChild(im);
      }
      return im;
    }
    /* ⚠ 一定先看 content-type 再 parse：服务端若返回 HTML（比如 form 整页响应、或 PHP 报错页），
       直接 r.json() 会抛 "Unexpected token '<'" 并让整个轮询链断掉。 */
    function post(body){
      return fetch(location.pathname + location.search, {
        method: 'POST', credentials: 'same-origin',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: body
      }).then(function(r){
        var ct = (r.headers.get('content-type') || '');
        if (ct.indexOf('json') < 0){ return {state:'html', msg:'服务端返回了非 JSON（HTTP ' + r.status + '）'}; }
        return r.json().catch(function(){ return {state:'parse_error', msg:'JSON 解析失败'}; });
      });
    }

    /* ⚠ 不要用普通表单提交：浏览器会整页 POST 跳走，轮询随页面销毁，
       二维码永远显示不出来（上一轮的 bug）。 */
    var baseSeq = null;          /* 进页面/开始时的 seq 基线，只有增大才算本次新成功 */
    function stopPoll(){ if (timer) { clearInterval(timer); timer = null; } }

    function refresh(){
      if (done) return;
      return post('a=qqstatus').then(function(j){
        var s = j.state || 'none';
        if (j.img){
          showBox();
          var im = imgOrCreate();
          if (j.img !== lastImg){ im.src = 'data:image/png;base64,' + j.img; lastImg = j.img; }
          var left = (j.ttl || 300) - (j.qr_age || 0);
          if (left > 0){
            say('✅ 二维码有效（剩余 ' + Math.floor(left/60) + ' 分 ' + (left%60) + ' 秒）— 用手机 QQ 扫码', 'on');
          } else {
            say('⚠ 二维码已过期，请点「重新生成」', 'stale');
          }
          return;
        }
        if (s === 'starting'){ showBox(); say('⏳ 正在打开浏览器…'); return; }
        if (s === 'scanned'){ showBox(); say('👀 已扫码，请在手机 QQ 上点「确认登录」', 'stale'); return; }
        if (s === 'authorized'){ showBox(); say('✅ 已拿到授权码，正在换取凭据…', 'on'); return; }
        if (s === 'ysdk_ok'){
          var sq = (typeof j.seq === 'number') ? j.seq : -1;
          if (baseSeq === null) { baseSeq = sq; }
          if (sq > baseSeq) {
            /* 真的是这一次登录成功 → 才重载一次 */
            done = true; stopPoll();
            say('✅ ' + (j.msg||'登录成功') + '，正在刷新…', 'on');
            setTimeout(function(){ location.href = location.pathname + location.search; }, 1500);
          } else {
            /* 历史残留状态：只报告，绝不重载，并停止轮询（省 CPU） */
            done = true; stopPoll();
            say('ℹ️ 上次登录已完成（' + (j.at ? j.at + ' · ' : '') + (j.msg||'') + '）—— 需要重新授权请点「重新生成」', 'on');
          }
          return;
        }
        if (s === 'ysdk_fail'){ done = true; stopPoll(); say('✗ ' + (j.msg||'换票失败'), 'stale'); return; }
        if (s === 'error'){ done = true; stopPoll(); say('✗ ' + (j.msg||'出错'), 'stale'); return; }
        if (s === 'expired'){ say('⚠ ' + (j.msg||'二维码已过期，请重新生成'), 'stale'); return; }
      }).catch(function(){ say('检查异常，继续重试…'); });
    }

    function begin(){
      if (timer) { clearInterval(timer); timer = null; }
      done = false; lastImg = ''; baseSeq = null;
      showBox();
      wrap.innerHTML = '<span class="mut" style="font-size:12px">生成中…</span>';
      say('正在通知守护进程…');
      post('a=qqstart').then(function(){ refresh(); timer = setInterval(refresh, 2000); })
                       .catch(function(){ say('通知失败，稍后重试'); });
    }

    form.addEventListener('submit', function(e){ e.preventDefault(); begin(); });
    again.addEventListener('click', function(e){ e.preventDefault(); begin(); });
    if (stopB) stopB.addEventListener('click', function(e){
      e.preventDefault();
      post('a=qqstop').then(function(){ say('已停止，浏览器已释放', 'stale'); });
    });

    /* 打开页面就查一次：如果守护进程里还有会话/二维码，直接显示并继续轮询 */
    refresh().then(function(){
      if (!timer && !done) { timer = setInterval(refresh, 2000); }
    });
  })();
</script>
</div>

<div class="sec">
  <h2>🎯 三角洲行动 <span class="pill">走第三方中转 df-api</span></h2>
  <p class="sub" style="margin:0 0 8px">
    三角洲没有可直连的官方接口，开源实现全部使用第三方中转服务。
    需要在 <b>df.shallow.ink</b> 的「API 管理页」拿到 <b>API Token</b>，
    并在该服务里登录三角洲账号后得到 <b>frameworkToken</b>，两者填齐才会抓取。<br>
    <span class="mut">当前：<?= htmlspecialchars($dfState) ?></span>
  </p>
  <form method="post">
    <input type="hidden" name="a" value="savedf">
    <div class="row">
      <label class="mut">API Token <input type="password" name="df_token" placeholder="从 df.shallow.ink 获取" style="width:230px" autocomplete="new-password"></label>
      <label class="mut">frameworkToken <input type="password" name="framework_token" placeholder="该服务内登录后得到" style="width:230px" autocomplete="new-password"></label>
      <label><input type="checkbox" name="df_enabled" value="1" <?= !empty($prov['providers']['sjz']['enabled']) ? 'checked' : '' ?>> 启用</label>
      <button>保存</button>
    </div>
  </form>
  <p class="mut" style="font-size:11.5px;margin-top:8px">🔒 填了也不会自动抓：需两者齐全且勾选「启用」。缺任一项时面板会显示「未连接」，不会谎报离线。</p>
</div>

<div class="sec">
  <h2>✍️ 手动填凭据（兜底）</h2>
  <form method="post">
    <input type="hidden" name="a" value="saveprov">
    <input type="hidden" name="prov" value="<?= htmlspecialchars(array_key_first($scanG ?? array('wzry' => 1))) ?>" id="saveProvKey">
    <div class="row">
      <label class="mut">token <input type="password" name="token" placeholder="<?= $tk === '' ? '粘贴营地 token' : '已存，留空不改' ?>" style="width:240px" autocomplete="new-password"></label>
      <label class="mut">userId <input type="text" name="userid" value="<?= htmlspecialchars((string) ($wzry['userid'] ?? '')) ?>" style="width:130px"></label>
      <label class="mut">QQ openID <input type="text" name="qq_openid" value="<?= htmlspecialchars((string) ($wzry['qq_openid'] ?? '')) ?>" style="width:180px"></label>
      <label><input type="checkbox" name="enabled" value="1" <?= !empty($wzry['enabled']) ? 'checked' : '' ?>> 启用</label>
      <button>保存</button>
    </div>
  </form>
</div>
</div></body></html>