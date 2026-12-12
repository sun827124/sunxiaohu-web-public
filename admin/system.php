<?php
/**
 * 后台 · 服务器状态（仅管理员）
 * 数据源：/api/sys_stat.php（cron 每分钟采集）
 */
require __DIR__ . '/page_head.php';
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('服务器状态 · 数字名片后台', adm_style_system()); ?>
<p><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'system'; include __DIR__ . '/nav.php'; ?>

<div class="hd">
  <div><h1>🖥️ 服务器状态</h1><p class="sub" id="meta">加载中…</p></div>
  <div class="ctrl">
    <select id="auto"><option value="0">不自动刷新</option><option value="10" selected>10 秒</option><option value="30">30 秒</option><option value="60">60 秒</option></select>
    <button class="pri" id="reload">刷新</button>
  </div>
</div>
<div id="root"></div>
</div>
<script>
(function(){
'use strict';
var $=function(s){return document.querySelector(s)},timer=null;
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
function fmtBytes(n){if(!n&&n!==0)return '-';var u=['B','KB','MB','GB','TB'],i=0;n=Math.abs(n);while(n>=1024&&i<u.length-1){n/=1024;i++;}return (n<10&&i>0?n.toFixed(1):Math.round(n))+' '+u[i];}
function pct(v){return Math.max(0,Math.min(100,Number(v)||0));}
function barCls(p){return p>=90?'b':(p>=70?'w':'');}
function gauge(title,val,unit,p,extra){
  return '<div class="card"><h2>'+esc(title)+(extra?'<span class="pill">'+esc(extra)+'</span>':'')+'</h2>'
   +'<div class="big">'+esc(val)+' <small>'+esc(unit||'')+'</small></div>'
   +'<div class="bar"><i class="'+barCls(p)+'" style="width:'+pct(p)+'%"></i></div></div>';
}
function spark(id,arr,color,label){
  return '<div class="sec"><h3>'+esc(label)+' <span class="spark" id="sp-'+id+'"></span></h3>'
   +'<canvas id="'+id+'" height="120"></canvas></div>';
}
function drawLine(id,arr,color,maxHint){
  var c=document.getElementById(id);if(!c||!arr||!arr.length)return;
  var dpr=window.devicePixelRatio||1,w=c.clientWidth||600,h=120;
  c.width=w*dpr;c.height=h*dpr;
  var x=c.getContext('2d');x.scale(dpr,dpr);x.clearRect(0,0,w,h);
  var mx=Math.max.apply(null,arr),mn=Math.min.apply(null,arr);
  if(maxHint&&maxHint>mx)mx=maxHint;
  if(mx===mn)mx=mn+1;
  var pad=6,bw=w-pad*2,bh=h-pad*2;
  x.strokeStyle='#f0eee6';x.lineWidth=1;
  for(var g=1;g<=3;g++){var yy=pad+bh*g/4;x.beginPath();x.moveTo(pad,yy);x.lineTo(w-pad,yy);x.stroke();}
  x.beginPath();
  for(var i=0;i<arr.length;i++){
    var px=pad+bw*(arr.length===1?0.5:i/(arr.length-1));
    var py=pad+bh*(1-(arr[i]-mn)/(mx-mn));
    if(i===0)x.moveTo(px,py);else x.lineTo(px,py);
  }
  x.strokeStyle=color;x.lineWidth=1.8;x.lineJoin='round';x.stroke();
  x.lineTo(w-pad,h-pad);x.lineTo(pad,h-pad);x.closePath();
  x.fillStyle=color.replace('rgb','rgba').replace(')',',.10)');x.fill();
  var lab=document.getElementById('sp-'+id);
  if(lab)lab.textContent='当前 '+arr[arr.length-1]+' · 峰值 '+mx.toFixed(1)+' · 最低 '+mn.toFixed(1)+' · '+arr.length+' 个采样点';
}
function render(d){
  var r=$('#root');
  if(!d||!d.ok){r.innerHTML='<div class="err">读取失败：'+esc((d&&(d.error||d.msg))||'未知错误')+'</div>';return;}
  var c=d.cpu||{},m=d.mem||{},n=d.net||{},p=d.proc||{},sy=d.sys||{},ce=d.cert||{},st=d.site||{};
  var h='';
  if(d.stale)h+='<div class="err stale">⚠ 数据已 '+Math.round((d.age_sec||0)/60)+' 分钟未更新，采集器可能异常。</div>';

  h+='<div class="grid">';
  h+=gauge('CPU 使用率',c.used,'%',c.used,(c.cores||0)+' 核');
  h+=gauge('内存',m.used_mb,' / '+(m.total_mb||0)+' MB',m.pct);
  h+=gauge('Swap',m.swap_used_mb,' / '+(m.swap_total_mb||0)+' MB',m.swap_pct||0);
  h+=gauge('系统负载 (1m)',c.load1,'',Math.min((c.load1||0)/(c.cores||1)*100,100),(c.load5||0)+' / '+(c.load15||0));
  h+='</div>';

  h+='<div class="sec"><h3>💾 磁盘</h3><table><tr><th>挂载点</th><th>设备</th><th>已用</th><th>总量</th><th>可用</th><th>使用率</th><th>inode</th></tr>';
  (d.disk||[]).forEach(function(x){
    h+='<tr><td><b>'+esc(x.mount)+'</b></td><td class="mono" style="color:var(--m)">'+esc(x.dev)+'</td>'
     +'<td class="mono">'+esc(x.used)+'</td><td class="mono">'+esc(x.size)+'</td><td class="mono">'+esc(x.avail)+'</td>'
     +'<td style="min-width:110px"><div class="bar" style="margin:0"><i class="'+barCls(x.pct)+'" style="width:'+pct(x.pct)+'%"></i></div><span class="mono" style="font-size:11px;color:var(--m)">'+x.pct+'%</span></td>'
     +'<td class="mono">'+(x.inode_pct||0)+'%</td></tr>';
  });
  h+='</table></div>';

  h+='<div class="two">';
  h+='<div class="sec"><h3>🌐 网络 <span class="pill">'+esc(n.nic||'-')+'</span></h3>'
   +'<div class="kv"><span>下行速率</span><b class="mono">'+fmtBytes(n.rx_rate)+'/s</b></div>'
   +'<div class="kv"><span>上行速率</span><b class="mono">'+fmtBytes(n.tx_rate)+'/s</b></div>'
   +'<div class="kv"><span>累计接收</span><b class="mono">'+fmtBytes(n.rx_total)+'</b></div>'
   +'<div class="kv"><span>累计发送</span><b class="mono">'+fmtBytes(n.tx_total)+'</b></div>'
   +'<div class="kv"><span>已建立连接</span><b class="mono">'+(n.established||0)+'</b></div>'
   +'<div class="kv"><span>监听端口</span><b class="mono">'+(n.listening||0)+'</b></div></div>';
  h+='<div class="sec"><h3>⚙️ 系统 / 证书</h3>'
   +'<div class="kv"><span>运行时长</span><b>'+esc(sy.uptime||'-')+'</b></div>'
   +'<div class="kv"><span>内核</span><b class="mono" style="font-size:11.5px">'+esc(sy.kernel||'-')+'</b></div>'
   +'<div class="kv"><span>系统</span><b style="font-size:11.5px">'+esc(sy.os||'-')+'</b></div>'
   +'<div class="kv"><span>CPU 型号</span><b style="font-size:11px;max-width:60%;text-align:right">'+esc(c.model||'-')+'</b></div>'
   +'<div class="kv"><span>HTTPS 证书</span><b>'+(ce.days_left>=0?'<span class="tag '+(ce.days_left<14?'off':'on')+'">剩 '+ce.days_left+' 天</span>':'-')+'</b></div>'
   +'<div class="kv"><span>进程总数</span><b class="mono">'+(p.count||0)+'</b></div></div>';
  h+='</div>';

  h+='<div class="sec"><h3>🧩 服务状态</h3><div style="display:flex;flex-wrap:wrap;gap:6px">';
  (d.services||[]).forEach(function(s){
    h+='<span class="tag '+(s.state==='active'?'on':'off')+'">'+esc(s.name)+' · '+esc(s.state)+'</span>';
  });
  h+='</div></div>';

  h+='<div class="sec"><h3>🔥 资源占用 TOP 进程</h3><div class="two"><div>';
  h+='<table><tr><th colspan="3">按 CPU</th></tr>';
  ((p.top_cpu)||[]).forEach(function(x){h+='<tr><td>'+esc(x.name)+'</td><td class="mono" style="text-align:right;color:#0a7d3b">'+x.cpu+'%</td><td class="mono" style="text-align:right;color:var(--m)">'+x.mem+'%</td></tr>';});
  h+='</table></div><div>';
  h+='<table><tr><th colspan="3">按内存</th></tr>';
  ((p.top_mem)||[]).forEach(function(x){h+='<tr><td>'+esc(x.name)+'</td><td class="mono" style="text-align:right;color:#0a7d3b">'+x.mem+'%</td><td class="mono" style="text-align:right;color:var(--m)">'+x.cpu+'%</td></tr>';});
  h+='</table></div></div></div>';

  h+='<div class="sec"><h3>📊 站点业务</h3><div class="grid" style="margin:0">'
   +'<div class="card"><h2>今日访问</h2><div class="big">'+(st.pv_today||0)+' <small>次</small></div></div>'
   +'<div class="card"><h2>累计访问</h2><div class="big">'+(st.pv_total||0)+' <small>次</small></div></div>'
   +'<div class="card"><h2>公开留言</h2><div class="big">'+(st.comments||0)+' <small>条</small></div></div>'
   +'<div class="card"><h2>待处理加好友</h2><div class="big">'+(st.friend_pending||0)+' <small>人</small></div></div>'
   +'<div class="card"><h2>光遇链接库存</h2><div class="big">'+(st.link_pool_left||0)+' <small>条</small></div></div>'
   +'</div></div>';

  var hh=d.history||{};
  h+=spark('sp_cpu',(hh.cpu||[]).length?null:0,'rgb(18,161,80)','📈 CPU 历史（每分钟）');
  h+=spark('sp_mem',null,'rgb(37,99,235)','📉 内存历史');
  h+=spark('sp_load',null,'rgb(180,83,9)','⚖️ 负载历史');
  r.innerHTML=h;
  drawLine('sp_cpu',hh.cpu||[],'rgb(18,161,80)',100);
  drawLine('sp_mem',hh.mem||[],'rgb(37,99,235)',100);
  drawLine('sp_load',hh.load||[],'rgb(180,83,9)',null);
  $('#meta').innerHTML='采集时间 '+esc(d.ts)+' · 每 1 分钟自动采集 · 本页仅管理员可见';
}
function load(){
  fetch('/api/sys_stat.php?_='+Date.now(),{credentials:'same-origin'})
   .then(function(r){return r.json();}).then(render)
   .catch(function(){render({ok:false,error:'网络异常'});});
}
function setup(){
  load();
  $('#reload').addEventListener('click',load);
  $('#auto').addEventListener('change',function(){
    if(timer){clearInterval(timer);timer=null;}
    var s=parseInt(this.value,10);
    if(s>0)timer=setInterval(load,s*1000);
  });
  var ev=window.matchMedia('(prefers-reduced-motion: reduce)');
  if(!ev.matches)timer=setInterval(load,10000);
  window.addEventListener('resize',function(){
    var d=last;if(!d)return;
    var hh=d.history||{};
    drawLine('sp_cpu',hh.cpu||[],'rgb(18,161,80)',100);
    drawLine('sp_mem',hh.mem||[],'rgb(37,99,235)',100);
    drawLine('sp_load',hh.load||[],'rgb(180,83,9)',null);
  });
}
var last=null;
var _render=render;
render=function(d){last=d;_render(d);};
setup();
})();
</script><script>/* RT-BAR：默认手动 */window.RT_MODE='none';window.RT_SEC_DEFAULT=300;window.RT_NOTE='本页自带定时刷新（见上方选择器）';</script>
</body></html>
