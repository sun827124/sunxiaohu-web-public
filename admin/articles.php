<?php
/**
 * 后台 · 文章
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';
?>
<?php
/* 静态资源版本号：从 ../sw.js 的 var VERSION 读取，bump 后自动跟随 */
$__assetv = '0';
if (preg_match("/var VERSION = 'v(\d+)'/", (string) @file_get_contents(__DIR__ . '/../sw.js'), $__m)) {
    $__assetv = $__m[1];
}
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('文章 · 后台', adm_style_mini()); ?><?php $ADM_NAV_CUR = 'articles'; include __DIR__ . '/nav.php'; ?>
<!-- 编辑器实时预览所需（复用前台同一套渲染层，后台所见即前台所得） -->
<link rel="stylesheet" href="../js/vendor/highlight-light.css?v=<?= $__assetv ?>" media="(prefers-color-scheme:light)">
<link rel="stylesheet" href="../js/vendor/highlight-dark.css?v=<?= $__assetv ?>" media="(prefers-color-scheme:dark)">
<link rel="stylesheet" href="../css/md2.css?v=<?= $__assetv ?>">
<script src="../js/vendor/markdown-it.min.js?v=<?= $__assetv ?>" defer></script>
<script src="../js/vendor/purify.min.js?v=<?= $__assetv ?>" defer></script>
<script src="../js/md2.js?v=<?= $__assetv ?>" defer></script>
<style>
.md-edit-wrap{border:1px solid var(--l);border-radius:12px;overflow:hidden;background:var(--s)}
.md-edit-tabs{display:flex;align-items:center;gap:6px;padding:7px 10px;
  background:var(--s2);border-bottom:1px solid var(--l);flex-wrap:wrap}
.md-tab{font:12.5px inherit;padding:4px 12px;border-radius:7px;cursor:pointer;
  border:1px solid var(--l);background:var(--s);color:var(--ink2)}
.md-tab.on{background:var(--b);border-color:var(--bd);color:#fff;font-weight:600}
.md-edit-hint{margin-left:auto;font-size:11.5px;color:var(--m)}
.md-edit-body{display:grid;grid-template-columns:1fr 1fr;min-height:440px}
.md-edit-body.mode-edit{grid-template-columns:1fr}
.md-edit-body.mode-prev{grid-template-columns:1fr}
.md-edit-body.mode-edit #mdPrev{display:none}
.md-edit-body.mode-prev #aBody{display:none}
.md-edit-wrap textarea#aBody{border:0;border-radius:0;height:100%;min-height:440px;
  resize:none;font:13px/1.75 ui-monospace,Consolas,monospace}
.md-prev{padding:14px 16px;overflow:auto;max-height:70vh;
  border-left:1px solid var(--l);background:var(--s)}
.md-edit-body.mode-edit .md-prev{border-left:0}
.md-prev:empty::before{content:"（此处显示渲染效果）";color:var(--m);font-size:12.5px}
.md-prev table{border-collapse:collapse;width:100%;margin:10px 0;font-size:12.5px}
.md-prev th,.md-prev td{border:1px solid var(--l);padding:5px 9px;text-align:left}
.md-prev th{background:var(--s2)}
.md-prev pre{background:var(--s2);border:1px solid var(--l);border-radius:8px;
  padding:10px 12px;overflow-x:auto;font-size:11.5px;line-height:1.6}
.md-prev ul{padding-left:1.4em;margin:8px 0;list-style:disc}
.md-prev ul ul{list-style:circle}.md-prev ul ul ul{list-style:square}
.md-prev ol{padding-left:1.4em;margin:8px 0;list-style:decimal}
.md-prev li{margin:3px 0}
.md-prev blockquote{border-left:3px solid var(--b);margin:10px 0;padding:6px 12px;
  background:rgba(14,154,78,.06);color:var(--m)}
.md-prev h1,.md-prev h2,.md-prev h3,.md-prev h4{margin:16px 0 8px;line-height:1.35}
.md-prev img{max-width:100%;border-radius:8px}
.md-prev a{color:var(--bd)}
@media(max-width:900px){.md-edit-body{grid-template-columns:1fr}
  .md-prev{border-left:0;border-top:1px solid var(--l);max-height:none}}
</style>

<a class="back" href="index.php">&larr; 返回后台</a>
<h1>文章</h1>

