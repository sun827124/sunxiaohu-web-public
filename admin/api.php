<?php
/**
 * 后台 · 接口总览（API 目录）
 *
 * 自动扫描 api/*.php 与 admin/*.php 的头部注释块，解析出端点、方法、鉴权要求，
 * 因此文档与代码同源，不会过期。同时展示每个接口的实时健康状态。
 *
 * ⚠ 本页面仅管理员可见：接口清单对攻击者是「藏宝图」，不对外公开。
 */
require __DIR__ . '/page_head.php';

$ROOT = dirname(__DIR__);

/** 取文件头部 /** ... *\/ 注释块 */
function head_doc($path) {
    /* ⚠ 正则在字节模式下按「字节」匹配：0x85（NEL）被 /\R/ 当成换行，
       而中文 UTF-8 里「仅 闭 内 宇…」这类字的第三字节正是 0x85，
       于是整行从汉字中间被切断 → 产出非法 UTF-8 → 页面显示 U+FFFD 乱码。
       加 /u 让它按 UTF-8 码点匹配即可。实测复现见 default-workspace/fix/prove_rsplit.sh。
       读取也不再限长 8K：注释块被截断时找不到收尾符号，卡片会误报「未声明端点」。 */
    $s = (string) @file_get_contents($path);
    if (!preg_match('#/\*\*(.*?)\*/#su', $s, $m)
        && !preg_match('#/\*\*(.*?)\*/#s', $s, $m)) { return array(); }   /* 兜底：极端情况退字节模式 */
    $lines = preg_split('/\R/u', trim($m[1]));
    $out = array();
    foreach ($lines as $l) {
        $l = preg_replace('/^[ \t]*\*[ \t]?/', '', $l);   /* 只用 ASCII 空白，避开 \s 在字节模式吃 0x85/0xA0 */
        $out[] = rtrim($l);
    }
    return $out;
}

/** 兜底：万一源文件本身混进非法字节，也绝不把它送进 HTML（用 //IGNORE 剔除而非替换成 ?） */
function u8($s) {
    $s = (string) $s;
    if (function_exists('mb_check_encoding') && mb_check_encoding($s, 'UTF-8')) { return $s; }
    if (function_exists('iconv')) {
        $f = @iconv('UTF-8', 'UTF-8//IGNORE', $s);
        if ($f !== false) { return $f; }
    }
    return preg_replace('/[^\x09\x0A\x0D\x20-\x7E\xC2-\xF4]/s', '', $s);
}

