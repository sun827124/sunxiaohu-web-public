<?php
/**
 * 文件库 · 在线预览 / 播放页
 *
 * GET /v/<code>      凭链接即可访问（链接本身即凭证，无索引不可枚举）
 * 视频/音频 → 原生 <video>/<audio>，支持拖动（后端 Range 分段）
 * 图片 → 直接展示；PDF → 浏览器内嵌；txt/md/csv/json/log → 读取前 512KB 显示
 * 其它类型 → 只给下载按钮（不预览、不执行）
 *
 * ⚠ 页面是纯展示：用户文件永远从 /d/<code> 取，不嵌入本页面 DOM，
 *   也不解析上传内容；响应带 CSP sandbox，防被当跳板。
 */
require __DIR__ . '/bootstrap.php';

$BASE = dirname(__DIR__);
$DBF  = $BASE . '/private/file_index.json';
$DIR  = '/home/files';

$code = isset($_GET['code']) ? preg_replace('/[^a-z0-9-]/', '', (string) $_GET['code']) : '';
$idx = is_readable($DBF) ? (json_decode((string) @file_get_contents($DBF), true) ?: array()) : array();
if ($code === '' || !isset($idx[$code])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><meta charset="utf-8"><title>文件不存在</title>'
       . '<div style="font:15px/2 -apple-system,sans-serif;color:#8a877e;text-align:center;padding:70px 20px">'
       . '<div style="font-size:40px">🗂️</div>链接失效或文件已删除</div>';
    exit;
}
$it = $idx[$code];
$pvIt = isset($it['pv']) ? (string) $it['pv'] : 'pub';
/* fail-closed：只认 pub/link，其余（含空串）一律按 hide 处理。
   与 api/file.php 的 f_gate 保持同一判定，否则会出现
   "预览页能打开、下载直链也能下"的旁路（2026-11-29 修）。 */
if ($pvIt === '') { $pvIt = 'hide'; }

/* 令牌：hide 文件带对 ?k=<tk> 就放行（2026-12-02 号主要求）。
   判定顺序与 api/file.php 的 f_gate 完全一致，避免两条路不一致被当旁路。 */
$tkIn = '';
foreach (array('k', 'token') as $k) {
    if (isset($_GET[$k])) { $tkIn = (string) $_GET[$k]; break; }
}
if ($tkIn === '' && isset($_SERVER['HTTP_X_FILE_TOKEN'])) { $tkIn = (string) $_SERVER['HTTP_X_FILE_TOKEN']; }
$tkIn = preg_replace('/[^a-f0-9]/', '', strtolower($tkIn));
$tkOk = ($tkIn !== ''
         && isset($it['tk']) && (string) $it['tk'] !== ''
         && hash_equals((string) $it['tk'], $tkIn));

if ($pvIt !== 'pub' && $pvIt !== 'link' && !$tkOk) {
    if (!function_exists('admin_authed')) { require_once __DIR__ . '/bootstrap.php'; }
    if (!(function_exists('admin_authed') && admin_authed())) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo '<!doctype html><meta charset="utf-8"><title>需要登录</title>'
           . '<div style="font:15px/2 -apple-system,sans-serif;color:#8a877e;text-align:center;padding:70px 20px">'
           . '<div style="font-size:40px">🔒</div>该文件仅号主可见</div>';
        exit;
    }
}
$ext  = isset($it['e']) ? preg_replace('/[^a-z0-9-]/', '', strtolower($it['e'])) : 'bin';
$size = (int) (isset($it['s']) ? $it['s'] : 0);
$name = isset($it['n']) && $it['n'] !== '' ? $it['n'] : ($code . '.' . $ext);
/* 页面内所有自引用链接都带上令牌，否则点"下载"又会 404 */
$tkQ = ($tkOk ? ('?k=' . $tkIn) : '');
$url  = '/d/' . $code . $tkQ;
$dl   = '/d/' . $code . ($tkQ === '' ? '?d=1' : '?k=' . $tkIn . '&d=1');

