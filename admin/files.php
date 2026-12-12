<?php
/**
 * 后台 · 图床 · 文件库（2026-11-01 合并为一个页面）
 *
 * 「图床」与「文件库」现在是同一套东西：什么文件都能存 —— 图片 / 视频 / 音频 / 文档 /
 * 压缩包 / 安装包；视频音频有在线播放页（服务端 Range 分段，能拖动进度），图片/PDF/文本可在线预览。
 * 存储：/home/files（60G 数据盘，站点目录外，nginx 不直出）；索引 private/file_index.json
 *
 * 老链接不受影响：/i/<code>（老图床）与 /d/<code> 取到的是同一份文件；
 * admin/img.php 会 302 到本页；api/img.php、api/img_upload.php 是转交到文件库的兼容层。
 */
require __DIR__ . '/page_head.php';
/* 静态资源版本号：从 ../sw.js 的 var VERSION 读取，bump 后自动跟随 */
$__assetv = '0';
if (preg_match("/var VERSION = 'v(\d+)'/", (string) @file_get_contents(__DIR__ . '/../sw.js'), $__m)) {
    $__assetv = $__m[1];
}
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('文件库 · 数字名片后台', adm_style_files()); ?><script src="../js/chunkup.js?v=<?= $__assetv ?>"></script><p><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'files'; include __DIR__ . '/nav.php'; ?>
<h1>🗂️ 图床 · 文件库</h1>
<p class="sub">什么文件都能存：<b>图片 / 视频 / 音频 / 文档 / 压缩包 / 安装包</b>。存在 <b>60G 数据盘</b>（站点目录外，nginx 不直出），<br>
短链 <code class="inl">sunxiaohu.top/d/xxxxxxx</code>，分享页 <code class="inl">sunxiaohu.top/v/xxxxxxx</code> —— 视频音频可<b>在线播放、拖动进度</b>，图片/PDF/文本可直接预览。<br>
🔒 上传的图片仍<b>自动剥离 EXIF/GPS</b>（手机照片默认含经纬度）；可执行文件与网页文件只给下载，本站不解析、不运行。<br>
🔗 老图床链接 <code class="inl">/i/xxxxxxx</code> 照旧可用（和 /d/ 指向同一份文件），无需改任何已发出去的图片地址。</p>

<div class="sec">
  <h2>上传</h2>
  <div class="drop" id="drop"><b>拖文件进来，或点击选择（可多选、混合类型）</b><span id="fname">不限格式，单文件 ≤ <span id="lim">512</span>MB · 分块上传，断线可续、单块失败自动重试</span></div>
  <input type="file" id="file" multiple hidden>
  <div class="row">
    <label class="mut">有效期</label>
    <select id="exp"><option value="0" selected>永久</option><option value="1">1 天</option><option value="7">7 天</option><option value="30">30 天</option><option value="90">90 天</option><option value="365">1 年</option></select>
    <label class="mut">备注名</label><input type="text" id="nm" maxlength="60" placeholder="选填，留空用原文件名" style="flex:1;min-width:150px">
    <button id="up">上传</button>
  </div>
  <div class="prog" id="prog"><i></i></div>
  <div id="errs" class="warn" style="display:none;margin-top:10px"></div>
</div>

<div class="sec">
  <h2>文件 <span class="stat" id="stat" style="display:inline-block;margin-left:8px"></span></h2>
  <div class="tabs" id="tabs">
    <span class="tab on" data-k="">全部</span><span class="tab" data-k="image">🖼️ 图片</span>
    <span class="tab" data-k="video">🎬 视频</span><span class="tab" data-k="audio">🎵 音频</span>
    <span class="tab" data-k="doc">📄 文档</span><span class="tab" data-k="text">📃 文本</span>
    <span class="tab" data-k="file">📦 其它</span>
  </div>
  <div class="row" style="margin:0 0 10px">
    <button class="sm gray" id="refresh">刷新</button>
    <input type="text" id="q" placeholder="筛选文件名/编号" style="flex:1;min-width:130px">
    <button class="sm gray" id="clear" style="color:var(--bad)">清空全部</button>
  </div>
  <div id="list" class="grid"><div class="empty" style="grid-column:1/-1">加载中…</div></div>
