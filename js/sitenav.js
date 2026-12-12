/* 统一导航（悬浮按钮 + 底部面板）—— 2026-11-04
   不改变各页原有布局，只在右下角加一个入口，点开是全部页面。 */
(function () {
  if (window.__siteNavLoaded) return;
  window.__siteNavLoaded = true;

  /* 2026-12-09：站点转自用，主入口收敛成「四个文件库」。
     其余页面不删（老链接还认得住），只是收进「更多」折叠在下面。 */
  var GROUPS = [
    ['文件库（主入口）', [
      ['files.html?lib=self',  '自传', '📤'],
      ['files.html?lib=relay', '中转', '🛰'],
      ['files.html?lib=run',   '可预览', '⚙️'],
      ['files.html?lib=doc',   '文档 MD', '📜']
    ]],
    ['更多', [
      ['index.html', '名片', '👤'],
      ['notes.html', '随手记', '📝'], ['music.html', '音乐', '🎵'],
      ['gallery.html', '相册', '🖼'], ['message.html', '留言', '💬'],
      ['games.html', '开黑', '🎮'], ['links.html', '链接池', '🔗'],
      ['dashboard.html', '驾驶舱', '🎛'],
      ['stats.html', '关于我', 'ℹ️'], ['analytics.html', '访客', '📈'],
      ['status.html', '状态', '🩺'], ['changelog.html', '日志', '🗓'],
      ['explore.html', '索引', '🧭'], ['search.html', '搜索', '🔍'],
      ['/ai/', 'AI 看板', '🤖']
    ]]
  ];

  var css = ''
    + '.sn-btn{position:fixed;right:14px;bottom:calc(14px + env(safe-area-inset-bottom));z-index:9000;'
    + 'width:46px;height:46px;border-radius:50%;border:1px solid rgba(0,0,0,.08);'
    + 'background:rgba(255,255,255,.94);color:#1f2328;font-size:19px;line-height:46px;text-align:center;'
    + 'box-shadow:0 6px 18px rgba(0,0,0,.16);cursor:pointer;user-select:none;backdrop-filter:blur(8px)}'
    + 'html[data-theme="dark"] .sn-btn{background:rgba(32,33,36,.94);color:#e8eaed;border-color:rgba(255,255,255,.12)}'
    + '.sn-mask{position:fixed;inset:0;background:rgba(0,0,0,.38);z-index:9001;opacity:0;pointer-events:none;transition:opacity .18s}'
    + '.sn-mask.on{opacity:1;pointer-events:auto}'
    + '.sn-sheet{position:fixed;left:0;right:0;bottom:0;z-index:9002;background:#fff;color:#1f2328;'
    + 'border-radius:18px 18px 0 0;padding:14px 14px calc(18px + env(safe-area-inset-bottom));'
    + 'transform:translateY(102%);transition:transform .22s cubic-bezier(.2,.8,.2,1);max-height:70vh;overflow:auto}'
    + 'html[data-theme="dark"] .sn-sheet{background:#202124;color:#e8eaed}'
    + '.sn-sheet.on{transform:translateY(0)}'
    + '.sn-h{font-size:12px;opacity:.6;margin:2px 4px 10px}'
    + '.sn-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}'
    + '.sn-g{grid-column:1/-1;font-size:11px;opacity:.5;margin:8px 2px 0}'
    + '.sn-a{display:flex;flex-direction:column;align-items:center;gap:4px;padding:10px 4px;border-radius:12px;'
    + 'text-decoration:none;color:inherit;background:rgba(0,0,0,.035)}'
    + 'html[data-theme="dark"] .sn-a{background:rgba(255,255,255,.07)}'
    + '.sn-a:active{transform:scale(.96)}'
    + '.sn-i{font-size:20px}.sn-t{font-size:11.5px;opacity:.85}';

  function ready(fn) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
    else fn();
  }


  /* 暗色切换（全站生效：写 card-theme，各页加载时读） */
  function addDarkToggle(sheet) {
    var row = document.createElement('div');
    row.style.cssText = 'margin-top:12px;display:flex;align-items:center;justify-content:space-between;'
      + 'padding:10px 12px;border-radius:12px;background:rgba(0,0,0,.035)';
    if (document.documentElement.dataset.theme === 'dark')
      row.style.background = 'rgba(255,255,255,.07)';
    var lab = document.createElement('span');
    lab.textContent = '外观';
    lab.style.fontSize = '13px';
    var btn = document.createElement('button');
    btn.id = 'sn-dark';
    function paint() {
      var dark = document.documentElement.dataset.theme === 'dark';
      btn.textContent = dark ? '🌙 深色' : '☀️ 浅色';
    }
    btn.style.cssText = 'font:inherit;font-size:12.5px;padding:6px 14px;border-radius:99px;'
      + 'border:1px solid rgba(0,0,0,.12);background:transparent;color:inherit;cursor:pointer';
    if (document.documentElement.dataset.theme === 'dark')
      btn.style.borderColor = 'rgba(255,255,255,.2)';
    btn.addEventListener('click', function () {
      var dark = document.documentElement.dataset.theme === 'dark';
      var next = dark ? 'light' : 'dark';
      document.documentElement.dataset.theme = next;
      try { localStorage.setItem('card-theme', next); } catch (e) {}
      paint();
      row.style.background = (next === 'dark') ? 'rgba(255,255,255,.07)' : 'rgba(0,0,0,.035)';
    });
    paint();
    var btn2 = document.createElement('button');
    btn2.id = 'sn-dark-sched';
    btn2.textContent = '🕗 按时段';
    btn2.style.cssText = 'font:inherit;font-size:12.5px;padding:6px 12px;border-radius:99px;'
      + 'border:1px solid rgba(0,0,0,.12);background:transparent;color:inherit;cursor:pointer;margin-left:6px';
    btn2.addEventListener('click', function () {
      try { localStorage.setItem('card-theme', 'schedule'); } catch (e) {}
      applySchedule();
      paint();
    });
    row.appendChild(lab); row.appendChild(btn); row.appendChild(btn2);
    sheet.appendChild(row);
  }

  /* 按时段自动切换：19:00–07:00 深色 */
  function applySchedule() {
    var h = new Date().getHours();
    var dark = (h >= 19 || h < 7);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
  }
  (function initSchedule() {
    var mode = null;
    try { mode = localStorage.getItem('card-theme'); } catch (e) {}
    if (mode === 'schedule') {
      applySchedule();
      setInterval(applySchedule, 10 * 60 * 1000);
    }
  })();

  /* 轻量滚动进场 */
  function addReveal() {
    var st = document.createElement('style');
    st.textContent = '.rv{opacity:0;transform:translateY(10px);transition:opacity .5s ease,transform .5s ease}'
      + '.rv.on{opacity:1;transform:none}'
      + '@media (prefers-reduced-motion: reduce){.rv{opacity:1;transform:none;transition:none}}';
    document.head.appendChild(st);
    var els = document.querySelectorAll('.sn-card, .sec, .panel');
    if (!('IntersectionObserver' in window)) return;
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        if (e.isIntersecting) { e.target.classList.add('on'); io.unobserve(e.target); }
      });
    }, { rootMargin: '0px 0px -8% 0px' });
    Array.prototype.forEach.call(els, function (el) {
      if (el.offsetHeight < 20) return;
      el.classList.add('rv');
      io.observe(el);
    });
  }


  /* PWA 安装提示（安卓/桌面 Chrome；iOS 给手动指引） */
  (function () {
    var deferred = null;
    window.addEventListener('beforeinstallprompt', function (e) {
      e.preventDefault(); deferred = e;
      showInstallBar();
    });
    function showInstallBar() {
      if (document.getElementById('pwaBar')) return;
      var bar = document.createElement('div');
      bar.id = 'pwaBar';
      bar.style.cssText = 'position:fixed;left:10px;right:10px;bottom:calc(126px + env(safe-area-inset-bottom));'
        + 'z-index:8980;display:flex;align-items:center;gap:10px;padding:9px 13px;border-radius:12px;'
        + 'background:rgba(7,193,96,.96);color:#fff;font-size:12.5px;box-shadow:0 6px 18px rgba(0,0,0,.16)';
      bar.innerHTML = '<span style="flex:1">把它加到主屏，打开更快</span>'
        + '<button id="pwaGo" style="font:inherit;font-size:12px;padding:5px 12px;border-radius:99px;'
        + 'border:0;background:#fff;color:#0a7d3b;font-weight:600;cursor:pointer">安装</button>'
        + '<span id="pwaX" style="cursor:pointer;opacity:.85;font-size:16px">×</span>';
      document.body.appendChild(bar);
      document.getElementById('pwaGo').addEventListener('click', function () {
        if (deferred) { deferred.prompt(); deferred = null; }
        bar.remove();
      });
      document.getElementById('pwaX').addEventListener('click', function () {
        bar.remove();
        try { localStorage.setItem('pwa_no', '1'); } catch (e) {}
      });
    }
    try { if (localStorage.getItem('pwa_no') === '1') return; } catch (e) {}
    /* iOS 没有 beforeinstallprompt，给一次性指引 */
    if (/iphone|ipad|ipod/i.test(navigator.userAgent) && !window.navigator.standalone) {
      setTimeout(function () {
        try { if (localStorage.getItem('pwa_ios') === '1') return; } catch (e) {}
        var bar = document.createElement('div');
        bar.style.cssText = 'position:fixed;left:10px;right:10px;bottom:calc(70px + env(safe-area-inset-bottom));'
          + 'z-index:8980;padding:10px 13px;border-radius:12px;background:rgba(0,0,0,.82);color:#fff;font-size:12.5px;line-height:1.6';
        bar.innerHTML = '点底部「分享」→「添加到主屏幕」，以后打开更快 '
          + '<span style="float:right;cursor:pointer;opacity:.7">×</span>';
        bar.lastElementChild.addEventListener('click', function () {
          bar.remove(); try { localStorage.setItem('pwa_ios', '1'); } catch (e) {}
        });
        document.body.appendChild(bar);
      }, 4000);
    }
  })();

  /* 新版本提示：sw 更新后提示刷新 */
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.ready.then(function (reg) {
      reg.addEventListener('updatefound', function () {
        var nw = reg.installing;
        if (!nw) return;
        nw.addEventListener('statechange', function () {
          if (nw.state === 'installed' && navigator.serviceWorker.controller) {
            var bar = document.createElement('div');
            bar.style.cssText = 'position:fixed;left:10px;right:10px;bottom:calc(126px + env(safe-area-inset-bottom));'
              + 'z-index:8985;display:flex;align-items:center;gap:10px;padding:9px 13px;border-radius:12px;'
              + 'background:rgba(32,33,36,.95);color:#fff;font-size:12.5px';
            bar.innerHTML = '<span style="flex:1">有新版本，刷新可更新</span>'
              + '<button id="swGo" style="font:inherit;font-size:12px;padding:5px 12px;border-radius:99px;'
              + 'border:0;background:#07C160;color:#fff;cursor:pointer">刷新</button>';
            document.body.appendChild(bar);
            document.getElementById('swGo').addEventListener('click', function () { location.reload(); });
          }
        });
      });
    });
  }

  /* 键盘可达：统一焦点样式 */
  (function () {
    var st = document.createElement('style');
    st.textContent = ':focus-visible{outline:2px solid #07C160;outline-offset:2px;border-radius:6px}'
      + 'button:focus-visible,a:focus-visible{outline:2px solid #07C160;outline-offset:2px}';
    document.head.appendChild(st);
  })();

  ready(function () {
    var st = document.createElement('style');
    st.textContent = css;
    document.head.appendChild(st);

    var btn = document.createElement('div');
    btn.className = 'sn-btn';
    btn.setAttribute('role', 'button');
    btn.setAttribute('aria-label', '打开导航');
    btn.textContent = '☰';

    var mask = document.createElement('div');
    mask.className = 'sn-mask';

    var sheet = document.createElement('div');
    sheet.className = 'sn-sheet';
    var h = document.createElement('div');
    h.className = 'sn-h';
    h.textContent = '全部页面';
    var grid = document.createElement('div');
    grid.className = 'sn-grid';    var here = (location.pathname.split('/').pop() || 'index.html');
    GROUPS.forEach(function (g) {
      var lab = document.createElement('div');
      lab.className = 'sn-g';
      lab.textContent = g[0];
      grid.appendChild(lab);
      g[1].forEach(function (it) {
        var a = document.createElement('a');
        a.className = 'sn-a';
        a.href = it[0];
        /* 站内页面同标签切换；以 / 开头的绝对路径（如 /ai/ 独立面板）另开标签，避免打断当前页 */
        if (it[0].charAt(0) === '/') {
          a.target = '_blank'; a.rel = 'noopener';
          a.title = '需要密码（浏览器会弹出登录框）';
        }
        if (it[0] === here) a.style.outline = '2px solid #07C160';
        var i = document.createElement('span'); i.className = 'sn-i'; i.textContent = it[2];
        var t2 = document.createElement('span'); t2.className = 'sn-t'; t2.textContent = it[1];
        a.appendChild(i); a.appendChild(t2);
        grid.appendChild(a);
      });
    });

    sheet.appendChild(h);
    sheet.appendChild(grid);
    addDarkToggle(sheet);
    document.body.appendChild(btn);
    document.body.appendChild(mask);
    document.body.appendChild(sheet);

    function open() { mask.classList.add('on'); sheet.classList.add('on'); }
    function close() { mask.classList.remove('on'); sheet.classList.remove('on'); }
    addReveal();
    btn.addEventListener('click', open);
    mask.addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  });
})();
