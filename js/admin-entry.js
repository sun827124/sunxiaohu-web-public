/* ============================================================
 *  管理后台入口（4 个前台页面共用）
 *
 *  用法：页面底部放一个 <button id="adminEntryBtn" class="adm-entry">管理</button>，
 *        再引入本脚本即可。弹窗结构由本脚本注入，无需改页面 HTML。
 *
 *  安全说明：
 *    · 本文件不含任何明文密码 —— 校验全部由服务端 api/admin_login.php 完成；
 *    · 登录成功后服务端种下 HttpOnly 签名 Cookie，跳转时不把密钥写进 URL。
 * ========================================================== */
(function () {
  'use strict';

  var BTN_ID = 'adminEntryBtn';
  var LOCK_PATH = 'M12 1a5 5 0 0 0-5 5v3H6a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-9a2 2 0 0 0-2-2h-1V6a5 5 0 0 0-5-5zm0 2a3 3 0 0 1 3 3v3H9V6a3 3 0 0 1 3-3zm0 11a1.75 1.75 0 0 1 1 3.2V19h-2v-1.8A1.75 1.75 0 0 1 12 14z';

  var dlg = null, input = null, errEl = null, okBtn = null, busy = false;

  /* ---------- 轻提示：优先复用 js/common.js 的全局 toast ---------- */
  var toastTimer = null;
  function toast(msg) {
    if (typeof window.toast === 'function') { window.toast(msg); return; }
    var t = document.getElementById('toast');
    if (!t) {
      t = document.createElement('div');
      t.id = 'toast';
      t.setAttribute('role', 'status');
      t.setAttribute('aria-live', 'polite');
      document.body.appendChild(t);
    }
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { t.classList.remove('show'); }, 2600);
  }

  /* ---------- 弹窗 ---------- */
  function build() {
    if (dlg) return dlg;

    dlg = document.createElement('dialog');
    dlg.id = 'adminLogin';
    dlg.setAttribute('aria-label', '后台登录');
    dlg.innerHTML =
      '<h3><svg viewBox="0 0 24 24" aria-hidden="true"><path d="' + LOCK_PATH + '"/></svg>进入管理后台</h3>' +
      '<label class="adm-lb" for="adminPwd">管理密码</label>' +
      '<input id="adminPwd" class="adm-lb-input" type="password" autocomplete="current-password"' +
      ' placeholder="请输入管理密码" spellcheck="false" autocapitalize="off" autocorrect="off">' +
      '<p class="adm-lb-err" id="adminLoginErr" role="alert"></p>' +
      '<div class="adm-lb-acts">' +
        '<button type="button" class="adm-lb-btn ghost" id="adminLoginCancel">取消</button>' +
        '<button type="button" class="adm-lb-btn primary" id="adminLoginOk">确定</button>' +
      '</div>';
    document.body.appendChild(dlg);

    input  = dlg.querySelector('#adminPwd');
    errEl  = dlg.querySelector('#adminLoginErr');
    okBtn  = dlg.querySelector('#adminLoginOk');

    dlg.querySelector('#adminLoginCancel').addEventListener('click', close);
    okBtn.addEventListener('click', submit);
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); submit(); }
    });
    input.addEventListener('input', function () { errEl.textContent = ''; });
    return dlg;
  }

  function open() {
    build();
    input.value = '';
    errEl.textContent = '';
    setBusy(false);
    if (typeof dlg.showModal === 'function') {
      dlg.showModal();
    } else {
      /* 极老浏览器兜底：退化为 prompt */
      legacyPrompt();
      return;
    }
    setTimeout(function () { try { input.focus(); } catch (e) {} }, 30);
  }

  function close() { if (dlg && dlg.open) dlg.close(); }

  function setBusy(v) {
    busy = v;
    okBtn.disabled = v;
    okBtn.textContent = v ? '校验中…' : '确定';
  }

  function fail(msg) {
    setBusy(false);
    errEl.textContent = msg;
    try { input.focus(); input.select(); } catch (e) {}
  }

  /* ---------- 提交登录 ---------- */
  function submit() {
    if (busy) return;
    var pwd = (input.value || '').trim();
    if (!pwd) { fail('请输入管理密码'); return; }
    setBusy(true);
    fetch('api/admin_login.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ secret: pwd }),
      credentials: 'same-origin',
      cache: 'no-store'
    }).then(function (r) {
      return r.json().catch(function () {
        return { ok: false, error: '服务端返回异常（HTTP ' + r.status + '）' };
      });
    }).then(function (d) {
      if (d && d.ok) { location.href = 'admin/index.php'; return; }
      fail((d && d.error) || '密码错误');
    }).catch(function () {
      fail('无法连接服务器，请稍后重试');
    });
  }

  /* ---------- 老浏览器兜底 ---------- */
  function legacyPrompt() {
    var pwd = window.prompt('请输入管理密码');
    if (!pwd) return;
    fetch('api/admin_login.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ secret: pwd }),
      credentials: 'same-origin',
      cache: 'no-store'
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.ok) { location.href = 'admin/index.php'; }
      else { toast((d && d.error) || '密码错误'); }
    }).catch(function () { toast('无法连接服务器'); });
  }

  /* ---------- 绑定入口 ---------- */
  function bind() {
    var btn = document.getElementById(BTN_ID);
    if (!btn) return;
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      open();
    });
  }

  /* ---------- 支持 /?admin=1 或 #admin 直接唤起 ---------- */
  function autoOpen() {
    var want = /[?&]admin=1(&|$)/.test(location.search) || location.hash === '#admin';
    if (!want) return;
    try {
      if (history.replaceState) history.replaceState(null, '', location.pathname);
    } catch (e) {}
    open();
  }

  function init() { bind(); autoOpen(); }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
