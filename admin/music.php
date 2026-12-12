<?php
/**
 * 后台 · 名片音乐管理
 */
require __DIR__ . '/page_head.php';
?>
<?php require_once __DIR__ . '/adm_head.php'; adm_head('名片音乐 · 后台', '
.cur{display:inline-block;padding:1px 9px;border-radius:99px;font-size:11px;background:var(--b50);color:var(--bd);border:1px solid #d0ecd9}
'); ?><p><a class="back" href="index.php">← 返回后台</a> · <a class="back" href="fs.php">📦 文件闪送</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'music'; include __DIR__ . '/nav.php'; ?>

<h1>🎵 名片音乐</h1>
<p class="sub">上传一首歌，它会出现在名片右下角（访客点一下才播放——浏览器不允许自动出声）。<br>
文件存在 <b>60G 数据盘</b>，支持 mp3 / m4a / ogg / flac / wav，单首 ≤ 50MB。</p>

<div class="sec">
  <h2>上传</h2>
  <div class="drop" id="drop"><b>拖音频进来，或点击选择</b><span id="fname">mp3 / m4a / ogg / flac / wav</span></div>
  <input type="file" id="file" accept="audio/*,.mp3,.m4a,.ogg,.flac,.wav" hidden>
  <div class="row">
    <input type="text" id="mname" placeholder="显示名（选填，默认用文件名）" style="flex:1;min-width:180px" maxlength="60">
    <button id="up">上传</button>
  </div>
  <div class="prog" id="prog"><i></i></div>
</div>

<div class="sec">
  <h2>曲库</h2>
  <div id="list"><div class="empty">加载中…</div></div>
  <div class="row" style="margin-top:12px">
    <button class="gray" id="off">关闭名片音乐</button>
    <span class="mut" id="state"></span>
  </div>
</div>
</div>
<div class="toast" id="toast"></div>
<script>
(function(){
'use strict';
var $=function(s){return document.querySelector(s)};
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function hs(b){var u=['B','KB','MB'],i=0;b=+b||0;while(b>=1024&&i<2){b/=1024;i++;}return b.toFixed(i?1:0)+' '+u[i];}
function tf(s){s=Math.round(s||0);return Math.floor(s/60)+':'+('0'+(s%60)).slice(-2);}
function toast(m){var t=$('#toast');t.textContent=m;t.classList.add('on');setTimeout(function(){t.classList.remove('on');},2400);}
var DATA={list:[],current:-1};

function load(){
  fetch('/api/music.php?_='+Date.now()).then(function(r){return r.json();}).then(function(d){
    if(!d||!d.ok){$('#list').innerHTML='<div class="empty">读取失败</div>';return;}
    DATA=d;
    if(!d.list.length){$('#list').innerHTML='<div class="empty">还没有上传音乐</div>';$('#state').textContent='';return;}
    var h='<table><tr><th>#</th><th>曲名</th><th>时长</th><th>大小</th><th></th></tr>';
    d.list.forEach(function(x,i){
      h+='<tr><td class="mut">'+(i+1)+'</td>'
        +'<td><b>'+esc(x.name)+'</b>'+(i===d.current?' <span class="cur">播放中</span>':'')+'</td>'
        +'<td class="mut">'+(x.dur?tf(x.dur):'-')+'</td><td class="mut">'+hs(x.size)+'</td>'
        +'<td style="white-space:nowrap">'
        +(i!==d.current?'<button class="sm" data-a="set" data-i="'+i+'">设为当前</button> ':'')
        +'<button class="sm gray" data-a="ren" data-i="'+i+'">改名</button> '
        +'<button class="sm gray" data-a="del" data-i="'+i+'">删</button></td></tr>';
    });
    $('#list').innerHTML=h+'</table>';
    $('#state').textContent=d.current>=0?('当前：'+(d.list[d.current]||{}).name):'已关闭';
  });
}
function post(body){
  return fetch('/api/music.php',{method:'POST',headers:{'Content-Type':'application/json'},
    credentials:'same-origin',body:JSON.stringify(body)}).then(function(r){return r.json();});
}
$('#list').addEventListener('click',function(e){
  var b=e.target.closest('button[data-a]'); if(!b)return;
  var i=parseInt(b.getAttribute('data-i'),10), a=b.getAttribute('data-a');
  if(a==='set'){post({action:'set',index:i}).then(function(d){toast(d&&d.ok?'已设为当前曲':'失败');load();});}
  else if(a==='ren'){
    var old=(DATA.list[i]||{}).name||'';
    var v=prompt('新的显示名：',old);
    if(v===null)return; v=v.trim(); if(!v)return;
    post({action:'rename',index:i,name:v}).then(function(d){toast(d&&d.ok?'已改名':'失败');load();});
  }
  else if(a==='del'){
    if(!confirm('删除「'+((DATA.list[i]||{}).name||'')+'」？文件会一并删除。'))return;
    post({action:'del',index:i}).then(function(d){toast(d&&d.ok?'已删除':'失败');load();});
  }
});
$('#off').addEventListener('click',function(){
  post({action:'set',index:-1}).then(function(d){toast(d&&d.ok?'名片音乐已关闭':'失败');load();});
});

var drop=$('#drop'),fi=$('#file');
drop.addEventListener('click',function(){fi.click();});
['dragenter','dragover'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.add('on');});});
['dragleave','drop'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.remove('on');});});
drop.addEventListener('drop',function(e){if(e.dataTransfer.files.length){fi.files=e.dataTransfer.files;show();}});
fi.addEventListener('change',show);
function show(){if(fi.files.length)$('#fname').textContent=fi.files[0].name+' · '+hs(fi.files[0].size);}
$('#up').addEventListener('click',function(){
  if(!fi.files.length){toast('先选个音频');return;}
  var fd=new FormData();
  fd.append('file',fi.files[0]);
  var nm=$('#mname').value.trim(); if(nm)fd.append('name',nm);
  var x=new XMLHttpRequest();
  $('#prog').style.display='block';$('#prog i').style.width='0';$('#up').disabled=true;
  x.upload.onprogress=function(e){if(e.lengthComputable)$('#prog i').style.width=(e.loaded/e.total*100).toFixed(1)+'%';};
  x.onload=function(){
    $('#up').disabled=false;
    var d;try{d=JSON.parse(x.responseText);}catch(err){d=null;}
    if(d&&d.ok){$('#prog i').style.width='100%';toast('已上传：'+d.name);fi.value='';$('#fname').textContent='mp3 / m4a / ogg / flac / wav';$('#mname').value='';load();}
    else{toast('失败：'+((d&&(d.error||d.msg))||'未知'));$('#prog').style.display='none';}
  };
  x.onerror=function(){$('#up').disabled=false;toast('网络中断');};
  x.open('POST','/api/music_upload.php');x.withCredentials=true;x.send(fd);
});
load();

  /* 实时刷新（RT-BAR）：原地调用本页 load()，不整页重载、不打断操作 */
  window.RT_REFRESH = load;
  window.RT_NOTE = '音乐列表原地刷新';
})();</script></body></html>
