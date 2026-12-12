/* ============================================================
 *  js/common.js —— 前台 4 个页面共用的基础能力
 *
 *  内容：$ / toast / escapeHtml / copyText / 统一复制按钮 /
 *        主题跟随 / 访客打点 / Service Worker 注册 / 前台文案注入
 *
 *  加载顺序：必须放在各页「内联脚本」之前（紧跟 js/store.js 之后即可）。
 *  以全局函数形式暴露，页面内联脚本直接调用即可，无需改动调用点。
 * ========================================================== */
(function (global) {
  'use strict';

  /* ---------- DOM 选择器 ---------- */
  function $(sel) { return document.querySelector(sel); }

  /* ---------- 轻提示 ---------- */
  var toastTimer = null;
  function toast(msg) {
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
    toastTimer = setTimeout(function () { t.classList.remove('show'); }, 2300);
  }

  /* ---------- HTML 转义 ---------- */
  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  /* ---------- 复制到剪贴板（clipboard API + execCommand 双路径兜底） ---------- */
  function copyText(text) {
    return new Promise(function (resolve) {
      function fallback() {
        try {
          var ta = document.createElement('textarea');
          ta.value = text;
          ta.setAttribute('readonly', '');
          ta.style.cssText = 'position:fixed;left:-999px;top:0;opacity:0';
          document.body.appendChild(ta);
          ta.select();
          ta.setSelectionRange(0, text.length);
          var ok = document.execCommand('copy');
          document.body.removeChild(ta);
          resolve(ok);
        } catch (e) { resolve(false); }
      }
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { resolve(true); }, fallback);
      } else { fallback(); }
    });
  }

  /* ---------- 统一复制按钮：任何带 data-copy 的元素（含动态插入） ---------- */
  function bindCopyButtons(root) {
    var scope = root || document;
    if (!scope || !scope.querySelectorAll) return;
    var nodes = scope.querySelectorAll('[data-copy]');
    Array.prototype.forEach.call(nodes, function (el) {
      if (el.__mnCopyBound) return;
      el.__mnCopyBound = true;
      el.addEventListener('click', function () {
        copyText(el.getAttribute('data-copy')).then(function (ok) {
          toast(ok ? '已复制 ✓' : '复制失败');
        });
      });
    });
  }

  /* ---------- 主题：跟随系统 + 应用到 <html> ---------- */
  var mq = global.matchMedia ? matchMedia('(prefers-color-scheme: dark)') : null;

  function readMode() {
    try { return localStorage.getItem('card-theme') || 'auto'; } catch (e) { return 'auto'; }
  }
  function applyTheme() {
    var mode = readMode();
    var resolved = mode === 'auto' ? (mq && mq.matches ? 'dark' : 'light') : mode;
    document.documentElement.dataset.theme = resolved;
    document.documentElement.dataset.themeMode = mode;
    try {
      document.dispatchEvent(new CustomEvent('mn:theme', {
        detail: { mode: mode, resolved: resolved }
      }));
    } catch (e) {}
  }
  function followTheme() {
    if (!mq) { applyTheme(); return; }
    if (mq.addEventListener) { mq.addEventListener('change', applyTheme); }
    else if (mq.addListener) { mq.addListener(applyTheme); }
    applyTheme();
  }

  /* ---------- 访客打点（path/lang/screen/tz + 停留时长） ---------- */
  function trackVisit() {
    if (!global.MNStore || !MNStore.visits || !MNStore.visits.add) return;

    function getTz() { try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; } }
    function getLang() { return navigator.language || navigator.userLanguage || ''; }
    function getScreen() { try { return (screen.width || '') + 'x' + (screen.height || ''); } catch (e) { return ''; } }

    var visitKey = 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
    var start = Date.now();
    var reported = false;

    function reportDuration() {
      if (reported) return;
      reported = true;
      var dur = Math.max(0, Math.round((Date.now() - start) / 1000));
      if (dur < 1) return;
      var body = JSON.stringify({ action: 'duration', visit_key: visitKey, duration: dur });
      try {
        if (navigator.sendBeacon) {
          navigator.sendBeacon('api/visit.php', new Blob([body], { type: 'application/json' }));
        } else {
          fetch('api/visit.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: body, credentials: 'omit', keepalive: true
          }).catch(function () {});
        }
      } catch (e) {}
    }

    try {
      MNStore.visits.add({
        path: location.pathname, lang: getLang(),
        screen: getScreen(), tz: getTz(), visit_key: visitKey
      });
    } catch (e) {}
    document.addEventListener('pagehide', reportDuration);
    document.addEventListener('beforeunload', reportDuration);
  }

  /* ============================================================
   *  前台文案注入（后台「前台内容」→ api/settings.php → 页面）
   *
   *  背景：名字 / 签名 / 关于我 / 联系方式原本写死在 HTML 里，改一个字
   *  都要改代码重新部署。现在这些值存在数据库，后台改完刷新即可生效。
   *
   *  设计要点：**纯声明式**。页面只在标签上加属性，不写任何 JS：
   *    data-cfg="key"              把值写进元素文本
   *    data-cfg-attr="href"        改写指定属性（链接、data-copy 等），不动文本
   *    data-cfg-br                 文本里的换行渲染成 <br>
   *    data-cfg-list="key"         逗号分隔的值渲染成一组子元素
   *    data-cfg-item="tag-pill"    配合 list：子元素的 class
   *    data-cfg-item-tag="li"      配合 list：子元素标签（默认 span）
   *    data-cfg-prefix="#"         配合 list：每项前缀
   *
   *  「值为空 / 接口失败」一律什么都不做 —— 页面保持 HTML 里那份内置默认值。
   *  这条规则保证了：后端挂掉、数据库被清空、字段被清空，前台都不会变空白。
   *
   *  JS 里还需要用到这些值的地方（复制按钮、vCard、分享文案…）监听
   *  document 上的 mn:content 事件即可，detail 就是整个配置对象。
   * ========================================================== */

  function cfgSetText(el, v, br) {
    if (!br) { el.textContent = v; return; }
    el.textContent = '';
    String(v).split('\n').forEach(function (line, i) {
      if (i) el.appendChild(document.createElement('br'));
      el.appendChild(document.createTextNode(line));
    });
  }

  function applyContent(cfg) {
    Array.prototype.forEach.call(document.querySelectorAll('[data-cfg]'), function (el) {
      var v = cfg[el.getAttribute('data-cfg')];
      if (v === undefined || v === null || v === '') return;
      var attr = el.getAttribute('data-cfg-attr');
      if (attr) el.setAttribute(attr, v);
      else cfgSetText(el, v, el.hasAttribute('data-cfg-br'));
    });

    Array.prototype.forEach.call(document.querySelectorAll('[data-cfg-list]'), function (box) {
      var raw = cfg[box.getAttribute('data-cfg-list')];
      if (!raw) return;
      var items = String(raw).split(',')
        .map(function (s) { return s.trim(); })
        .filter(function (s) { return s !== ''; });
      if (!items.length) return;
      var cls = box.getAttribute('data-cfg-item') || '';
      var tag = box.getAttribute('data-cfg-item-tag') || 'span';
      var pre = box.getAttribute('data-cfg-prefix') || '';
      box.textContent = '';                       /* 先清空 → 重复调用也不会叠加 */
      items.forEach(function (t) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        node.textContent = pre + t;
        box.appendChild(node);
      });
    });
  }

  /* 请求只发一次（页面内多处调用共享同一个 Promise）。
     刻意在脚本解析阶段就发起：与 HTML 解析并行，DOM 就绪时多半已经回来了，
     文本替换能赶在首屏绘制之前完成，不会出现「先看到旧名字再跳一下」。 */
  var contentPromise = null;
  function fetchContent() {
    if (contentPromise) return contentPromise;
    if (!global.MNStore || !MNStore.settings || !MNStore.settings.get) {
      contentPromise = Promise.resolve(null);
      return contentPromise;
    }
    contentPromise = MNStore.settings.get();
    return contentPromise;
  }

  function loadContent() {
    return fetchContent().then(function (cfg) {
      if (!cfg) return null;                      /* 接口不可用 → 保持 HTML 默认值 */
      applyContent(cfg);
      try {
        document.dispatchEvent(new CustomEvent('mn:content', { detail: cfg }));
      } catch (e) {}
      return cfg;
    });
  }

  /* ---------- Service Worker 注册 ---------- */
  function registerSW() {
    if (!('serviceWorker' in navigator)) return;
    if (!(location.protocol === 'https:' || /^(localhost|127\.0\.0\.1)$/.test(location.hostname))) return;
    addEventListener('load', function () {
      navigator.serviceWorker.register('sw.js').catch(function () {});
    });
  }

  /* ---------- 暴露为全局（沿用原有调用方式，页面无需改名） ---------- */
  if (!global.$) global.$ = $;
  if (!global.toast) global.toast = toast;
  if (!global.escapeHtml) global.escapeHtml = escapeHtml;
  if (!global.copyText) global.copyText = copyText;

  global.MNCommon = {
    $: $,
    toast: toast,
    escapeHtml: escapeHtml,
    copyText: copyText,
    bindCopyButtons: bindCopyButtons,
    applyTheme: applyTheme,
    followTheme: followTheme,
    trackVisit: trackVisit,
    registerSW: registerSW,
    loadContent: loadContent
  };

  /* ---------- 自动执行 ---------- */
  followTheme();
  registerSW();
  fetchContent();          /* 尽快发出请求，见上面 loadContent 的说明 */

  function boot() { trackVisit(); bindCopyButtons(); loadContent(); }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window);