/* 分类（与 file.php 白名单一致） */
$INLINE = array('jpg','jpeg','png','webp','gif','bmp','avif','tif','tiff','mp4','m4v','mov','webm','mkv',
    'avi','mpg','mpeg','3gp','ts','mp3','m4a','aac','ogg','oga','opus','flac','wav','aiff','pdf',
    'txt','md','csv','log','json','nfo');
$VIDEO = array('mp4','m4v','mov','webm','mkv','avi','mpg','mpeg','3gp','ts');
$AUDIO = array('mp3','m4a','aac','ogg','oga','opus','flac','wav','aiff');
$IMG   = array('jpg','jpeg','png','webp','gif','bmp','avif','tif','tiff');
$TEXT  = array('txt','md','csv','log','json','nfo');
$MD    = array('md','markdown','mdown');   /* 走 Markdown 渲染，而不是 <pre> 原样输出 */
$inset = in_array($ext, $INLINE, true);
$isV = in_array($ext, $VIDEO, true); $isA = in_array($ext, $AUDIO, true);
$isI = in_array($ext, $IMG, true);   $isT = in_array($ext, $TEXT, true);
$isM = in_array($ext, $MD, true);
/* md 用独立 mode：渲染成 HTML（前端 markdown-it + DOMPurify），
   其余文本仍走 <pre> 原样显示。 */
$mode = $isV ? 'video' : ($isA ? 'audio' : ($isI ? 'image'
      : ($ext === 'pdf' ? 'pdf' : ($isM ? 'md' : ($isT ? 'text' : 'download')))));

/* 文本预览：最多 512KB，且只做转义，绝不当 HTML 解析 */
$text_body = null; $text_note = '';
if ($mode === 'text' || $mode === 'md') {
    $p = $DIR . '/' . $code . '.' . $ext;
    if (is_readable($p)) {
        $fp = @fopen($p, 'rb');
        if ($fp) {
            $text_body = (string) fread($fp, 524288);
            if (!feof($fp)) { $text_note = '（仅预览前 512KB，完整内容请下载）'; }
            fclose($fp);
        }
        if (function_exists('mb_check_encoding') && !mb_check_encoding((string) $text_body, 'UTF-8')) {
            if (function_exists('mb_convert_encoding')) {
                $text_body = (string) @mb_convert_encoding((string) $text_body, 'UTF-8', 'GB18030,UTF-8');
                $text_note = ($text_note === '' ? '' : $text_note . ' ') . '（检测到非 UTF-8 编码，已按 GB18030 转换）';
            }
        }
    }
}

function hs($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hsize($b) { $u = array('B','KB','MB','GB','TB'); $i = 0; $b = (float) max(0, $b);
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; } return round($b, $i ? 2 : 0) . ' ' . $u[$i]; }
$icon = $isV ? '🎬' : ($isA ? '🎵' : ($isI ? '🖼️' : ($ext === 'pdf' ? '📕' : ($isT ? '📄' : '📦'))));

/* Markdown 预览：把原文塞进 <script type="text/plain">（不走 HTML 解析、不会被注入），
   由前端 markdown-it 渲染 + DOMPurify 消毒后写入 #mdBox。
   ⚠ 原文里若出现 </script 会提前闭合，必须转义成 <\/script。 */