<div class="card">
  <div class="row" style="margin-top:0">
    <input id="aTitle" placeholder="标题（必填）" style="flex:2;min-width:220px">
    <input id="aSlug" placeholder="短链（可选）" style="flex:1;min-width:130px">
  </div>
  <div class="row">
    <input id="aTags" placeholder="标签，逗号分隔" style="flex:2">
    <input id="aCover" placeholder="封面短码（可点右侧选图）" style="flex:1;min-width:150px">
    <button class="ghost" id="pickCover">选封面</button>
  </div>
  <div class="row">
    <label class="muted" style="display:flex;align-items:center;gap:5px">
      <input type="checkbox" id="aPin" style="width:auto"> 置顶</label>
    <label class="muted" style="display:flex;align-items:center;gap:5px">
      状态
      <select id="aStatus" style="width:auto">
        <option value="1">已发布</option>
        <option value="0">草稿</option>
      </select></label>
    <label class="muted" style="display:flex;align-items:center;gap:5px">
      定时
      <input type="datetime-local" id="aPubAt" style="width:auto">
      <button class="ghost sm" id="clearPub">清除</button></label>
  </div>
  <div style="margin-top:8px" class="md-edit-wrap">
    <div class="md-edit-tabs">
      <button type="button" class="md-tab on" data-mode="split">分栏</button>
      <button type="button" class="md-tab" data-mode="edit">编辑</button>
      <button type="button" class="md-tab" data-mode="prev">预览</button>
      <span class="md-edit-hint" id="mdPrevHint">实时预览</span>
    </div>
    <div class="md-edit-body mode-split" id="mdEditBody">
      <textarea id="aBody" placeholder="正文，支持 Markdown。自动保存草稿在本机。"></textarea>
      <div id="mdPrev" class="md-prev"></div>
    </div>
  </div>
  <div class="row">
    <button id="btnSave">保存</button>
    <button class="ghost" id="btnNew">新建</button>
    <button class="ghost" id="btnRev">修订历史</button>
    <button class="ghost" id="btnPreview">预览链接</button>
    <a class="muted" id="btnExport" href="#">导出 Markdown</a>
    <span class="muted" id="aHint">未编辑</span>
  </div>
</div>

<div class="card" id="revBox" style="display:none">
  <div class="muted" style="margin-bottom:6px">修订历史（最近 20 次，可恢复）</div>
  <div id="revList"></div>
</div>

