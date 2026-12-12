<?php
/**
 * 后台 · 文件闪送管理
 */
require __DIR__ . '/page_head.php';
?>
<?php require_once __DIR__ . '/adm_head.php'; adm_head('文件闪送 · 数字名片后台', '
input[type=number]{width:82px}
.mono{font-family:ui-monospace,Consolas,monospace;font-size:11.5px;word-break:break-all}
.tag{display:inline-block;padding:1px 8px;border-radius:99px;font-size:11px;border:1px solid var(--l);color:var(--m)}
.tag.ok{color:var(--bd);background:var(--b50);border-color:#d0ecd9}
'); ?><p><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'fs'; include __DIR__ . '/nav.php'; ?>

<h1>📦 文件闪送</h1>
<p class="sub">文件存在 <b>60G 数据盘</b>（站点目录之外，搜索引擎和 nginx 都摸不到），只通过一次性短链发放。<br>
可设<b>有效期</b>、<b>下载次数上限</b>、<b>访问密码</b>。链接泄露也能随时后台一键作废。</p>

<div class="sec">
  <h2>上传</h2>
  <div class="drop" id="drop"><b>拖文件到这里，或点击选择</b><span id="fname">支持任意类型，单文件上限 2 GB</span></div>
  <input type="file" id="file" hidden>
  <div class="row">
    <label class="mut">有效期</label>
    <select id="exp"><option value="1">1 天</option><option value="7" selected>7 天</option><option value="30">30 天</option><option value="0">不过期</option></select>
    <label class="mut">下载次数</label>
    <input type="number" id="max" value="0" min="0" max="999" title="0 = 不限">
    <label class="mut">密码</label>
    <input type="text" id="pwd" placeholder="留空则不需要" style="width:130px" maxlength="32">
    <button id="up">上传并生成链接</button>
  </div>
  <div class="prog" id="prog"><i></i></div>
</div>

<div class="sec">
  <h2>我的分享 <span class="mut" id="cnt" style="font-weight:400"></span></h2>
  <div id="list"><div class="empty">加载中…</div></div>
</div>
</div>
<div class="toast" id="toast"></div>
<script>
(function(){
'use strict';
var $=function(s){return document.querySelector(s)};
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function hs(b){var u=['B','KB','MB','GB'],i=0;b=+b||0;while(b>=1024&&i<3){b/=1024;i++;}return (i?b.toFixed(1):b)+' '+u[i];}
function toast(m){var t=$('#toast');t.textContent=m;t.classList.add('on');setTimeout(function(){t.classList.remove('on');},2400);}
var drop=$('#drop'),fi=$('#file');
drop.addEventListener('click',function(){fi.click();});
['dragenter','dragover'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.add('on');});});
['dragleave','drop'].forEach(function(ev){drop.addEventListener(ev,function(e){e.preventDefault();drop.classList.remove('on');});});
drop.addEventListener('drop',function(e){if(e.dataTransfer.files.length){fi.files=e.dataTransfer.files;show();}});
fi.addEventListener('change',show);
function show(){if(fi.files.length){$('#fname').textContent=fi.files[0].name+' · '+hs(fi.files[0].size);}}

function load(){
  fetch('/api/fs.php?action=list',{credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
    if(!d||!d.ok){$('#list').innerHTML='<div class="empty">'+esc((d&&d.error)||'读取失败')+'</div>';return;}
    $('#cnt').textContent='（'+d.list.length+' 个 · 占用 '+hs(d.used_bytes)+'）';
    if(!d.list.length){$('#list').innerHTML='<div class="empty">还没有分享过文件</div>';return;}
    var h='<table><tr><th>文件</th><th>大小</th><th>下载</th><th>剩余</th><th>到期</th><th>链接</th><th></th></tr>';
    d.list.forEach(function(x){
      var exp=x.exp?new Date(x.exp*1000):null;
      var dead=exp&&exp<new Date();
      h+='<tr><td>'+esc(x.name)+(x.has_pwd?' <span class="tag">🔑</span>':'')+'</td>'
        +'<td class="mono">'+hs(x.size)+'</td>'
        +'<td class="mono">'+x.n+(x.max?'/'+x.max:'')+'</td>'
        +'<td class="mono">'+(x.max?Math.max(0,x.max-x.n):'∞')+'</td>'
        +'<td class="mono '+(dead?'mut':'')+'" style="'+(dead?'color:#b91c1c':'')+'">'+(exp?exp.toLocaleString('zh-CN',{month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'}):'不过期')+'</td>'
        +'<td><input readonly value="'+esc(x.url)+'" style="width:170px;font-size:11px" onclick="this.select()"></td>'
        +'<td style="white-space:nowrap"><button class="sm gray" data-c="'+esc(x.code)+'">删</button></td></tr>';
    });
    $('#list').innerHTML=h+'</table>';
  });
}
$('#list').addEventListener('click',function(e){
  var b=e.target.closest('button[data-c]'); if(!b)return;
  if(!confirm('删除这个分享？文件本身也会一并删除，链接立即失效。'))return;
  var fd=new FormData(); fd.append('action','del'); fd.append('code',b.getAttribute('data-c'));
  fetch('/api/fs.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(d){
    toast(d&&d.ok?'已删除':'删除失败'); load();
  });
});
$('#up').addEventListener('click',function(){
  if(!fi.files.length){toast('先选个文件');return;}
  var f=fi.files[0];
  var fd=new FormData();
  fd.append('file',f);
  fd.append('exp_days',$('#exp').value);
  fd.append('max',$('#max').value||0);
  fd.append('pwd',$('#pwd').value.trim());
  var x=new XMLHttpRequest();
  $('#prog').style.display='block';$('#prog i').style.width='0';$('#up').disabled=true;
  x.upload.onprogress=function(e){if(e.lengthComputable)$('#prog i').style.width=(e.loaded/e.total*100).toFixed(1)+'%';};
  x.onload=function(){
    $('#up').disabled=false;
    var d;try{d=JSON.parse(x.responseText);}catch(err){d=null;}
    if(d&&d.ok){
      $('#prog i').style.width='100%';
      toast('已生成：'+d.url);
      prompt('复制链接发给对方（Ctrl+C）：',d.url);
      fi.value='';$('#fname').textContent='支持任意类型，单文件上限 2 GB';
      load();
    }else{toast('失败：'+((d&&(d.error||d.msg))||'未知'));$('#prog').style.display='none';}
  };
  x.onerror=function(){$('#up').disabled=false;toast('网络中断');};
  x.open('POST','/api/fs_upload.php');
  x.withCredentials=true;
  x.send(fd);
});
load();

  /* 实时刷新（RT-BAR）：原地调用本页 load()，不整页重载、不打断操作 */
  window.RT_REFRESH = load;
  window.RT_NOTE = '分享列表原地刷新';
})();</script></body></html>
