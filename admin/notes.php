<?php
/**
 * 后台 · 随手记
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';
?><?php require_once __DIR__ . '/adm_head.php'; adm_head('随手记 · 后台', '
.tag{display:inline-block;padding:0 7px;border-radius:99px;font-size:11px;background:var(--b50);color:var(--bd);border:1px solid #d0ecd9;margin-left:4px}
'); ?><?php $ADM_NAV_CUR = 'notes'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php">&larr; 返回后台</a>
<h1>随手记</h1>

<div class="card">
  <div class="row" style="margin-top:0">
    <input id="nTitle" placeholder="标题（可选）" style="flex:2;min-width:180px">
    <input id="nTags" placeholder="标签，逗号分隔（可选）" style="flex:1;min-width:140px">
    <label class="muted" style="display:flex;align-items:center;gap:5px;white-space:nowrap">
      <input type="checkbox" id="nPin" style="width:auto"> 置顶</label>
  </div>
  <div style="margin-top:8px"><textarea id="nBody" placeholder="写点什么…（最多 5000 字）"></textarea></div>
  <div class="row">
    <button id="btnAdd">发布</button>
    <span class="muted" id="nCount">0 / 5000</span>
  </div>
</div>

<div class="card">
  <div class="muted" style="margin-bottom:6px">已发布</div>
  <table><thead><tr><th style="width:70px">时间</th><th>内容</th><th style="width:60px">操作</th></tr></thead>
  <tbody id="list"><tr><td colspan="3" class="muted">加载中…</td></tr></tbody></table>
</div>

<div class="toast" id="toast"></div>
<script>
var SECRET = <?php echo json_encode($secret); ?>;
function toast(msg){var t=document.getElementById('toast');t.textContent=msg;t.classList.add('on');clearTimeout(t._h);t._h=setTimeout(function(){t.classList.remove('on');},2200);}
function api(url, opt){
  opt = opt || {};
  opt.headers = Object.assign({'Content-Type':'application/json'}, opt.headers||{});
  return fetch(url + (url.indexOf('?')>=0?'&':'?') + 'secret=' + encodeURIComponent(SECRET), opt)
    .then(function(r){ return r.json().catch(function(){ return {ok:false, error:'HTTP '+r.status}; }); });
}
</script>
</body></html>

<script>
(function(){
  var body = document.getElementById('nBody');
  var cnt = document.getElementById('nCount');
  body.addEventListener('input', function(){ cnt.textContent = body.value.length + ' / 5000'; });

  function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;}

  function load(){
    fetch('../api/notes.php?limit=100', {cache:'no-store'}).then(function(r){return r.json();}).then(function(d){
      var list = (d && d.list) || [];
      var tb = document.getElementById('list');
      if(!list.length){ tb.innerHTML = '<tr><td colspan="3" class="muted">还没有内容</td></tr>'; return; }
      tb.innerHTML = list.map(function(it){
        var tags = (it.tags||'').split(',').filter(Boolean).map(function(x){
          return '<span class="tag">'+esc(x.trim())+'</span>';}).join('');
        return '<tr><td class="muted">'+esc(it.at||'')+'</td><td>'
          + (it.title? '<b>'+esc(it.title)+'</b><br>':'')
          + '<span style="white-space:pre-wrap">'+esc(it.text||'')+'</span>'
          + (tags? '<div style="margin-top:4px">'+tags+'</div>':'')
          + (it.pinned? '<span class="tag" style="background:#fef3c7;color:#92400e;border-color:#fde68a">置顶</span>':'')
          + '</td><td><button class="ghost sm" data-id="'+it.id+'">删除</button></td></tr>';
      }).join('');
      Array.prototype.forEach.call(tb.querySelectorAll('button[data-id]'), function(b){
        b.addEventListener('click', function(){
          if(!confirm('确定删除这条？')) return;
          api('../api/notes.php?id=' + b.dataset.id, {method:'DELETE'}).then(function(j){
            if(j.ok){ toast('已删除'); load(); } else { toast(j.error||'删除失败'); }
          });
        });
      });
    }).catch(function(){ toast('加载失败'); });
  }

  document.getElementById('btnAdd').addEventListener('click', function(){
    var text = body.value.trim();
    if(!text){ toast('内容不能为空'); return; }
    api('../api/notes.php', {method:'POST', body: JSON.stringify({
      text: text,
      title: document.getElementById('nTitle').value.trim(),
      tags: document.getElementById('nTags').value.trim(),
      pinned: document.getElementById('nPin').checked ? 1 : 0
    })}).then(function(j){
      if(j.ok){ toast('已发布'); body.value=''; cnt.textContent='0 / 5000';
        document.getElementById('nTitle').value=''; document.getElementById('nTags').value='';
        document.getElementById('nPin').checked=false; load(); }
      else { toast(j.error||'发布失败'); }
    });
  });

  load();
})();
</script>
