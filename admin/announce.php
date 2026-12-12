<?php
/**
 * 后台 · 站点公告（支持历史多条）
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';
?><?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('站点公告 · 后台'); ?>
<?php $ADM_NAV_CUR = 'announce'; include __DIR__ . '/nav.php'; ?>
<a class="back" href="index.php">&larr; 返回后台</a>
<h1>站点公告</h1>

<div class="card">
  <div class="muted">首页会显示最新一条未过期的公告。清空文字等于关闭全部。</div>
  <div style="margin-top:8px"><textarea id="txt" placeholder="例：站点已恢复更新，欢迎留言。"></textarea></div>
  <div class="row">
    <label class="muted" style="display:flex;align-items:center;gap:5px">保留到
      <input type="datetime-local" id="until" style="width:auto"></label>
    <button id="save">发布新公告</button>
    <button class="ghost" id="clear">关闭全部公告</button>
  </div>
</div>
<div class="card">
  <div class="muted" style="margin-bottom:6px">历史（最多 30 条，未过期的会显示在首页）</div>
  <table><thead><tr><th style="width:140px">时间</th><th>内容</th><th style="width:130px">操作</th></tr></thead>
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
  function fmt(ts){ if(!ts) return ''; var d=new Date(ts*1000);
    var p=function(n){return ('0'+n).slice(-2);};
    return d.getFullYear()+'-'+p(d.getMonth()+1)+'-'+p(d.getDate())+'T'+p(d.getHours())+':'+p(d.getMinutes()); }
  function load(){
    api('../api/announce.php').then(function(d){
      var list=(d&&d.list)||[], tb=document.getElementById('list');
      if(!list.length){ tb.innerHTML='<tr><td colspan="3" class="muted">还没有公告</td></tr>'; return; }
      var now=Date.now()/1000;
      tb.innerHTML=list.slice().reverse().map(function(x){
        var expired = x.until && x.until < now;
        return '<tr><td class="muted">'+esc(x.at||'')+'</td>'
          +'<td'+(expired?' style="opacity:.5"':'')+'>'+esc(x.text)
          + (expired?' <span class="muted">（已过期）</span>':'')+'</td>'
          +'<td><button class="ghost sm danger" data-del="'+x.id+'">删除</button></td></tr>';
      }).join('');
      Array.prototype.forEach.call(tb.querySelectorAll('[data-del]'),function(b){
        b.addEventListener('click',function(){
          if(!confirm('删除这条公告？')) return;
          api('../api/announce.php',{method:'POST',body:JSON.stringify({action:'del',id:parseInt(b.dataset.del,10)})})
            .then(function(j){ if(j.ok){toast('已删除');load();} else toast(j.error||'失败'); });
        });
      });
    }).catch(function(){ toast('加载失败'); });
  }
  document.getElementById('save').addEventListener('click',function(){
    var txt=document.getElementById('txt').value.trim();
    if(!txt){ toast('内容不能为空'); return; }
    var u=document.getElementById('until').value;
    var until = u? Math.floor(new Date(u).getTime()/1000) : 0;
    api('../api/announce.php',{method:'POST',body:JSON.stringify({text:txt,until:until})})
      .then(function(j){ if(j.ok){toast('已发布');document.getElementById('txt').value='';load();} else toast(j.error||'失败'); });
  });
  document.getElementById('clear').addEventListener('click',function(){
    if(!confirm('关闭全部公告？')) return;
    api('../api/announce.php',{method:'POST',body:JSON.stringify({text:'',until:0})})
      .then(function(j){ if(j.ok){toast('已关闭');load();} else toast(j.error||'失败'); });
  });
  load();
})();
</script>