</div>

<div class="sec">
  <h2>⚙️ 设置</h2>
  <div class="row" style="margin-top:0">
    <label class="mut">单文件上限</label><input type="number" id="cMaxSize" min="1" max="2048"> <span class="mut">MB</span>
    <label class="mut">磁盘保留</label><input type="number" id="cFree" min="128" max="204800"> <span class="mut">MB 剩余低于此值拒收</span>
  </div>
  <div class="row">
    <label class="mut">图片最长边</label><input type="number" id="cMaxSide" min="640" max="6000" step="10"> <span class="mut">px</span>
    <label class="mut">图片质量</label><input type="number" id="cQ" min="50" max="96">
    <label class="mut">缩略图宽</label><input type="number" id="cThumb" min="120" max="1200" step="20">
  </div>
  <div class="row">
    <label><input type="checkbox" id="cPub"> 允许访客上传（<b>免令牌</b>，默认开启）</label>
    <label><input type="checkbox" id="cVList"> 访客可浏览文件库列表</label>
    <label><input type="checkbox" id="cVDl"> 访客可下载文件</label>
    <label class="mut">每 IP 每日</label><input type="number" id="cDay" min="1" max="1000"> <span class="mut">次</span>
    <button id="saveCfg">保存设置</button>
  </div>
  <div class="row">
    <label class="mut">访客单文件上限</label><input type="number" id="cGuestMax" min="0" max="2048"> <span class="mut">MB（0=不限）</span>
    <label class="mut">访客每 IP 每日</label><input type="number" id="cGuestDay" min="0" max="1000"> <span class="mut">次（0=不限）</span>
  </div>
  <div class="row">
    <span class="mut">访客上传页：<a class="inl" href="/upload.html" target="_blank" rel="noopener">sunxiaohu.top/upload.html ↗</a>（无需令牌，打开即可传）</span>
  </div>
  <p class="mut" style="font-size:11.5px;margin-top:8px">改「最长边/质量」只影响之后上传的图片，已有文件不变。访客上传的文件一律「🔗 仅链接」（不进前台列表），只凭链接可取；令牌机制已废弃，旧 <code class="inl">file_token.txt</code> 不再校验。</p>
</div>
</div>

<div class="lb" id="lb"><iframe id="lbFrame" src="about:blank" title="预览"></iframe></div>
<div class="toast" id="toast"></div>