$md_source = '';
if ($mode === 'md') {
    /* META 标记是给 sync-handover.py 定位文件头用的 HTML 注释，
       渲染出来会在正文里显示成一串尖括号（2026-12-02 实测截图可见），
       所以只在预览时剥掉，文件本身原样保留。 */
    $raw_md = (string) $text_body;
    $raw_md = preg_replace('/^[ \t]*<!--[ \t]*META:(BEGIN|END)[ \t]*-->[ \t]*\r?\n?/mi', '', $raw_md);
    $md_source = str_replace('</', '<\\/', $raw_md);
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
?>
<!doctype html>
<html lang="zh-CN"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= hs($name) ?> · 文件库</title>
<style>
:root{--bg:#faf9f5;--s:#fff;--l:#e5e3da;--ink:#26251f;--m:#8a877e;--b:#12a150;--bd:#0a7d3b}
*{box-sizing:border-box}
body{font-family:-apple-system,"Segoe UI","Microsoft YaHei",sans-serif;background:var(--bg);color:var(--ink);margin:0;padding:16px 12px 48px;font-size:14px}
.wrap{max-width:1000px;margin:0 auto}
h1{font-size:16px;margin:0 0 2px;word-break:break-all}
.sub{color:var(--m);font-size:12px;margin:0 0 14px;line-height:1.7}
.card{background:var(--s);border:1px solid var(--l);border-radius:12px;padding:12px;overflow:hidden}
video{width:100%;max-height:70vh;display:block;background:#000;border-radius:8px}
audio{width:100%}
img.big{max-width:100%;display:block;margin:0 auto;border-radius:8px;background:#f0eee6}
iframe{width:100%;height:78vh;border:0;border-radius:8px;background:#fff}
pre{margin:0;max-height:72vh;overflow:auto;background:#fffdf7;border:1px solid var(--l);border-radius:8px;
 padding:12px;font:12px/1.65 ui-monospace,Consolas,monospace;white-space:pre-wrap;word-break:break-all}
.row{display:flex;gap:9px;flex-wrap:wrap;align-items:center;margin-top:12px}
a.btn{display:inline-flex;align-items:center;gap:6px;text-decoration:none;font-size:13px;padding:9px 15px;border-radius:9px;
 background:var(--b);color:#fff;font-weight:600;border:1px solid var(--b)}
a.btn.gray{background:#f3f1ea;color:var(--ink);border-color:var(--l);font-weight:400}
.badge{display:inline-block;font-size:11px;padding:2px 9px;border-radius:99px;background:var(--b50,#e9f7ef);color:var(--bd);border:1px solid var(--l)}
.big-ic{font-size:52px;text-align:center;padding:26px 0 8px}
.note{background:#fffbeb;border:1px solid #fde68a;color:#92400e;padding:10px 12px;border-radius:9px;font-size:12.5px;line-height:1.7;margin-top:12px}
code.inl{background:#f3f1ea;padding:1px 6px;border-radius:4px;font-size:11.5px;word-break:break-all}
.mut{color:var(--m)}
/* ---- Markdown 渲染区（2026-12-02 加）---- */
#mdBox{line-height:1.78;word-wrap:break-word;font-size:14.5px}
#mdBox>:first-child{margin-top:0}
#mdBox h1,#mdBox h2,#mdBox h3,#mdBox h4{line-height:1.35;margin:1.5em 0 .6em;font-weight:700}
#mdBox h1{font-size:1.72em;padding-bottom:.3em;border-bottom:1px solid var(--l)}
#mdBox h2{font-size:1.4em;padding-bottom:.28em;border-bottom:1px solid var(--l)}
#mdBox h3{font-size:1.16em}
#mdBox h4{font-size:1.02em}
#mdBox p{margin:.7em 0}
#mdBox a{color:var(--bd);text-decoration:none;border-bottom:1px solid rgba(10,125,59,.3)}
#mdBox a:hover{border-bottom-color:var(--bd)}
#mdBox ul,#mdBox ol{margin:.7em 0;padding-left:1.7em}
#mdBox ul{list-style:disc}
#mdBox ul ul{list-style:circle}
#mdBox ol{list-style:decimal}
#mdBox li{margin:.28em 0}
#mdBox blockquote{margin:.9em 0;padding:.55em 0 .55em 1em;border-left:4px solid var(--l);
 background:#fbfaf6;color:#5c5a52;border-radius:0 6px 6px 0}
#mdBox blockquote>:first-child{margin-top:0}
#mdBox blockquote>:last-child{margin-bottom:0}
#mdBox code{background:#f3f1ea;padding:.14em .42em;border-radius:4px;font-size:.88em;
 font-family:ui-monospace,Consolas,monospace;word-break:break-word}
#mdBox pre{background:#2b2a26;color:#e8e6df;padding:13px 15px;border-radius:9px;overflow:auto;
 border:0;font:12.5px/1.62 ui-monospace,Consolas,monospace;margin:.9em 0;max-height:none;white-space:pre}
#mdBox pre code{background:none;padding:0;color:inherit;font-size:inherit}
#mdBox table{border-collapse:collapse;width:100%;margin:1em 0;font-size:13.5px;display:block;overflow-x:auto}
#mdBox th,#mdBox td{border:1px solid var(--l);padding:7px 11px;text-align:left;vertical-align:top}
#mdBox th{background:#f4f2ea;font-weight:600;white-space:nowrap}
#mdBox tr:nth-child(even) td{background:#fbfaf6}
#mdBox hr{border:0;border-top:1px solid var(--l);margin:1.6em 0}
#mdBox img{max-width:100%;border-radius:8px}
#mdBox strong{font-weight:700}
#mdBox .md-err{padding:14px;border:1px solid #fde68a;background:#fffbeb;border-radius:9px;color:#92400e}
</style></head><body><div class="wrap">
<h1><?= $icon ?> <?= hs($name) ?></h1>
<p class="sub">
  <span class="badge"><?= hs(strtoupper($ext)) ?></span>
  <span class="badge"><?= hsize($size) ?></span>
  <?php if (!empty($it['w']) && !empty($it['h'])): ?><span class="badge"><?= (int) $it['w'] ?>×<?= (int) $it['h'] ?></span><?php endif; ?>
  <?php if (!empty($it['sx'])): ?><span class="badge">已剥离 EXIF/GPS</span><?php endif; ?>
  <span class="mut">上传于 <?= hs(isset($it['at']) ? date('Y-m-d H:i', $it['at']) : '—') ?> · 已访问 <?= (int) (isset($it['v']) ? $it['v'] : 0) ?> 次<?= !empty($it['exp']) ? ' · ' . hs(date('Y-m-d', $it['exp'])) . ' 后自动删除' : '' ?></span>
</p>

<div class="card">
<?php if ($mode === 'video'): ?>
  <video id="mv" src="<?= hs($url) ?>" controls playsinline preload="metadata"></video>
  <p class="mut" id="vhint" style="font-size:11.5px;margin:8px 0 0">可自由拖动进度（服务端按 Range 分段返回，不必等整包）。
  若无法播放：多数浏览器只认 H.264/AAC 的 MP4 与 WebM；MKV/AVI 里的少见编码需要下载后用本地播放器打开。</p>
  <script>document.getElementById('mv').addEventListener('error',function(){
    this.parentNode.innerHTML='<div class="big-ic">⚠️</div><p class="mut" style="text-align:center">浏览器无法解码这个视频（编码不支持或文件损坏），请下载后用本地播放器打开。</p>';
  });</script>
<?php elseif ($mode === 'audio'): ?>
  <div class="big-ic">🎵</div>
  <audio src="<?= hs($url) ?>" controls preload="metadata" style="width:100%"></audio>
<?php elseif ($mode === 'image'): ?>
  <img class="big" src="<?= hs($url) ?>" alt="<?= hs($name) ?>">
<?php elseif ($mode === 'pdf'): ?>
  <iframe src="<?= hs($url) ?>" title="PDF 预览" loading="lazy"></iframe>
<?php elseif ($mode === 'md'): ?>
  <div id="mdBox"><div class="md-err">正在渲染 Markdown…<br><span style="font-size:12px">若一直停在这里，说明渲染脚本没加载（网络或缓存问题）。可直接用下方「下载原文件」。</span></div></div>
  <script type="text/plain" id="mdSrc"><?= $md_source ?></script>
  <script src="/js/vendor/markdown-it.min.js"></script>
  <script src="/js/vendor/purify.min.js"></script>
  <script>
  (function(){
    var src = document.getElementById('mdSrc');
    var box = document.getElementById('mdBox');
    var raw = src ? src.textContent : '';
    function fail(msg){
      box.innerHTML = '';
      var d = document.createElement('div');
      d.className = 'md-err';
      d.textContent = msg;
      box.appendChild(d);
    }
    try{
      if (typeof window.markdownit !== 'function') { return fail('markdown 渲染库没加载，请点下方「下载原文件」查看。'); }
      var md = window.markdownit({ html:false, linkify:true, breaks:false, typographer:false });
      var html = md.render(raw);
      if (window.DOMPurify && DOMPurify.sanitize) { html = DOMPurify.sanitize(html, {ADD_ATTR:['target']}); }
      box.innerHTML = html;
      /* 外链新窗口打开 */
      var as = box.querySelectorAll('a[href^="http"]');
      for (var i=0;i<as.length;i++){ as[i].setAttribute('target','_blank'); as[i].setAttribute('rel','noopener noreferrer'); }
    }catch(e){
      fail('渲染失败：' + (e && e.message ? e.message : e) + '。请点下方「下载原文件」。');
    }
  })();
  </script>
  <?php if ($text_note !== ''): ?><p class="mut" style="font-size:11.5px;margin:8px 0 0"><?= hs($text_note) ?></p><?php endif; ?>
<?php elseif ($mode === 'text'): ?>
  <pre><?= hs($text_body) ?></pre>
  <?php if ($text_note !== ''): ?><p class="mut" style="font-size:11.5px;margin:8px 0 0"><?= hs($text_note) ?></p><?php endif; ?>
<?php else: ?>
  <div class="big-ic">📦</div>
  <p class="mut" style="text-align:center">这种格式（<?= hs(strtoupper($ext)) ?>）浏览器不能直接预览，下载到本地打开即可。<br>
  <span style="font-size:11.5px">为安全起见，可执行文件与网页文件只提供下载，本站不会解析或运行它们。</span></p>
<?php endif; ?>
</div>

<div class="row">
  <a class="btn" href="<?= hs($dl) ?>">⬇ 下载原文件</a>
  <?php if ($mode !== 'download'): ?><a class="btn gray" href="<?= hs($url) ?>" target="_blank" rel="noopener">直接打开源文件</a><?php endif; ?>
  <button class="btn gray" id="cp" style="font:inherit;cursor:pointer">📋 复制分享链接</button>
</div>
<p class="sub" style="margin-top:10px">分享链接：<code class="inl">https://sunxiaohu.top/v/<?= hs($code . $tkQ) ?></code></p>

<?php if ($tkOk): ?>
<div class="note">🔑 这份文件是「仅自己可见」，你是<b>凭链接里的令牌</b>看到的。
这个链接本身就是钥匙 —— 转发给谁谁就能看，别贴到公开的地方。要作废，去后台点「换令牌」。</div>
<?php elseif ($mode !== 'download'): ?>
<div class="note">🔒 这个链接就是唯一的凭证 —— 没收到链接的人猜不到编号（8 位随机、不含易混字符），
文件也存在站点目录之外，nginx 不直出，任何访问都要经过鉴权代码；删除后链接立即失效。</div>
<?php endif; ?>
</div>
<script>
(function(){
var b=document.getElementById('cp');
if(b){b.addEventListener('click',function(){
  var t=location.origin+'/v/<?= hs($code . $tkQ) ?>';
  var go=function(ok){b.textContent=ok?'✓ 已复制':'复制失败，请手动选取';setTimeout(function(){b.textContent='📋 复制分享链接';},1800);};
  if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(function(){go(true);},function(){go(false);});}
  else{var ta=document.createElement('textarea');ta.value=t;document.body.appendChild(ta);ta.select();var ok=false;try{ok=document.execCommand('copy');}catch(e){}ta.remove();go(ok);}
});}
})();
</script>
</body></html>