/** 统一输出转义：先清洗编码，再转义（ENT_SUBSTITUTE 保证绝不产生裸非法字节） */
function esc($s) {
    return htmlspecialchars(u8($s), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** 从注释行里解析端点：识别 GET/POST/PUT/DELETE/HEAD 开头或含 /api/ 路径的行 */
function parse_endpoints($doc) {
    $eps = array();
    $title = '';
    foreach ($doc as $i => $l) {
        if ($title === '' && $l !== '' && !preg_match('/^(GET|POST|PUT|DELETE|HEAD|@\w|https?:|\/\w)/', $l)
            && !preg_match('/^[\s\-*]/', $doc[max(0, $i - 1)] === '' ? $l : 'x')) {
            if (preg_match('/[\x{4e00}-\x{9fa5}A-Za-z]/u', $l) && mb_strlen($l) < 60 && strpos($l, 'API') !== false
                || ($i === 0 && $l !== '')) { $title = $l; }
        }
        if (preg_match('/^(GET|POST|PUT|DELETE|HEAD|PATCH)\s+(\S+)(.*)$/iu', $l, $m)) {
            /* ⚠ 同样要 /u：字符类里写了 – — ： 这些全角标点，字节模式下它们的续字节
               （0x80/0x93/0x94/0xBC/0x9A）会误命中任意汉字的续字节，把中文「吃掉」几个字节。 */
            $desc = preg_replace('/^\s*[-–—:：]\s*/u', '', $m[3]);
            $eps[] = array('method' => strtoupper($m[2] === '' ? 'GET' : $m[1]), 'path' => $m[2], 'desc' => $desc);
        } elseif (preg_match('/^(GET|POST)\s*\/(api|admin)/i', $l)) {
            $eps[] = array('method' => 'MIX', 'path' => '', 'desc' => $l);
        } elseif (preg_match('/^\s*[-•]\s*(.+)$/u', $l, $m) && preg_match('/action|POST|GET|需|鉴权|secret/i', $m[1])) {
            $eps[] = array('method' => 'NOTE', 'path' => '', 'desc' => $m[1]);
        }
    }
    return array($title, $eps);
}

/** 判断鉴权级别（读源码找 is_admin / admin_authed / 令牌） */
function auth_level($path) {
    $s = (string) @file_get_contents($path);
    $has_cookie = strpos($s, 'admin_authed()') !== false;
    $has_secret = strpos($s, 'is_admin()') !== false || strpos($s, 'ADMIN_SECRET') !== false;
    $has_token  = stripos($s, 'hash_equals') !== false && (stripos($s, 'token') !== false || stripos($s, 'HP_TOKEN') !== false);
    if ($has_cookie && strpos($s, "Location: index.php") !== false) return 'admin_page';
    if ($has_cookie || $has_secret) return $has_token ? 'admin_or_token' : 'admin';
    if ($has_token) return 'token';
    return 'public';
}

$AUTH_CN = array(
    'public'          => array('公开',     '#15803d', '#f0fdf4', '任何人可访问（只读或提交，无敏感数据）'),
    'admin'           => array('需密钥',   '#b45309', '#fffbeb', '需后台登录 Cookie 或 ?secret=密钥'),
    'admin_or_token'  => array('密钥/内部', '#92400e', '#fef3c7', '管理操作需密钥；内部令牌校验的部分由系统调用'),
    'admin_page'      => array('需登录页', '#3730a3', '#eef2ff', '整个页面需后台登录，未登录跳登录页'),
    'token'           => array('内部令牌', '#155e75', '#ecfeff', '需服务端下发的内部令牌，外部无法直接调用'),
    'lib'             => array('内部库',   '#6b7280', '#f3f4f6', '不对外提供 HTTP 端点，被其它接口 require'),
);

/* ---------- 扫描 api/ ---------- */
$apis = array();
$API_SKIP = array('bootstrap.php', 'file_store.php');   /* 公共前言 / 内部库，不是端点 */
foreach ((array) glob($ROOT . '/api/*.php') as $f) {
    $name = basename($f);
    if (in_array($name, $API_SKIP, true)) { continue; }
    $doc = head_doc($f);
    list($title, $eps) = parse_endpoints($doc);
    $auth = auth_level($f);
    /* 纯函数库：没有任何路由分支（不判断 REQUEST_METHOD 也不 json_out） */
    $src = (string) file_get_contents($f);
    if (strpos($src, 'json_out(') === false && strpos($src, 'http_response_code') === false
        && strpos($src, '$_SERVER[\'REQUEST_METHOD\']') === false && strpos($src, '$_GET') === false) {
        $auth = 'lib';
    }
    $apis[] = array('file' => $name, 'path' => '/api/' . $name, 'title' => $title,
                    'eps' => $eps, 'auth' => $auth, 'size' => filesize($f), 'mtime' => filemtime($f));
}
/* 内部库排最后，其余按名字 */
usort($apis, function ($a, $b) use ($AUTH_CN) {
    $la = ($a['auth'] === 'lib') ? 9 : 0;
    $lb = ($b['auth'] === 'lib') ? 9 : 0;
    return $la === $lb ? strcmp($a['file'], $b['file']) : $la - $lb;
});

/* ---------- 扫描 admin/ ---------- */
$pages = array();
$ADM_SKIP = array('nav.php', 'rt.php', 'tfa.php', 'page_head.php', '_adm_data.php', 'adm_head.php', 'adm_style.php');
foreach ((array) glob($ROOT . '/admin/*.php') as $f) {
    if (in_array(basename($f), $ADM_SKIP, true)) { continue; }
    $pages[] = array('file' => basename($f), 'path' => '/admin/' . basename($f),
                     'auth' => auth_level($f), 'mtime' => filemtime($f));
}

/* ---------- 实时健康探测（本机 curl，不带密钥，只看是否可达/是否守住鉴权） ---------- */
function probe($url) {
    $ch = curl_init($GLOBALS['PROBE_BASE'] . $url);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_NOBODY => false, CURLOPT_CUSTOMREQUEST => 'GET'));
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ms = (int) round(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
    curl_close($ch);
    return array('code' => $code, 'ms' => $ms, 'len' => strlen((string) $body));
}
$GLOBALS['PROBE_BASE'] = 'https://sunxiaohu.top';
$probes = array();
foreach ($apis as $a) {
    if ($a['auth'] === 'lib') { $probes[$a['path']] = array('skip' => true); continue; }
    $probes[$a['path']] = probe($a['path']);
    usleep(120000);   /* 别把自己打爆 */
}
$stat = array('total_visits' => 0, 'comments' => 0, 'games' => 0, 'imgs' => 0, 'fs' => 0, 'music' => 0, 'pool' => 0, 'req' => 0, 'hp' => 0);
$cfg = db_config();
$m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if (!$m->connect_errno) {
    $m->set_charset('utf8mb4');
    $one = function ($sql) use ($m) { $r = @$m->query($sql); return ($r && ($x = $r->fetch_row())) ? (int) $x[0] : 0; };
    $stat['total_visits'] = $one("SELECT COUNT(*) FROM mn_visits");
    $stat['comments'] = $one("SELECT COUNT(*) FROM mn_comments");
    $stat['games'] = $one("SELECT COUNT(*) FROM mn_games");
    $stat['pool'] = $one("SELECT COUNT(*) FROM mn_link_pool WHERE used=0");
    $stat['req'] = $one("SELECT COUNT(*) FROM mn_friend_req");
    $stat['hp'] = (int) @line_count($ROOT . '/private/hp_hits.jsonl');
}
function line_count($f) { if (!is_readable($f)) return 0; $c = 0; $h = @fopen($f, 'r'); if ($h) { while (!feof($h)) { $c += substr_count((string) fgets($h), "\n"); } fclose($h); } return max(0, $c - 1); }
$cnt = function ($p) { if (!is_readable($p)) return 0; $j = json_decode((string) @file_get_contents($p), true); return is_array($j) ? count($j) : 0; };
$stat['imgs'] = $cnt($ROOT . '/private/img_index.json');
$stat['fs'] = $cnt($ROOT . '/private/fs_index.json');
$mu = json_decode((string) @file_get_contents($ROOT . '/private/music_index.json'), true);
$stat['music'] = is_array($mu) && isset($mu['list']) ? count($mu['list']) : 0;
?>
<?php require_once __DIR__ . '/adm_head.php'; adm_head('接口总览 · 数字名片后台', '
.legend{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:12px;font-size:11.5px}
.lg{display:inline-flex;align-items:center;gap:5px;padding:2px 9px;border-radius:99px;border:1px solid currentColor}
.api{border:1px solid var(--l);border-radius:11px;padding:12px 13px;margin-bottom:9px;background:var(--s)}
.api .hd{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.api code.p{font-size:13px;font-weight:700;color:var(--ink)}
.api .ti{font-size:12.5px;color:var(--m);margin:3px 0 0}
.ep{margin:8px 0 0;padding:0;list-style:none;font-size:12.5px}
.ep li{display:grid;grid-template-columns:58px 1fr;gap:8px;padding:4px 0;border-top:1px dashed var(--l)}
.ep li:first-child{border-top:0}
.m{font-weight:700;font-size:10.5px;padding:1px 6px;border-radius:5px;text-align:center;height:19px;line-height:17px;justify-self:start}
.m.GET{background:#e9f7ef;color:#0a7d3b}.m.POST{background:#eef2ff;color:#3730a3}
.m.PUT{background:var(--s)7ed;color:#9a3412}.m.DELETE{background:#fef2f2;color:#b91c1c}
.m.MIX,.m.NOTE{background:var(--s2);color:var(--m)}
.ep .u{font-family:ui-monospace,Consolas,monospace;font-size:11.5px;color:#3730a3;word-break:break-all}
.ep .d{color:var(--m);font-size:11.5px;margin-top:1px}
.hc{margin-left:auto;font-size:11px;font-variant-numeric:tabular-nums;white-space:nowrap}
.hc.ok{color:#15803d}.hc.warn{color:#b45309}.hc.bad{color:#b91c1c}.hc.skip{color:var(--m)}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(120px,1fr));gap:9px;margin-bottom:4px}
.st{border:1px solid var(--l);border-radius:9px;padding:8px 10px}
.st b{display:block;font-size:18px;font-variant-numeric:tabular-nums}
.st span{font-size:11px;color:var(--m)}
.pgs{display:flex;flex-wrap:wrap;gap:7px}
.pg{display:inline-flex;gap:6px;align-items:center;padding:5px 11px;border-radius:99px;border:1px solid var(--l);text-decoration:none;color:var(--ink);font-size:12.5px;background:var(--s)}
.pg:hover{border-color:var(--b)}
.note{background:var(--s)beb;border:1px solid #fde68a;color:#92400e;padding:10px 12px;border-radius:9px;font-size:12.5px;line-height:1.65;margin-bottom:12px}
code.inl{background:var(--s2);padding:1px 5px;border-radius:4px;font-size:11.5px}
'); ?><p><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'api'; include __DIR__ . '/nav.php'; ?>
<h1>🔌 接口总览</h1>
<p class="sub">共 <b><?= count($apis) ?></b> 个后端接口 · <b><?= count($pages) ?></b> 个后台页面。
清单由脚本<b>实时扫描代码注释生成</b>，与代码同源不会过期；健康状态是刚才逐个请求探测的真实结果。</p>

<div class="note">🔒 本页<b>仅管理员可见</b>（未登录会跳登录页）。接口清单对扫描器是"藏宝图"，所以刻意不对外公开——
蜜罐已经抓到过真实扫描源，这类信息越少暴露越好。</div>

<div class="sec">
  <h2>📊 数据现状</h2>
  <div class="stats">
    <div class="st"><b><?= (int) $stat['total_visits'] ?></b><span>访客记录</span></div>
    <div class="st"><b><?= (int) $stat['comments'] ?></b><span>留言</span></div>
    <div class="st"><b><?= (int) $stat['games'] ?></b><span>游戏条目</span></div>
    <div class="st"><b><?= (int) $stat['imgs'] ?></b><span>图床图片</span></div>
    <div class="st"><b><?= (int) $stat['fs'] ?></b><span>闪送文件</span></div>
    <div class="st"><b><?= (int) $stat['music'] ?></b><span>音乐</span></div>
    <div class="st"><b><?= (int) $stat['pool'] ?></b><span>光遇链接库存</span></div>
    <div class="st"><b><?= (int) $stat['req'] ?></b><span>加好友申请</span></div>
    <div class="st"><b><?= (int) $stat['hp'] ?></b><span>蜜罐命中</span></div>
  </div>
</div>

<div class="sec">
  <h2>🔑 鉴权说明</h2>
  <div class="legend">
  <?php foreach ($AUTH_CN as $k => $v): ?>
    <span class="lg" style="color:<?= $v[1] ?>;background:<?= $v[2] ?>"><?= $v[0] ?> · <?= $v[3] ?></span>
  <?php endforeach; ?>
  </div>
  <p class="mut">三种带密钥方式（等价）：<code class="inl">?secret=密钥</code> ·
  <code class="inl">Cookie: mn_admin</code>（登录后自动带）· <code class="inl">X-Admin-Secret</code> 请求头。
  密钥就是后台登录密码，12 小时有效，同 IP 10 分钟内错 5 次锁 10 分钟。</p>
</div>

<div class="sec">
  <h2>🛠 后端接口（api/）</h2>
  <?php foreach ($apis as $a): $au = isset($AUTH_CN[$a['auth']]) ? $AUTH_CN[$a['auth']] : $AUTH_CN['public'];
        $pb = isset($probes[$a['path']]) ? $probes[$a['path']] : array('code' => 0, 'ms' => 0, 'len' => 0); ?>
  <div class="api">
    <div class="hd">
      <code class="p"><?= esc($a['path']) ?></code>
      <span class="lg" style="color:<?= $au[1] ?>;background:<?= $au[2] ?>"><?= $au[0] ?></span>
      <?php if (isset($pb['skip'])): ?><span class="hc skip">内部库 · 不探测</span>
      <?php else: $cls = ($pb['code'] >= 200 && $pb['code'] < 400) ? 'ok' : (($pb['code'] === 403 || $pb['code'] === 401 || $pb['code'] === 302) ? 'warn' : (($pb['code'] === 0 || $pb['code'] >= 500) ? 'bad' : 'warn')); ?>
      <span class="hc <?= $cls ?>" title="不带密钥访问的预期结果：公开接口应 2xx/4xx 业务响应，受保护接口应 403/302">
        <?= (int) $pb['code'] ?> · <?= (int) $pb['ms'] ?>ms · <?= (int) $pb['len'] ?>B
      </span>
      <?php endif; ?>
    </div>
    <?php if ($a['title'] !== ''): ?><div class="ti"><?= esc($a['title']) ?></div><?php endif; ?>
    <?php if ($a['eps']): ?>
    <ul class="ep">
      <?php foreach ($a['eps'] as $e): ?>
      <li>
        <span class="m <?= esc($e['method']) ?>"><?= esc($e['method']) ?></span>
        <div>
          <?php if ($e['path'] !== ''): ?><div class="u"><?= esc($e['path']) ?></div><?php endif; ?>
          <?php if ($e['desc'] !== ''): ?><div class="d"><?= esc($e['desc']) ?></div><?php endif; ?>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php else: ?>
      <div class="ti" style="margin-top:6px">（该文件头部注释未声明端点格式）</div>
    <?php endif; ?>
    <div class="mut" style="margin-top:6px"><?= number_format($a['size'] / 1024, 1) ?> KB · 最后修改 <?= date('Y-m-d H:i', $a['mtime']) ?></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="sec">
  <h2>📄 后台页面（admin/）</h2>
  <div class="pgs">
  <?php foreach ($pages as $p): $au = isset($AUTH_CN[$p['auth']]) ? $AUTH_CN[$p['auth']] : $AUTH_CN['admin']; ?>
    <a class="pg" href="<?= esc($p['path']) ?>" target="_blank" rel="noopener">
      <?= esc($p['file']) ?>
      <span class="lg" style="color:<?= $au[1] ?>;background:<?= $au[2] ?>;font-size:10.5px"><?= $au[0] ?></span>
    </a>
  <?php endforeach; ?>
  </div>
</div>

<div class="sec">
  <h2>🌐 对外可用的公开端点（可给第三方调用）</h2>
  <ul class="ep">
    <li><span class="m GET">GET</span><div><div class="u">/api/visit.php</div><div class="d">访客统计（总数/今日/近 7 天），无需鉴权</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/api/games.php</div><div class="d">游戏好友列表（公开只读）</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/api/comment.php?limit=20</div><div class="d">留言列表（隐藏项不返回）</div></div></li>
    <li><span class="m POST">POST</span><div><div class="u">/api/comment.php</div><div class="d">提交留言 {nick,text,email?}，同 IP 1 小时 3 条</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/api/analytics.php</div><div class="d">聚合看板数据（无 IP/UA 等隐私字段）</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/api/game_status.json</div><div class="d">游戏在线状态（每 5 分钟刷新）</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/i/&lt;code&gt; · /i/&lt;code&gt;+thumb</div><div class="d">图床直链与缩略图（已剥离 EXIF/GPS）</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/f/&lt;code&gt;</div><div class="d">文件闪送下载页（可带密码/有效期/次数限制）</div></div></li>
    <li><span class="m GET">GET</span><div><div class="u">/api/audio.php?f=…</div><div class="d">名片背景音乐流（支持 Range 拖动）</div></div></li>
    <li><span class="m POST">POST</span><div><div class="u">/api/game_beat.php?t=…&amp;game=…&amp;state=on</div><div class="d">手机自动化心跳上报（带私有令牌）</div></div></li>
  </ul>
  <p class="mut">其余接口均需密钥或内部令牌；<code class="inl">/private/*</code> 已被 nginx 拒绝公网访问（实测 403）。</p>
</div>

<p class="mut" style="text-align:center">生成于 <?= date('Y-m-d H:i:s') ?> · 扫描自 <code class="inl"><?= esc($ROOT) ?></code></p>
</div><script>/* RT-BAR：默认手动 */window.RT_MODE='none';window.RT_SEC_DEFAULT=300;window.RT_NOTE='本页刷新会重新探测全部接口，默认手动';</script>
</body></html>