<div class="card">
  <div class="row" style="margin-top:0">
    <label class="muted" style="display:flex;align-items:center;gap:5px">
      <input type="checkbox" id="chkAll" style="width:auto"> 全选</label>
    <button class="ghost sm" id="btnBulkDel">删除选中</button>
    <select id="listSort" style="width:auto">
      <option value="new">最新</option><option value="old">最早</option>
      <option value="views">最多阅读</option><option value="likes">最多赞</option>
    </select>
    <label class="muted" style="display:flex;align-items:center;gap:5px">
      <input type="checkbox" id="onlyDrafts" style="width:auto"> 只看草稿</label>
  </div>
  <table style="margin-top:8px"><thead><tr>
    <th style="width:28px"></th><th>标题</th><th style="width:78px">状态</th>
    <th style="width:52px">浏览</th><th style="width:130px">操作</th></tr></thead>
    <tbody id="list"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody></table>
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
  var curId=0, revs=[];
  var bodyEl=document.getElementById('aBody'), hint=document.getElementById('aHint');

  /* ---------- 自动保存到本机 ---------- */
  var AS='art_autosave';
  function saveLocal(){
    try{
      localStorage.setItem(AS, JSON.stringify({
        id:curId, title:document.getElementById('aTitle').value,
        body:bodyEl.value, tags:document.getElementById('aTags').value,
        cover:document.getElementById('aCover').value, at:Date.now()
      }));
    }catch(e){}
  }
  bodyEl.addEventListener('input', function(){ saveLocal(); hint.textContent='有未保存改动'; });

  /* ---------- 实时预览（2026-11-18） ---------- */
  var prevEl = document.getElementById('mdPrev');
  var prevHint = document.getElementById('mdPrevHint');
  var prevTimer = null;
  function renderPrev(){
    if(!prevEl) return;
    var src = bodyEl.value || '';
    if(!src.trim()){ prevEl.innerHTML=''; return; }
    /* md2.js 是 defer，首次可能还没就绪：此时先不渲，等它加载后再补 */
    if(!window.MD || !window.MD.render){ prevHint.textContent='渲染层加载中…'; return; }
    try{
      /* 用 renderInto：它会打 data-md-src 标记，highlight.js 懒加载到齐后
         自动补一次带语法高亮的重渲（单用 render 不会补，代码块只有底色） */
      if(window.MD.renderInto){
        window.MD.renderInto(prevEl, src);
      } else {
        prevEl.innerHTML = window.MD.render(src);
        if(window.MD.decorate) window.MD.decorate(prevEl);
      }
      prevHint.textContent = window.MD.engine === 'markdown-it' ? '实时预览' : '预览（降级）';
    }catch(e){ prevHint.textContent = '渲染出错'; }
  }
  function schedulePrev(){
    clearTimeout(prevTimer);
    prevTimer = setTimeout(renderPrev, 180);   /* 防抖，别每键都重渲 */
  }
  bodyEl.addEventListener('input', schedulePrev);
  /* md2.js 上齐后补一次（defer 顺序 vs 本内联脚本） */
  if(document.readyState === 'loading'){
    document.addEventListener('DOMContentLoaded', renderPrev);
  } else { setTimeout(renderPrev, 0); }

  /* 分栏 / 编辑 / 预览 三态切换 */
  (function(){
    var wrap = document.getElementById('mdEditBody');
    var tabs = document.querySelectorAll('.md-tab');
    if(!wrap || !tabs.length) return;
    Array.prototype.forEach.call(tabs, function(t){
      t.addEventListener('click', function(){
        Array.prototype.forEach.call(tabs, function(x){ x.classList.remove('on'); });
        t.classList.add('on');
        var mode = t.dataset.mode || 'split';
        wrap.className = 'md-edit-body mode-' + mode;
        if(mode !== 'edit') renderPrev();
      });
    });
  })();

  setInterval(saveLocal, 3000);

  function restoreLocal(){
    try{
      var raw=localStorage.getItem(AS); if(!raw) return;
      var d=JSON.parse(raw); if(!d || !d.body) return;
      if(Date.now()-d.at > 7*86400000) return;
      if(confirm('发现本机未提交的草稿（'+new Date(d.at).toLocaleString()+'），要恢复吗？')){
        curId=d.id||0;
        document.getElementById('aTitle').value=d.title||'';
        bodyEl.value=d.body||'';
        document.getElementById('aTags').value=d.tags||'';
        document.getElementById('aCover').value=d.cover||'';
        hint.textContent='已恢复本机草稿';
      }
    }catch(e){}
  }

  function reset(){
    curId=0;
    ['aTitle','aSlug','aTags','aCover','aBody','aPubAt'].forEach(function(id){
      var el=document.getElementById(id); if(el) el.value='';
    });
    document.getElementById('aPin').checked=false;
    document.getElementById('aStatus').value='1';
    hint.textContent='未编辑';
    document.getElementById('revBox').style.display='none';
    try{ localStorage.removeItem(AS); }catch(e){}
  }
  document.getElementById('btnNew').addEventListener('click', reset);
  document.getElementById('clearPub').addEventListener('click', function(){
    document.getElementById('aPubAt').value='';
  });
  document.getElementById('btnExport').href='../api/articles.php?export=md&secret='+encodeURIComponent(SECRET);

  /* ---------- 保存 ---------- */
  document.getElementById('btnSave').addEventListener('click', function(){
    var title=document.getElementById('aTitle').value.trim();
    var bodyv=bodyEl.value;
    if(!title){ toast('标题不能为空'); return; }
    if(!bodyv.trim()){ toast('正文不能为空'); return; }
    var pa=document.getElementById('aPubAt').value;
    var payload={action:'save', title:title, body:bodyv,
      tags:document.getElementById('aTags').value.trim(),
      cover:document.getElementById('aCover').value.trim(),
      pinned:document.getElementById('aPin').checked?1:0,
      status:parseInt(document.getElementById('aStatus').value,10),
      publish_at: pa? pa.replace('T',' ')+':00' : ''};
    var slug=document.getElementById('aSlug').value.trim();
    if(curId>0) payload.id=curId;
    if(slug) payload.slug=slug;
    api('../api/articles.php',{method:'POST',body:JSON.stringify(payload)}).then(function(j){
      if(j.ok){ toast('已保存'); curId=j.id; try{localStorage.removeItem(AS);}catch(e){}; hint.textContent='已保存 '+new Date().toLocaleTimeString(); load(); }
      else { toast(j.error||'保存失败'); }
    });
  });

  /* ---------- 封面选择 ---------- */
  document.getElementById('pickCover').addEventListener('click', function(){
    fetch('../api/pub.php?type=files',{cache:'no-store'}).then(function(r){return r.json();}).then(function(d){
      var imgs=((d&&d.list)||[]).filter(function(x){ return /^(jpg|jpeg|png|webp|gif|avif)$/i.test(x.e||''); }).slice(0,24);
      var m=document.createElement('div');
      m.style.cssText='position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:99;display:flex;'
        +'align-items:center;justify-content:center;padding:20px';
      m.innerHTML='<div style="background:var(--s);border-radius:12px;padding:14px;max-width:560px;width:100%;max-height:80vh;overflow:auto">'
        +'<div style="font-size:13px;margin-bottom:8px">选择一个封面（点任意关闭）</div>'
        +'<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:8px">'
        + imgs.map(function(it){ return '<div data-c="'+it.c+'" style="cursor:pointer">'
          +'<img class="mini" style="width:100%!important;height:70px" src="/d/'+encodeURIComponent(it.c)+'" alt="">'
          +'<div class="muted" style="font-size:10px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(it.n||it.c)+'</div></div>'; }).join('')
        + '</div></div>';
      m.addEventListener('click', function(e){
        var t=e.target.closest('[data-c]');
        if(t){ document.getElementById('aCover').value=t.dataset.c; m.remove(); }
        else if(e.target===m){ m.remove(); }
      });
      document.body.appendChild(m);
    });
  });

  /* ---------- 列表 ---------- */
  function statusPill(st, pa){
    if(st===0) return '<span class="pill" style="color:#92400e;border-color:#fde68a;background:#fef3c7">草稿</span>';
    if(pa && new Date(pa.replace(' ','T')) > new Date())
      return '<span class="pill" style="color:#1d4ed8;border-color:#bfdbfe;background:#eff6ff">定时</span>';
    return '<span class="pill" style="color:#0a7d3b;border-color:#d0ecd9;background:#e9f7ef">已发布</span>';
  }
  function load(){
    var sort=document.getElementById('listSort').value;
    var drafts=document.getElementById('onlyDrafts').checked?'&drafts=1&only_drafts=1':'&drafts=1';
    api('../api/articles.php?page=1&limit=50&sort='+sort+drafts).then(function(d){
      var list=(d&&d.list)||[], tb=document.getElementById('list');
      if(!list.length){ tb.innerHTML='<tr><td colspan="5" class="muted">还没有文章</td></tr>'; return; }
      tb.innerHTML=list.map(function(it){
        return '<tr><td><input type="checkbox" class="pick" value="'+it.id+'" style="width:auto"></td>'
          + '<td><b>'+esc(it.title)+'</b><div class="muted">'+esc(it.excerpt).slice(0,60)+'</div></td>'
          + '<td>'+statusPill(it.status, it.publish_at)+'</td>'
          + '<td class="muted">'+(it.views||0)+'</td>'
          + '<td><button class="ghost sm" data-ed="'+it.id+'">编辑</button> '
          + '<button class="ghost sm" data-tg="'+it.id+'" data-st="'+it.status+'">'
          + (it.status===0?'发布':'草稿')+'</button> '
          + '<button class="ghost sm danger" data-del="'+it.id+'">删</button></td></tr>';
      }).join('');
      Array.prototype.forEach.call(tb.querySelectorAll('[data-ed]'),function(b){
        b.addEventListener('click',function(){ openArt(parseInt(b.dataset.ed,10)); }); });
      Array.prototype.forEach.call(tb.querySelectorAll('[data-tg]'),function(b){
        b.addEventListener('click',function(){
          api('../api/articles.php',{method:'POST',body:JSON.stringify({action:'publish',
            id:parseInt(b.dataset.tg,10), status: b.dataset.st==='0'?1:0})})
            .then(function(j){ if(j.ok){toast('已切换');load();} else toast(j.error||'失败'); });
        }); });
      Array.prototype.forEach.call(tb.querySelectorAll('[data-del]'),function(b){
        b.addEventListener('click',function(){
          if(!confirm('确定删除？')) return;
          api('../api/articles.php',{method:'POST',body:JSON.stringify({action:'del',id:parseInt(b.dataset.del,10)})})
            .then(function(j){ if(j.ok){toast('已删除');load();} else toast(j.error||'失败'); });
        }); });
    }).catch(function(){ toast('加载失败'); });
  }

  document.getElementById('listSort').addEventListener('change', load);
  document.getElementById('onlyDrafts').addEventListener('change', load);
  document.getElementById('chkAll').addEventListener('change', function(){
    var on=this.checked;
    Array.prototype.forEach.call(document.querySelectorAll('.pick'),function(c){ c.checked=on; });
  });
  document.getElementById('btnBulkDel').addEventListener('click', function(){
    var ids=Array.prototype.map.call(document.querySelectorAll('.pick:checked'),function(c){return parseInt(c.value,10);});
    if(!ids.length){ toast('没有选中项'); return; }
    if(!confirm('删除选中的 '+ids.length+' 篇？')) return;
    api('../api/articles.php',{method:'POST',body:JSON.stringify({action:'bulk_del',ids:ids})})
      .then(function(j){ if(j.ok){toast('已删除 '+j.deleted+' 篇');load();} else toast(j.error||'失败'); });
  });

  function openArt(id){
    api('../api/articles.php?drafts=1&limit=50').then(function(d){
      var it=((d&&d.list)||[]).filter(function(x){return x.id===id;})[0];
      if(!it){ toast('读取失败'); return; }
      fetch('../api/articles.php?slug='+encodeURIComponent(it.slug),{cache:'no-store'})
        .then(function(r){return r.json();}).then(function(j){
        if(!j.ok||!j.item){ toast('读取失败'); return; }
        var x=j.item;
        curId=x.id;
        document.getElementById('aTitle').value=x.title||'';
        bodyEl.value=x.body||'';
        document.getElementById('aTags').value=x.tags||'';
        document.getElementById('aCover').value=x.cover||'';
        document.getElementById('aSlug').value=x.slug||'';
        document.getElementById('aStatus').value=String(x.status||1);
        document.getElementById('aPubAt').value = x.publish_at ? x.publish_at.replace(' ','T').slice(0,16) : '';
        hint.textContent='编辑中：'+x.slug;
      });
    });
  }

  /* ---------- 预览链接（草稿也能发给别人看，7 天有效） ---------- */
  document.getElementById('btnPreview').addEventListener('click', function(){
    if(!curId){ toast('先保存一次'); return; }
    api('../api/articles.php',{method:'POST',body:JSON.stringify({action:'preview',id:curId})})
      .then(function(j){
        if(!j.ok){ toast(j.error||'失败'); return; }
        var full = location.origin + j.url;
        if(navigator.clipboard) navigator.clipboard.writeText(full)
          .then(function(){ alert('预览链接已复制（7 天有效）：\n' + full); },
                function(){ prompt('预览链接（7 天有效）：', full); });
        else prompt('预览链接（7 天有效）：', full);
      });
  });

  /* ---------- 修订 ---------- */
  document.getElementById('btnRev').addEventListener('click', function(){
    if(!curId){ toast('先打开一篇文章'); return; }
    api('../api/articles.php?revs='+curId).then(function(d){
      revs=(d&&d.list)||[];
      var box=document.getElementById('revBox'), listEl=document.getElementById('revList');
      box.style.display='block';
      if(!revs.length){ listEl.innerHTML='<div class="muted">还没有历史版本</div>'; return; }
      listEl.innerHTML=revs.map(function(r){
        return '<div style="padding:7px 0;border-top:1px solid #f4f2ea;display:flex;gap:8px;align-items:center">'
          +'<span class="muted" style="flex:none">'+esc(r.at)+'</span>'
          +'<span style="flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+esc(r.title)+'</span>'
          +'<button class="ghost sm" data-rv="'+r.id+'">恢复</button></div>';
      }).join('');
      Array.prototype.forEach.call(listEl.querySelectorAll('[data-rv]'),function(b){
        b.addEventListener('click',function(){
          if(!confirm('用这个版本覆盖当前内容？')) return;
          api('../api/articles.php',{method:'POST',body:JSON.stringify({action:'restore',rev:parseInt(b.dataset.rv,10)})})
            .then(function(j){ if(j.ok){toast('已恢复');openArt(curId);} else toast(j.error||'失败'); });
        });
      });
    });
  });

  reset();
  load();
  restoreLocal();
})();
</script>
