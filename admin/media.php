<?php
/**
 * 后台 · 相册管理
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';
?><?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('相册管理 · 后台', adm_style_mini()); ?><?php $ADM_NAV_CUR = 'media'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php">&larr; 返回后台</a>
<h1>相册管理</h1>

<div class="card">
  <div class="muted">给图片指定「相册」与「alt 文本」。相册为空表示未分组。</div>
  <div class="row">
    <input id="bulkAlbum" placeholder="批量设为某个相册名" style="flex:1;min-width:180px">
    <button class="ghost" id="btnBulk">应用到选中</button>
  </div>
</div>
<div class="card">
  <table><thead><tr><th style="width:28px"></th><th style="width:70px">图</th>
    <th>名称</th><th style="width:130px">相册</th><th style="width:150px">alt</th></tr></thead>
    <tbody id="list"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody></table>
  <div class="row"><button id="btnSaveAll">保存全部</button>
    <button class="ghost" id="btnDelMeta">清除选中项元数据</button></div>
</div>

<div class="toast" id="toast"></div>
<script>
var SECRET = <?php echo json_encode($secret); ?>;
function toast(m){var t=document.getElementById('toast');t.textContent=m;t.classList.add('on');clearTimeout(t._h);t._h=setTimeout(function(){t.classList.remove('on');},2200);}
function api(u,o){o=o||{};o.headers=Object.assign({'Content-Type':'application/json'},o.headers||{});
  return fetch(u+(u.indexOf('?')>=0?'&':'?')+'secret='+encodeURIComponent(SECRET),o)
    .then(function(r){return r.json().catch(function(){return {ok:false,error:'HTTP '+r.status};});});}
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;}
</script>
</body></html>

<script>
(function(){
  var rows=[];
  function load(){
    Promise.all([
      fetch('../api/pub.php?type=files',{cache:'no-store'}).then(function(r){return r.json();}),
      fetch('../api/media.php',{cache:'no-store'}).then(function(r){return r.json();}).catch(function(){return {};})
    ]).then(function(res){
      var files=((res[0]&&res[0].list)||[]).filter(function(x){
        return /^(jpg|jpeg|png|webp|gif|avif|bmp)$/i.test(x.e||''); });
      var meta=(res[1]&&res[1].meta)||{};
      var tb=document.getElementById('list');
      if(!files.length){ tb.innerHTML='<tr><td colspan="5" class="muted">没有图片</td></tr>'; return; }
      rows=files;
      tb.innerHTML=files.map(function(it,i){
        var m=meta[it.c]||{};
        return '<tr><td><input type="checkbox" class="pick" data-i="'+i+'" style="width:auto"></td>'
          +'<td><img class="mini" src="/d/'+encodeURIComponent(it.c)+'" alt=""></td>'
          +'<td class="muted" style="word-break:break-all">'+esc(it.n||it.c)+'</td>'
          +'<td><input data-alb="'+i+'" value="'+esc(m.album||'')+'" placeholder="未分组"></td>'
          +'<td><input data-alt="'+i+'" value="'+esc(m.alt||'')+'" placeholder="描述">'
          + ((m.alt||'')===''? '<span class="muted" style="color:#b45309;font-size:11px">缺 alt</span>':'')
          +'</td></tr>';
      }).join('');
    }).catch(function(){ toast('加载失败'); });
  }
  document.getElementById('btnBulk').addEventListener('click',function(){
    var v=document.getElementById('bulkAlbum').value.trim();
    if(!v){ toast('先填相册名'); return; }
    Array.prototype.forEach.call(document.querySelectorAll('.pick:checked'),function(c){
      var i=c.dataset.i;
      var el=document.querySelector('[data-alb="'+i+'"]');
      if(el) el.value=v;
    });
  });
  document.getElementById('btnDelMeta').addEventListener('click',function(){
    var picks=Array.prototype.map.call(document.querySelectorAll('.pick:checked'),function(c){return rows[parseInt(c.dataset.i,10)].c;});
    if(!picks.length){ toast('先勾选要清除的图'); return; }
    if(!confirm('清除 '+picks.length+' 项的相册/alt 元数据？（不删图片本身）')) return;
    api('../api/media.php',{method:'POST',body:JSON.stringify({action:'bulk',items:picks.map(function(c){return {code:c,album:'',alt:''};})})})
      .then(function(j){ if(j.ok){toast('已清除');load();} else toast(j.error||'失败'); });
  });
  document.getElementById('btnSaveAll').addEventListener('click',function(){
    var items=rows.map(function(it,i){
      var a=document.querySelector('[data-alb="'+i+'"]'), b=document.querySelector('[data-alt="'+i+'"]');
      return {code:it.c, album:a?a.value:'', alt:b?b.value:''};
    });
    api('../api/media.php',{method:'POST',body:JSON.stringify({action:'bulk',items:items})})
      .then(function(j){ if(j.ok){toast('已保存 '+j.count+' 条');} else toast(j.error||'失败'); });
  });
  load();
})();
</script>