<script>
(function(){
'use strict';
var $=function(s){return document.querySelector(s)};
var API='/api/file.php';   /* 上传走 js/chunkup.js → /api/file_chunk.php（分块） */
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function hs(b){var u=['B','KB','MB','GB','TB'],i=0;b=+b||0;while(b>=1024&&i<4){b/=1024;i++;}return (i?b.toFixed(2):b)+' '+u[i];}
function toast(m){var t=$('#toast');t.textContent=m;t.classList.add('on');setTimeout(function(){t.classList.remove('on');},2400);}
function cp(txt){
  if(navigator.clipboard&&navigator.clipboard.writeText){return navigator.clipboard.writeText(txt).then(function(){return true;}).catch(function(){return false;});}
  var ta=document.createElement('textarea');ta.value=txt;document.body.appendChild(ta);ta.select();
  var ok=false;try{ok=document.execCommand('copy');}catch(e){}ta.remove();
  return Promise.resolve(ok);
}
function fd2obj(fd){return fd;}
var ALL=[], TAB='', q='';
var ICON={image:'🖼️',video:'🎬',audio:'🎵',doc:'📄',text:'📃',file:'📦'};

function load(){
  fetch(API+'?action=list',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
    if(!d||!d.ok){$('#list').innerHTML='<div class="empty" style="grid-column:1/-1">'+esc((d&&(d.error||d.msg))||'读取失败')+'</div>';return;}
    ALL=d.list||[];
    $('#stat').innerHTML='共 <b>'+d.count+'</b> 个 · 视频 <b>'+((d.kinds&&d.kinds.video)||0)+'</b> · 占用 <b>'+esc(d.used_h)+'</b> · 磁盘剩 <b>'+esc(d.disk_free_h||'—')+'</b>';
    if(d.cfg){
      $('#cMaxSide').value=d.cfg.max_side;$('#cQ').value=d.cfg.quality;
      $('#cThumb').value=d.cfg.thumb_side;$('#cMaxSize').value=Math.round((d.cfg.max_size||536870912)/1048576);
      $('#cFree').value=d.cfg.min_free_mb||2048;$('#cDay').value=d.cfg.per_ip_day||30;
      $('#cPub').checked=!!d.cfg.allow_public;
    if('visitor_list' in d.cfg){$('#cVList').checked=!!d.cfg.visitor_list;$('#cVDl').checked=!!d.cfg.visitor_dl;}
    if('guest_max_size' in d.cfg){$('#cGuestMax').value=Math.round((d.cfg.guest_max_size||0)/1048576);}
    if('guest_per_ip_day' in d.cfg){$('#cGuestDay').value=d.cfg.guest_per_ip_day;}
    $('#lim').textContent=Math.round((d.cfg.max_size||536870912)/1048576);
    }
    render();
  }).catch(function(e){$('#list').innerHTML='<div class="empty" style="grid-column:1/-1">读取失败：'+esc(e)+'</div>';});
}
function render(){
  var l=ALL.filter(function(x){return (!TAB||x.kind===TAB)&&(!q||(x.name+' '+x.code+' '+x.ext).toLowerCase().indexOf(q)>=0);});
  if(!l.length){$('#list').innerHTML='<div class="empty" style="grid-column:1/-1">'+(ALL.length?'没有匹配的文件':'还没有文件')+'</div>';return;}
  $('#list').innerHTML=l.map(function(x){
    var th=x.thumb&&x.kind==='image'?'<img class="th" loading="lazy" src="'+esc(x.thumb)+'" alt="" data-full="'+esc(x.view)+'">'
                                    :'<a class="ph" href="'+esc(x.view)+'" target="_blank" rel="noopener">'+(ICON[x.kind]||'📦')+'</a>';
    var b1=x.stripped?'<span class="badge">已去GPS</span>':(x.exp?'<span class="badge exp">'+(x.exp*1000>Date.now()?('剩'+Math.ceil((x.exp*1000-Date.now())/86400000)+'天'):'已过期')+'</span>':'');
    return '<div class="card" data-c="'+esc(x.code)+'">'+b1+'<span class="badge tp">'+esc(x.ext.toUpperCase())+'</span>'+th
      +'<div class="in"><div class="nm" title="'+esc(x.name)+'">'+esc(x.name)+'</div>'
      +'<div class="mt">'+(x.w&&x.h?x.w+'×'+x.h+' · ':'')+hs(x.size)+' · 访问 '+x.hits+(x.play?' · 可在线看':'')+'</div>'
      +'<div class="mt" style="font-size:11px;opacity:.72" title="上传时间">🕒 '+esc(x.at||'—')
      +(x.exp?' · 到期 '+esc(x.expDate||''):'')+'</div>'
      +'<div class="ac"><select class="sm pvsel" data-c="'+esc(x.code)+'" title="访客可见性">'
      +'<option value="pub"'+(x.pv==='pub'||!x.pv?' selected':'')+'>🌐 前台可见</option>'
      +'<option value="link"'+(x.pv==='link'?' selected':'')+'>🔗 仅链接</option>'
      +'<option value="hide"'+(x.pv==='hide'?' selected':'')+'>🔒 仅自己（令牌可取）</option></select>'
      +'<button class="sm" data-a="view">▶ 预览</button>'
      +'<button class="sm gray" data-a="link">⬇链</button>'
      +(x.pv==='hide'?'<button class="sm" data-a="share" title="复制带令牌的分享链接（别人打开能看到，不是 404）">🔑 分享</button>'
                     +'<button class="sm gray" data-a="newtk" title="换一个新令牌，旧链接立即失效">♻ 换令牌</button>':'')
      +'<button class="sm gray" data-a="md">MD</button>'
      +'<button class="sm gray" data-a="del">删</button></div></div></div>';
  }).join('');
}
$('#list').addEventListener('change',function(e){
  var sel=e.target.closest('select.pvsel'); if(!sel)return;
  var fd=new FormData();fd.append('action','setpv');fd.append('c',sel.getAttribute('data-c'));fd.append('pv',sel.value);
  fetch(API,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
    if(d&&d.ok){ var x=null;for(var i=0;i<ALL.length;i++){if(ALL[i].code===sel.getAttribute('data-c'))x=ALL[i];}
      if(x)x.pv=d.pv;
      toast({pub:'已设为前台可见',link:'已设为仅链接可取',hide:'已设为仅自己可见（可发令牌链接）'}[d.pv]+' ✓'); render(); }
    else toast((d&&d.error)||'设置失败');
  }).catch(function(){toast('请求失败');});
});
$('#list').addEventListener('click',function(e){
  var img=e.target.closest('img.th');
  if(img){openLb(img.getAttribute('data-full'));return;}
  var b=e.target.closest('button[data-a]');if(!b)return;
  var card=b.closest('.card'),code=card.getAttribute('data-c');
  var x=null;for(var i=0;i<ALL.length;i++){if(ALL[i].code===code)x=ALL[i];}
  if(!x)return;
  var a=b.getAttribute('data-a');
  if(a==='view'){openLb(x.view);}
  else if(a==='link'){cp(x.url).then(function(ok){toast(ok?(x.pv==='hide'?'带令牌的下载直链已复制 ✓':'下载直链已复制 ✓'):'复制失败');});}
  else if(a==='share'){cp(x.share_url).then(function(ok){toast(ok?'🔑 分享链接已复制（带令牌，打开即可看）✓':'复制失败');});}
  else if(a==='newtk'){
    if(!confirm('换新令牌？\n\n旧链接（含旧令牌）会立即失效，已经转发出去的那条就打不开了。'))return;
    var fd=new FormData();fd.append('action','settoken');fd.append('c',code);
    fetch(API,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
      if(d&&d.ok){ toast('令牌已更换 ✓ 请重新复制分享链接'); load(); }
      else toast((d&&d.error)||'换令牌失败');
    }).catch(function(){toast('请求失败');});
  }
  else if(a==='md'){cp('['+x.name+']('+x.view+')').then(function(ok){toast(ok?'分享链接 Markdown 已复制 ✓':'复制失败');});}
  else if(a==='del'){
    if(!confirm('删除「'+x.name+'」？链接立即失效，不可恢复。'))return;
    var fd=new FormData();fd.append('action','del');fd.append('c',code);
    fetch(API,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){toast(d&&d.ok?'已删除':'失败');load();});
  }
});
$('#tabs').addEventListener('click',function(e){
  var t=e.target.closest('.tab');if(!t)return;
  [].forEach.call($('#tabs').children,function(n){n.classList.remove('on');});
  t.classList.add('on');TAB=t.getAttribute('data-k');render();
});
var lb=$('#lb');
function openLb(u){$('#lbFrame').src=u;lb.classList.add('on');}
lb.addEventListener('click',function(e){if(e.target===lb){$('#lbFrame').src='about:blank';lb.classList.remove('on');}});
document.addEventListener('keydown',function(e){if(e.key==='Escape'){$('#lbFrame').src='about:blank';lb.classList.remove('on');}});
$('#refresh').addEventListener('click',load);
$('#q').addEventListener('input',function(){q=this.value.trim().toLowerCase();render();});
$('#clear').addEventListener('click',function(){
  if(!confirm('确认清空整个文件库？所有链接立即失效，不可恢复。'))return;
  var fd=new FormData();fd.append('action','clear');
  fetch(API,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){toast(d&&d.ok?('已清空 '+d.deleted+' 个'):'失败');load();});
});
$('#saveCfg').addEventListener('click',function(){
  var fd=new FormData();fd.append('action','setcfg');
  fd.append('max_side',$('#cMaxSide').value||2560);fd.append('quality',$('#cQ').value||84);
  fd.append('thumb_side',$('#cThumb').value||480);fd.append('max_size',(parseInt($('#cMaxSize').value,10)||512)*1048576);
  fd.append('min_free_mb',$('#cFree').value||2048);fd.append('per_ip_day',$('#cDay').value||30);
  fd.append('allow_public',$('#cPub').checked?1:0);
  fd.append('visitor_list',$('#cVList').checked?1:0);
  fd.append('visitor_dl',$('#cVDl').checked?1:0);
  fd.append('guest_max_size',(parseInt($('#cGuestMax').value,10)||0)*1048576);
  fd.append('guest_per_ip_day',$('#cGuestDay').value||0);
  fetch(API,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){toast(d&&d.ok?'设置已保存':'保存失败');if(d&&d.ok)load();});
});

