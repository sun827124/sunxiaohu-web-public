<?php
/**
 * 后台 · 邮箱管理
 * 建号 / 改密码 / 改显示名 / 改邮箱地址 / 删号
 * 写入经 api/mail_admin.php → sudoers 白名单 → root 脚本（参数走 stdin，不进进程列表）
 */
$ADM_SECRET = true;
require __DIR__ . '/page_head.php';

$boxes = array();
$LIST = dirname(__DIR__) . '/private/mail_boxes.json';
if (is_readable($LIST)) {
    $j = json_decode((string) @file_get_contents($LIST), true);
    if (is_array($j)) { $boxes = $j; }
}
?><?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('邮箱管理 · 后台', null, adm_style_mail()); ?>
<?php $ADM_NAV_CUR = 'mail'; include __DIR__ . '/nav.php'; ?>
<h1>邮箱管理</h1>

<div class="card" data-rt="boxes">
  <div class="muted" style="margin-bottom:10px">
    本机自建邮箱（域名 <b>sunxiaohu.top</b>）。网页登录
    <a href="https://mail.sunxiaohu.top" target="_blank" rel="noopener">mail.sunxiaohu.top</a>；
    客户端 IMAP <span class="mono">mail.sunxiaohu.top:993</span>、
    SMTP <span class="mono">mail.sunxiaohu.top:465</span>。
  </div>
  <table class="tbl">
    <tr><th>邮箱</th><th>显示名</th><th style="width:236px">操作</th></tr>
    <?php if (!$boxes): ?>
      <tr><td colspan="3" class="muted">没有邮箱</td></tr>
    <?php else: foreach ($boxes as $b): $u = htmlspecialchars($b['username']); ?>
      <tr>
        <td><?= $u ?></td>
        <td><input data-nm="<?= $u ?>" value="<?= htmlspecialchars($b['name'] ?? '') ?>" style="width:100%"></td>
        <td style="white-space:nowrap">
          <span style="display:inline-flex;gap:5px;flex-wrap:wrap">
            <button class="gray sm" data-act="passwd" data-e="<?= $u ?>">改密码</button>
            <button class="gray sm" data-act="setname" data-e="<?= $u ?>">存名</button>
            <button class="gray sm" data-act="rename" data-e="<?= $u ?>">改地址</button>
            <button class="gray sm danger" data-act="delete" data-e="<?= $u ?>">删号</button>
          </span>
        </td>
      </tr>
    <?php endforeach; endif; ?>
  </table>
</div>

<div class="card">
  <div style="font-weight:600;font-size:13.5px;margin-bottom:8px">➕ 新建邮箱</div>
  <div class="row" style="margin-top:0">
    <span class="muted" style="min-width:52px">邮箱名</span>
    <input id="cLocal" placeholder="如 hello" maxlength="32" style="flex:1">
    <span class="muted">@sunxiaohu.top</span>
  </div>
  <div class="row">
    <span class="muted" style="min-width:52px">显示名</span>
    <input id="cName" placeholder="选填，如「工作」" maxlength="60" style="flex:1">
  </div>
  <div class="row">
    <span class="muted" style="min-width:52px">密码</span>
    <input id="cPass" placeholder="8-64 位，不含空格" style="flex:1">
    <button class="ghost sm" id="cGen">随机</button>
  </div>
  <div class="row">
    <span class="muted" style="min-width:52px">抄送转发</span>
    <input id="cFwd" placeholder="选填：新邮件同时转到此地址" style="flex:1">
  </div>
  <div class="row"><button id="cCreate">创建</button>
    <span class="muted" id="cNote"></span></div>
</div>

<div class="card">
  <div class="muted" style="line-height:1.85">
    · 建号会同时在磁盘建好 Maildir（cur/new/tmp），建完立刻可 IMAP 登录。<br>
    · 删号不直接抹数据：邮箱目录移入 <span class="mono">/www/vmail/.trash/</span> 保留，防误删。<br>
    · <b>admin@ 是站长邮箱，不允许删除</b>（避免把自己锁死）。<br>
    · 每次改动前自动备份数据库，失败自动回滚。<br>
    · 邮箱总数上限 50，满了要先删再建。
  </div>
</div>

