<?php
/**
 * 后台 · 友链申请
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';
?><?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('友链申请 · 后台'); ?>
<?php $ADM_NAV_CUR = 'linkreq'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php">&larr; 返回后台</a>
<h1>友链申请</h1>

<div class="card">
  <div class="muted">访客在「链接池」页提交的友链申请。通过后会写入链接池。</div>
</div>
<div class="card">
  <table><thead><tr><th style="width:70px">状态</th><th>申请</th><th style="width:130px">操作</th></tr></thead>
  <tbody id="list"><tr><td colspan="3" class="muted">加载中…</td></tr></tbody></table>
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
  function pill(st){
    if(st===0) return '<span class="pill" style="color:#92400e;border-color:#fde68a;background:#fef3c7">待审</span>';
    if(st===1) return '<span class="pill" style="color:#0a7d3b;border-color:#d0ecd9;background:#e9f7ef">已通过</span>';
    return '<span class="pill" style="color:var(--m);border-color:#e5e7eb;background:#f3f4f6">已拒绝</span>';
  }
  function load(){
    api('../api/linkreq.php?list=1').then(function(d){
      var list=(d&&d.list)||[], tb=document.getElementById('list');
      if(!list.length){ tb.innerHTML='<tr><td colspan="3" class="muted">还没有申请</td></tr>'; return; }
      tb.innerHTML=list.map(function(it){
        return '<tr><td>'+pill(it.status)+'</td><td><b>'+esc(it.name)+'</b>'
          +'<div class="muted" style="word-break:break-all">'+esc(it.url)+'</div>'
          +(it.descr?('<div class="muted">'+esc(it.descr)+'</div>'):'')
          +'<div class="muted">'+esc(it.at)+' · '+esc(it.email||'无邮箱')+'</div></td>'
          +'<td>'+(it.status===0?('<button class="sm" data-ok="'+it.id+'">通过</button> '
            +'<button class="ghost sm danger" data-no="'+it.id+'">拒绝</button>'):'—')+'</td></tr>';
      }).join('');
      Array.prototype.forEach.call(tb.querySelectorAll('button[data-ok]'),function(b){
        b.addEventListener('click',function(){ act('approve',b.dataset.ok); }); });
      Array.prototype.forEach.call(tb.querySelectorAll('button[data-no]'),function(b){
        b.addEventListener('click',function(){ act('reject',b.dataset.no); }); });
    }).catch(function(){ toast('加载失败'); });
  }
  function act(a,id){
    api('../api/linkreq.php',{method:'POST',body:JSON.stringify({action:a,id:parseInt(id,10)})})
      .then(function(j){ if(j.ok){toast('已处理');load();} else {toast(j.error||'失败');} });
  }
  load();
})();
</script>