var drop=$('#drop'),fi=$('#file');
drop.addEventListener('click',function(){fi.click();});
['dragenter','dragover'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.add('on');});});
['dragleave','drop'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.remove('on');});});
drop.addEventListener('drop',function(e){if(e.dataTransfer.files.length){fi.files=e.dataTransfer.files;show();}});
fi.addEventListener('change',show);
function show(){
  var n=fi.files.length;
  if(n)$('#fname').textContent=n===1?(fi.files[0].name+' · '+hs(fi.files[0].size)):(n+' 个文件 · 共 '+hs([].reduce.call(fi.files,function(s,f){return s+f.size;},0)));
}
$('#up').addEventListener('click',function(){
  if(!fi.files.length){toast('先选文件');return;}
  var arr=[].slice.call(fi.files);
  var exp=parseInt($('#exp').value,10)||0;
  var nm=$('#nm').value.trim();
  var okN=0, failN=0, errs=[];

  $('#prog').style.display='block';$('#prog i').style.width='0';
  $('#up').disabled=true;$('#errs').style.display='none';

  /* 分块上传：每块独立重试，整体进度按字节算；串行避免占满 FPM 子进程 */
  ChunkUp.uploadAll(arr,{
    expDays:exp,
    note:nm,
    onProgress:function(p,s){ $('#prog i').style.width=(p*100).toFixed(1)+'%'; if(s)toast(s); }
  },function(state,i,total,f,item){
    if(state==='start'){ toast('上传中 ('+(i+1)+'/'+total+')：'+f.name); }
    else if(state==='ok'){ okN++; }
    else { failN++; errs.push(f.name+'：'+((item&&item.message)||'失败')); }
  }).then(function(list){
    $('#up').disabled=false;
    $('#prog i').style.width='100%';
    var got=list.filter(Boolean);
    if(got.length){
      toast('已存 '+got.length+' 个文件'+(got[0].kind==='image'?'（图片已剥离 EXIF）':''));
      /* ⚠ 先取 #lim 的值再改 #fname：给 #fname 赋 textContent 会把里面的
         <span id="lim"> 子元素整个销毁，之后再读 $('#lim').textContent 就是 null，
         抛异常后 load() 和复制链接都不执行（原代码的老 bug，2026-11-29 修）。 */
      var limTxt=$('#lim')?$('#lim').textContent:'2048';
      fi.value='';
      $('#fname').innerHTML='不限格式，单文件 ≤ <span id="lim">'+limTxt+'</span>MB · 分块上传，断线可续、单块失败自动重试';
      $('#nm').value='';
      if(got[0])cp(got[0].view).then(function(){toast('分享页链接已复制 ✓ 发出去就能在线播放');});
      load();
    }else{
      toast('失败：'+(errs[0]||'未知错误'));
      $('#prog').style.display='none';
    }
    if(errs.length){$('#errs').style.display='block';$('#errs').innerHTML='失败：'+errs.map(esc).join('<br>');}
  });
});
load();

  /* 实时刷新（RT-BAR）：原地调用本页 load()，不整页重载、不打断操作 */
  window.RT_REFRESH = load;
  window.RT_NOTE = '列表原地刷新，不打断筛选与灯箱';
})();</script></body></html>
