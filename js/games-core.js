/**
 * 游戏在线状态前端核心（MNGames）—— 从 index.html / games.html 抽取的公共实现
 *
 * 重构说明（2026-11-01）：
 *   这段代码原本在两处各存一份，14553 个字符完全相同（重复率 100%）。
 *   任何改动都要改两遍，极易漏（此前修 bug 正因如此踩过坑）。
 *   现抽成本文件，两边共用。
 *
 * 用法：
 *   <script src="js/games-core.js?v=NN"></script>
 *   window.MNGames.bootstrap({listId: 'gameStatusList'});  // 初始化 + 首拉
 *   window.MNGames.gsLoad();                              // 轮询
 *
 * 暴露：gsCss, gsEsc, gsNorm, gsFriend, gsSortKeys, gsDetail, gsSub, gsListHtml, gsRender, gsSaveOrder, gsMove, gsFetchPool, gsModal, gsClaim, gsBind, gsLoad
 * 注意：各页面的「轮询节奏」不同（index 只在游戏 tab 拉；games 页始终拉），
 *       这部分留在各页面自己控制，不进本文件。
 */
(function (global) {
/* ===== 共享状态（原本散落在两个页面的全局作用域里，抽取后必须搬进本模块）===== */
var GS_LIST_ID = 'gameStatusList';   /* 默认；bootstrap({listId}) 会用本页的值覆盖 */
var GS_ORDER = null;                 /* 管理员自定义的游戏顺序 */
var GS_ADMIN = false;                /* 当前是否管理员（影响排序/编辑能力）*/
var GS_GAMES = null;                 /* 游戏清单（含 id/link 类型）*/
var GS_LAST = null;                  /* 上次渲染用的 providers 快照 */
var GS_POOL = {};                    /* 一次性链接池缓存 */


function gsCss(){
  if(document.getElementById('gs-css'))return;
  var st=document.createElement('style');st.id='gs-css';
  st.textContent=
  '.gs-item{border:1px solid var(--line,#e5e3da);border-radius:10px;background:var(--surface,#fff);margin-bottom:8px;overflow:hidden}'
  +'.gs-dot.gs-stale{background:#b0ada4;box-shadow:none}'
  +'.gs-state-stale{color:#9a978e;font-style:italic}'
  +'.gs-row{display:flex;align-items:center;gap:9px;width:100%;padding:10px 12px 8px;border:0;background:transparent;font:inherit;color:inherit;text-align:left;cursor:pointer}'
  +'.gs-row[disabled]{cursor:default}'
  +'.gs-dot{width:9px;height:9px;border-radius:50%;flex:none;background:#9ca3af}'
  +'.gs-dot.on{background:#22c55e;box-shadow:0 0 0 3px rgba(34,197,94,.18)}'
  +'.gs-name{font-weight:600;font-size:13.5px}'
  +'.gs-state{color:var(--muted,#8a877e);font-size:12.5px;margin-left:auto}'
  +'.gs-chev{font-size:11px;color:var(--muted,#8a877e);transition:transform .2s}'
  +'.gs-item.open .gs-chev{transform:rotate(180deg)}'
  +'.gs-sub{display:flex;align-items:center;gap:6px;padding:0 12px 9px 30px;font-size:12.5px;color:var(--muted,#8a877e);cursor:pointer;background:transparent;border:0;width:100%;text-align:left;font-family:inherit;text-decoration:none;flex-wrap:wrap}'
  +'.gs-sub:hover{color:var(--brand-700,#0a7d3b)}'
  +'.gs-sub b{color:var(--ink,#26251f);font-weight:600;font-variant-numeric:tabular-nums}'
  +'.gs-btn{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:999px;border:1px solid var(--brand-100,#d0ecd9);background:var(--brand-50,#e9f7ef);color:var(--brand-700,#0a7d3b);font-size:12px;cursor:pointer;font-family:inherit}'
  +'.gs-btn:hover{filter:brightness(.96)}'
  +'.gs-btn[disabled]{opacity:.55;cursor:default}'
  +'.gs-btn.ghost{background:transparent;border-color:var(--line,#e5e3da);color:var(--muted,#8a877e)}'
  +'.gs-linkurl{width:100%;margin-top:4px;padding:6px 8px;border:1px dashed var(--brand-100,#d0ecd9);border-radius:8px;background:var(--brand-50,#e9f7ef);font-size:11.5px;word-break:break-all;color:var(--brand-700,#0a7d3b);text-decoration:none;display:none}'
  +'.gs-detail{display:none;border-top:1px dashed var(--line,#e5e3da);padding:8px 12px;font-size:12.5px}'
  +'.gs-item.open .gs-detail{display:block}'
  +'.gs-detail-txt{color:var(--muted,#8a877e)}'
  +'.gs-mt{display:flex;align-items:center;gap:8px;padding:4px 0}'
  +'.gs-mt+.gs-mt{border-top:1px solid var(--line,#f0eee6)}'
  +'.gs-mt-r{width:20px;height:20px;border-radius:5px;color:#fff;font-size:11px;display:flex;align-items:center;justify-content:center;flex:none}'
  +'.gs-mt-r.w{background:#22c55e}.gs-mt-r.l{background:#94a3b8}'
  +'.gs-mt-h{font-weight:600;min-width:52px}'
  +'.gs-mt-k{font-variant-numeric:tabular-nums}'
  +'.gs-mt-m{color:var(--muted,#8a877e);margin-left:auto}'
  +'.gs-mt-t{color:var(--muted,#8a877e);font-size:11px;min-width:70px;text-align:right}'
  +'.gs-mv{display:flex;gap:2px;margin-left:6px}'
  +'.gs-mv button{width:20px;height:20px;border:1px solid var(--line,#e5e3da);border-radius:5px;background:var(--surface2,#faf9f5);color:var(--muted,#8a877e);font-size:11px;line-height:1;cursor:pointer;padding:0}'
  +'.gs-mv button:hover{color:var(--brand-700,#0a7d3b);border-color:var(--brand-700,#0a7d3b)}'
  +'#gsBar{border:0;background:transparent;padding:0;flex-direction:column;align-items:stretch;margin:0 0 10px}'
  +'.gs-modal{position:fixed;inset:0;background:rgba(30,28,22,.45);display:none;align-items:center;justify-content:center;z-index:99;padding:16px}'
  +'.gs-modal.on{display:flex}'
  +'.gs-card{background:var(--surface,#fff);border-radius:14px;padding:18px;width:100%;max-width:340px;box-shadow:0 12px 40px rgba(0,0,0,.18)}'
  +'.gs-card h3{margin:0 0 4px;font-size:15px}'
  +'.gs-card p.tip{margin:0 0 12px;font-size:12px;color:var(--muted,#8a877e);line-height:1.5}'
  +'.gs-card label{display:block;font-size:12px;color:var(--muted,#8a877e);margin:8px 0 3px}'
  +'.gs-card input,.gs-card textarea{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line,#e5e3da);border-radius:8px;font:inherit;font-size:13px;background:var(--surface2,#faf9f5);color:var(--ink,#26251f)}'
  +'.gs-card textarea{resize:vertical;min-height:54px}'
  +'.gs-card .row{display:flex;gap:8px;margin-top:14px}'
  +'.gs-card .row button{flex:1;padding:9px 0;border-radius:9px;border:1px solid var(--line,#e5e3da);background:transparent;font:inherit;font-size:13px;cursor:pointer;color:var(--ink,#26251f)}'
  +'.gs-card .row button.pri{background:var(--brand-600,#12a150);border-color:var(--brand-600,#12a150);color:#fff;font-weight:600}'
  +'.gs-card .row button[disabled]{opacity:.6;cursor:default}'
  +'.gs-err{color:#dc2626;font-size:12px;margin-top:8px;min-height:16px}';
  document.head.appendChild(st);
}
function gsEsc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){
  return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function gsNorm(s){return String(s||'').replace(/\s+/g,'').toLowerCase();}
function gsFriend(label){
  if(!GS_GAMES)return null;
  var l=gsNorm(label),i,g,n;
  for(i=0;i<GS_GAMES.length;i++){g=GS_GAMES[i];if(gsNorm(g.name)===l)return g;}
  for(i=0;i<GS_GAMES.length;i++){g=GS_GAMES[i];n=gsNorm(g.name);
    if(n&&l&&(n.indexOf(l)>=0||l.indexOf(n)>=0))return g;}
  return null;
}
function gsSortKeys(ps){
  var keys=Object.keys(ps||{}).filter(function(k){return ps[k]&&ps[k].status!=='disabled';});
  var rank={};
  if(GS_ORDER)GS_ORDER.forEach(function(lbl,i){rank[gsNorm(lbl)]=i;});
  keys.sort(function(a,b){
    var A=ps[a],B=ps[b],la=A.label||a,lb=B.label||b;
    var ra=gsNorm(la) in rank?rank[gsNorm(la)]:-1;
    var rb=gsNorm(lb) in rank?rank[gsNorm(lb)]:-1;
    if(ra>=0&&rb>=0)return ra-rb;
    if(ra>=0)return -1;
    if(rb>=0)return 1;
    var oa=!!(A.data&&A.data.online),ob=!!(B.data&&B.data.online);
    if(oa!==ob)return oa?-1:1;
    try{return la.localeCompare(lb,'zh-Hans-CN');}catch(e){return la<lb?-1:(la>lb?1:0);}
  });
  return keys;
}
function gsDetail(p){
  var d=p.data||{},m=d.matches||[];
  if(m.length){
    var html='<div class="gs-detail">';
    m.slice(0,8).forEach(function(x){
      html+='<div class="gs-mt"><span class="gs-mt-r '+(x.win?'w':'l')+'">'+(x.win?'胜':'负')+'</span>'
        +'<span class="gs-mt-h">'+gsEsc(x.hero||'')+'</span>'
        +'<span class="gs-mt-k">'+gsEsc(x.kda||'')+'</span>'
        +'<span class="gs-mt-m">'+gsEsc(x.mode||'')+'</span>'
        +'<span class="gs-mt-t">'+gsEsc(x.time||'')+'</span></div>';
    });
    return html+'</div>';
  }
  var extra=[];
  if(d.chips&&d.chips.length)extra.push(d.chips.map(gsEsc).join(' · '));
  if(p.updated)extra.push('最近上报 '+gsEsc(p.updated));
  return extra.length?'<div class="gs-detail gs-detail-txt">'+extra.join(' — ')+'</div>':'';
}
function gsSub(g){
  if(!g)return '';
  if(g.type==='link'){
    var info=GS_POOL[g.name]||{};
    var left=info.pool_left|0, mine=info.my_link||'';
    var h='<div class="gs-sub">';
    if(mine){
      h+='<span>🎫 你的邀请链接（仅此一条，别转发）：</span>'
        +'<a class="gs-linkurl" style="display:block" href="'+gsEsc(mine)+'" target="_blank" rel="noopener">'+gsEsc(mine)+'</a>';
    }else if(left>0){
      h+='<button type="button" class="gs-btn" data-act="claim" data-game="'+gsEsc(g.name)+'">🎫 领取邀请链接（剩 '+left+' 条）</button>'
        +'<button type="button" class="gs-btn ghost" data-act="ask" data-game="'+gsEsc(g.name)+'">🙋 求加</button>';
    }else{
      h+='<button type="button" class="gs-btn" data-act="ask" data-game="'+gsEsc(g.name)+'">🙋 链接没了？留名求加</button>';
    }
    return h+'</div>';
  }
  return '<button type="button" class="gs-sub" data-copy="'+gsEsc(g.value)+'">👤 '+gsEsc(g.name)+' ID：<b>'+gsEsc(g.value)+'</b> · 点复制</button>';
}
function gsListHtml(ps){
  var keys=gsSortKeys(ps);
  if(!keys.length)return '<p style="text-align:center;padding:24px 0;margin:0;color:var(--muted,#8a877e)">状态即将上线…</p>';
  var wrap=document.getElementById(GS_LIST_ID),open={};
  if(wrap){[].forEach.call(wrap.querySelectorAll('.gs-item.open'),function(el){open[el.getAttribute('data-k')]=1;});}
  var html='';
  keys.forEach(function(k,idx){
    var p=ps[k],d=p.data||{},on=!!d.online,det=gsDetail(p),f=gsFriend(p.label||k);
    var st=p.status||'',stale=(st==='stale'||st==='disabled'),stateTxt=stale?'未连接':(d.online_text||(on?'在线':'离线'));
    var mv='';
    if(GS_ADMIN){
      mv='<span class="gs-mv"><button type="button" data-mv="up" data-i="'+idx+'"'+(idx===0?' disabled':'')+'>↑</button>'
        +'<button type="button" data-mv="down" data-i="'+idx+'"'+(idx===keys.length-1?' disabled':'')+'>↓</button></span>';
    }
    html+='<div class="gs-item'+(open[k]?' open':'')+'" data-k="'+gsEsc(k)+'">'
      +'<button type="button" class="gs-row"'+(det?'':' disabled')+'>'
      +'<span class="gs-dot'+(on?' on':'')+(stale?' gs-stale':'')+'"></span>'
      +'<span class="gs-name">'+gsEsc(p.label||k)+'</span>'
      +'<span class="gs-state'+(stale?' gs-state-stale':'')+'">'+gsEsc(stateTxt)+'</span>'
      +(det?'<span class="gs-chev">▾</span>':'')+mv
      +'</button>'
      +gsSub(f)+det+'</div>';
  });
  return html;
}
function gsRender(ps){GS_LAST=ps;var w=document.getElementById(GS_LIST_ID);if(!w)return;w.hidden=false;w.innerHTML=gsListHtml(ps);if(window.MNCommon&&MNCommon.bindCopyButtons)MNCommon.bindCopyButtons(w);}
function gsSaveOrder(labels){
  GS_ORDER=labels;
  fetch('api/gs_sort.php',{method:'POST',credentials:'same-origin',
    headers:{'Content-Type':'application/json'},
    body:JSON.stringify({order:labels})}).catch(function(){});
}
function gsMove(i,dir){
  var ps=GS_LAST;if(!ps)return;
  var keys=gsSortKeys(ps);
  var j=dir==='up'?i-1:i+1;
  if(j<0||j>=keys.length)return;
  var t=keys[i];keys[i]=keys[j];keys[j]=t;
  gsSaveOrder(keys.map(function(k){return ps[k].label||k;}));
  gsRender(ps);
}
function gsFetchPool(names){
  names.forEach(function(n){
    if(GS_POOL[n]&&GS_POOL[n].ts+120000>Date.now())return;
    fetch('api/friend.php?game='+encodeURIComponent(n)+'&_='+Date.now(),{cache:'no-store'})
      .then(function(r){return r.ok?r.json():null;})
      .then(function(j){if(j&&j.ok){j.ts=Date.now();GS_POOL[n]=j;gsRender(GS_LAST);}})
      .catch(function(){});
  });
}
/* ---------- 求加表单 ---------- */
function gsModal(game){
  var old=document.getElementById('gsModal');if(old)old.remove();
  var d=document.createElement('div');d.className='gs-modal on';d.id='gsModal';
  d.innerHTML='<div class="gs-card"><h3>想加「'+gsEsc(game)+'」好友？</h3>'
    +'<p class="tip">号主会收到邮件通知（<b>没看到就去垃圾箱/拦截箱找找</b>），看到后来加你～</p>'
    +'<label>你的游戏昵称 *</label><input id="gsNick" maxlength="24" placeholder="游戏里显示的名字">'
    +'<label>联系方式（选填，QQ/微信/邮箱）</label><input id="gsContact" maxlength="40" placeholder="方便号主找到你">'
    +'<label>留言（选填）</label><textarea id="gsMsg" maxlength="120" placeholder="想说的话…"></textarea>'
    +'<div class="gs-err" id="gsErr"></div>'
    +'<div class="row"><button id="gsCancel">取消</button><button class="pri" id="gsSend">发送申请</button></div></div>';
  document.body.appendChild(d);
  function close(){d.remove();}
  d.addEventListener('click',function(e){if(e.target===d||e.target.id==='gsCancel')close();});
  document.getElementById('gsSend').addEventListener('click',function(){
    var nick=document.getElementById('gsNick').value.trim();
    var err=document.getElementById('gsErr');
    if(!nick){err.textContent='昵称必填';return;}
    var btn=this;btn.disabled=true;err.textContent='';
    fetch('api/friend.php',{method:'POST',headers:{'Content-Type':'application/json'},
      body:JSON.stringify({action:'request',game:game,nickname:nick,
        contact:document.getElementById('gsContact').value.trim(),
        msg:document.getElementById('gsMsg').value.trim()})})
    .then(function(r){return r.json();})
    .then(function(j){
      btn.disabled=false;
      if(j&&j.ok){
        d.querySelector('.gs-card').innerHTML='<h3>✓ 已送达</h3><p class="tip">等号主上线加你。TA 会收到邮件（提醒过 TA 翻垃圾箱）。</p><div class="row"><button class="pri" onclick="document.getElementById(\'gsModal\').remove()">好</button></div>';
        if(window.MNCommon&&MNCommon.toast)MNCommon.toast('申请已发送 ✓');
      }else{err.textContent=(j&&j.msg)||'提交失败，稍后再试';btn.disabled=false;}
    }).catch(function(){err.textContent='网络异常';btn.disabled=false;});
  });
}
function gsClaim(game,btn){
  btn.disabled=true;
  fetch('api/friend.php',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({action:'claim',game:game})})
  .then(function(r){return r.json();})
  .then(function(j){
    btn.disabled=false;
    if(j&&j.ok&&j.url){
      GS_POOL[game]={pool_left:Math.max(0,(GS_POOL[game]||{}).pool_left-1),my_link:j.url,ts:0};
      gsRender(GS_LAST);
      if(window.MNCommon&&MNCommon.toast)MNCommon.toast('链接已发放，点开即用 ✓');
    }else{
      if(window.MNCommon&&MNCommon.toast)MNCommon.toast((j&&j.msg)||'链接已领完，试试求加');
      GS_POOL[game]=GS_POOL[game]||{};GS_POOL[game].pool_left=0;
      gsFetchPool([game]);
    }
  }).catch(function(){btn.disabled=false;});
}
function gsBind(){
  var w=document.getElementById(GS_LIST_ID);
  if(!w||w.getAttribute('data-gsbound'))return;
  w.setAttribute('data-gsbound','1');
  w.addEventListener('click',function(e){
    var t=e.target;if(!t||!t.closest)return;
    var mv=t.closest('[data-mv]');
    if(mv){e.preventDefault();e.stopPropagation();gsMove(parseInt(mv.getAttribute('data-i'),10),mv.getAttribute('data-mv'));return;}
    var act=t.closest('[data-act]');
    if(act){e.preventDefault();e.stopPropagation();
      var g=act.getAttribute('data-game');
      if(act.getAttribute('data-act')==='ask')gsModal(g);else gsClaim(g,act);
      return;}
    var btn=t.closest('.gs-row');
    if(btn&&!btn.disabled)btn.parentNode.classList.toggle('open');
  });
}
function gsLoad(){
  gsCss();gsBind();
  var f1=fetch('api/game_status.json?_='+Date.now(),{cache:'no-store'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});
  var f2=GS_GAMES?Promise.resolve(null):fetch('api/games.php',{cache:'no-store'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});
  var f3=fetch('api/gs_sort.php',{credentials:'same-origin'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;});
  Promise.all([f1,f2,f3]).then(function(res){
    if(res[1]&&res[1].list)GS_GAMES=res[1].list;
    if(res[2]){GS_ADMIN=!!res[2].authed;GS_ORDER=(res[2].order&&res[2].order.length)?res[2].order:null;}
    gsRender(res[0]&&res[0].providers);
    if(GS_GAMES){
      var links=GS_GAMES.filter(function(g){return g.type==='link';}).map(function(g){return g.name;});
      var names=(res[0]&&res[0].providers)?gsSortKeys(res[0].providers).map(function(k){return res[0].providers[k].label||k;}):[];
      var hit=names.filter(function(n){return links.indexOf(n)>=0;});
      if(hit.length)gsFetchPool(hit);
    }
  });
}


  /* ===== GS-SSE：状态一变立刻重绘（上报后 <1 秒可见）=====
     SSE 失败或不可用时，调用方的 15 秒轮询仍在兜底 */
  var sse = null, sseFail = 0;
  function gsStream(){
    if (sse || sseFail >= 3 || !window.EventSource) return;
    try {
      sse = new EventSource('api/gs_stream.php');
    } catch (e) { sseFail++; return; }
    sse.onmessage = function(ev){
      sseFail = 0;
      try {
        var d = JSON.parse(ev.data);
        if (d && d.providers) {
          gsRender(d.providers);
          if (GS_GAMES) {
            var links = GS_GAMES.filter(function(g){ return g.type === 'link'; }).map(function(g){ return g.name; });
            var names = gsSortKeys(d.providers).map(function(k){ return d.providers[k].label || k; });
            var hit = names.filter(function(n){ return links.indexOf(n) >= 0; });
            if (hit.length) gsFetchPool(hit);
          }
        }
      } catch (e2) {}
    };
    sse.onerror = function(){
      /* EventSource 自己会重连；连续失败 3 次就放弃，纯靠轮询 */
      sseFail++;
      if (sseFail >= 3 && sse) { try { sse.close(); } catch (e3) {} sse = null; }
    };
    document.addEventListener('visibilitychange', function(){
      if (document.hidden) { return; }
      if (!sse && sseFail < 3) { gsStream(); } else { gsLoad(); }
    });
  }

/* ===== 初始化入口（原来的 gsCss();gsBind();gsLoad(); 由调用方触发）===== */
global.MNGames = {
  gsLoad: gsLoad, gsStream: gsStream,
  gsRender: gsRender,
  bootstrap: function (opt) {
    opt = opt || {};
    if (opt.listId) { GS_LIST_ID = opt.listId; }
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { gsCss(); gsBind(); gsLoad(); gsStream(); });
    } else {
      gsCss(); gsBind(); gsLoad(); gsStream();
    }
  }
};
})(window);