<script>
var SECRET = <?php echo json_encode($secret); ?>;
function say(m, c){ var e=document.getElementById('cNote'); e.textContent=m; e.style.color=c||'#8a877e'; }
function api(o){
  o.secret = SECRET;
  return fetch('../api/mail_admin.php', {method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify(o)}).then(function(r){return r.json().catch(function(){return {ok:false,error:'HTTP '+r.status};});});
}
function esc(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;}
function reloadPage(){
  /* 原地重抓本页 HTML，只换表格卡片，保住滚动位置与新建表单已填内容 */
  var box = document.querySelector('[data-rt="boxes"]');
  if (!box) { return; }
  var y = window.scrollY || 0;
  var keep = { lp: document.getElementById('cLocal').value,
               nm: document.getElementById('cName').value,
               fw: document.getElementById('cFwd').value };
  fetch(location.pathname + location.search, {credentials:'same-origin', cache:'no-store'})
    .then(function(r){ return r.ok ? r.text() : ''; })
    .then(function(html){
      if (!html) return;
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var fresh = doc.querySelector('[data-rt="boxes"]');
      if (!fresh) return;
      box.innerHTML = fresh.innerHTML;
      document.getElementById('cLocal').value = keep.lp;
      document.getElementById('cName').value  = keep.nm;
      document.getElementById('cFwd').value   = keep.fw;
      bindTable();
      window.scrollTo(0, y);
    }).catch(function(){});
}

document.getElementById('cGen').addEventListener('click', function(){
  var cs='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789@#%+-', s='';
  var a=new Uint32Array(14);
  if (window.crypto && crypto.getRandomValues) crypto.getRandomValues(a);
  else for (var i=0;i<14;i++) a[i]=Math.floor(Math.random()*4294967296);
  for (var i=0;i<14;i++) s += cs[a[i] % cs.length];
  document.getElementById('cPass').value = s;
  say('已生成，提交后请妥善保存', '#0a7d3b');
});

document.getElementById('cCreate').addEventListener('click', function(){
  var lp=document.getElementById('cLocal').value.trim().toLowerCase();
  var pw=document.getElementById('cPass').value;
  if(!lp){ say('邮箱名不能为空','#b91c1c'); return; }
  if(pw.length<8||pw.length>64){ say('密码需 8-64 位','#b91c1c'); return; }
  var btn=this; btn.disabled=true; say('创建中…');
  api({action:'create', email:lp, pass:pw,
       name:document.getElementById('cName').value.trim(),
       fwd:document.getElementById('cFwd').value.trim()})
    .then(function(j){
      btn.disabled=false;
      if(j.ok){ say('✓ 已创建 '+j.email,'#0a7d3b'); reloadPage(); }
      else say('失败：'+(j.error||'未知'),'#b91c1c');
    }).catch(function(){ btn.disabled=false; say('网络错误','#b91c1c'); });
});

function bindTable(){
Array.prototype.forEach.call(document.querySelectorAll('[data-act]'), function(b){
  if (b.__bound) return; b.__bound = 1;
  b.addEventListener('click', function(){
    var e = b.dataset.e, act = b.dataset.act;
    if (act === 'passwd') {
      var p = prompt('给 '+e+' 设置新密码（8-64 位，不含空格）：');
      if (p === null) return;
      if (p.length<8 || p.length>64) { alert('密码需 8-64 位'); return; }
      b.disabled=true;
      api({action:'passwd', email:e, pass:p}).then(function(j){
        b.disabled=false;
        if(j.ok){ alert('✓ 密码已修改'); } else { alert('失败：'+(j.error||'未知')); }
      });
    } else if (act === 'setname') {
      var inp = document.querySelector('[data-nm="'+e+'"]');
      b.disabled=true;
      api({action:'setname', email:e, name: inp ? inp.value : ''}).then(function(j){
        b.disabled=false;
        if(j.ok){ say('✓ 显示名已保存','#0a7d3b'); } else { say('失败：'+(j.error||'未知'),'#b91c1c'); }
      });
    } else if (act === 'rename') {
      var cur = e.split('@')[0];
      var np = prompt('把邮箱地址从 "'+cur+'" 改成（只填前缀，域名不变）：', cur);
      if (np === null || !np.trim() || np.trim() === cur) return;
      if (!confirm('改地址后：\n  '+e+'  →  '+np.trim()+'@sunxiaohu.top\n旧地址将不再收信，邮件数据会一起搬过去。继续？')) return;
      b.disabled=true;
      api({action:'rename', email:e, new_email:np.trim()}).then(function(j){
        b.disabled=false;
        if(j.ok){ say('✓ 已改为 '+j.new,'#0a7d3b'); reloadPage(); }
        else say('失败：'+(j.error||'未知'),'#b91c1c');
      });
    } else if (act === 'delete') {
      if (!confirm('删除 '+e+' ？\n邮箱目录会移入回收目录（/www/vmail/.trash）保留，但账号立即失效。')) return;
      b.disabled=true;
      api({action:'delete', email:e}).then(function(j){
        b.disabled=false;
        if(j.ok){ say('✓ 已删除 '+e,'#0a7d3b'); reloadPage(); }
        else say('失败：'+(j.error||'未知'),'#b91c1c');
      });
    }
  });
});
}
bindTable();
</script>
</body></html>
