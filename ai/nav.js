/* ============================================================================
 * nav.js —— /ai/ 五个入口的统一互跳条（单一来源，别在页面里各写一份）
 *
 * 五个入口：
 *   看板  index.html        （服务器本地静态；本机 phone_server 也有同名页）
 *   操控  remote            （必须由本机 phone_server 提供，点击要注入真机）
 *   报表  report.php        （服务器 PHP + MySQL）
 *   回放  replay.php        （服务器 PHP + 环形帧）
 *   档案  archive/index.php （服务器只读镜像）
 *
 * 【为什么要"自动识别环境"，不能写死相对路径】
 *   同一个 nav.js 会被两种环境加载：
 *     A. 公网  https://sunxiaohu.top/ai/...    → 同目录相对链接全部成立
 *     B. 本机  http://127.0.0.1:8771/...       → 这里**没有** report.php /
 *        replay.php / archive，它们是服务器上的 PHP。若写相对路径，
 *        本机点"报表"会 404。
 *   所以：pathname 以 /ai/ 开头 → 相对路径；否则 → 绝对指到公网站点。
 *
 * 【为什么不用整页刷新实现"互跳"】
 *   号主铁律：不许 location.reload 式整页重载。这里是**页面间导航**，
 *   是用户主动点击产生的跳转，不属于自动刷新，允许。
 *   自动刷新仍只走各页自己的原地更新逻辑。
 * ========================================================================== */
(function () {
  'use strict';

  if (window.__HOK_NAV__) return;   // 防重复注入
  window.__HOK_NAV__ = true;

  var PUBLIC = 'https://sunxiaohu.top';

  // 只有在 /ai/ 路径下，兄弟页才是同源；本机 8771 下不是。
  var onServer = location.pathname.indexOf('/ai/') === 0
              || location.pathname === '/ai';

  function href(rel) {
    // 【必须用绝对路径 /ai/xxx，不能用相对路径】
    //   踩过两个坑：
    //   ① rel='' 时返回空串，<a href=""> 等于"当前页"，点"看板"原地不动；
    //   ② 档案页在 /ai/archive/index.php，相对路径会拼成
    //      /ai/archive/remote、/ai/archive/report.php（全是 404）。
    //   统一拼 /ai/ 前缀即可，两种情况同时解决。
    if (onServer) return '/ai/' + rel;
    return PUBLIC + '/ai/' + rel;
  }

  var PAGES = [
    { id: 'board',   label: '看板', icon: '📊', rel: '',                 match: /^\/ai\/?$|^\/$/ },
    { id: 'remote',  label: '操控', icon: '🎮', rel: 'remote',           match: /\/remote$/ },
    { id: 'report',  label: '报表', icon: '📈', rel: 'report.php',       match: /report\.php$/ },
    { id: 'replay',  label: '回放', icon: '⏪', rel: 'replay.php',       match: /replay\.php$/ },
    { id: 'archive', label: '档案', icon: '📁', rel: 'archive/index.php', match: /archive\/.*$/ }
  ];

  function current() {
    var p = location.pathname;
    for (var i = 0; i < PAGES.length; i++) {
      if (PAGES[i].match.test(p)) return PAGES[i].id;
    }
    return '';
  }

  var STYLE = [
    // 底部胶囊导航。字号 13px、点按高度 ≥44px（触摸）——之前 11.5px/29px，
    // 手机上点不准、看不清，是五个页面共同的问题源头。
    '#hoknav{position:fixed;left:50%;transform:translateX(-50%);',
    'bottom:calc(10px + env(safe-area-inset-bottom,0px));',
    'z-index:99999;display:flex;align-items:center;gap:4px;',
    'background:rgba(20,26,34,.96);border:1px solid #28313d;border-radius:999px;',
    'padding:5px 7px;backdrop-filter:blur(10px);',
    'box-shadow:0 6px 22px rgba(0,0,0,.45);',
    'font-family:-apple-system,"Segoe UI","Microsoft YaHei",sans-serif;',
    'max-width:calc(100vw - 16px);overflow-x:auto;scrollbar-width:none;',
    '-webkit-overflow-scrolling:touch}',
    '#hoknav::-webkit-scrollbar{display:none}',
    '#hoknav a{display:flex;align-items:center;justify-content:center;gap:5px;',
    'text-decoration:none;color:#98a2b3;font-size:13px;font-weight:500;',
    'padding:0 13px;min-height:44px;border-radius:999px;white-space:nowrap;',
    'transition:.14s;-webkit-tap-highlight-color:transparent}',
    '#hoknav a:hover{background:#243040;color:#e6edf3}',
    '#hoknav a.on{background:#16283d;color:#58a6ff;border:1px solid #2b4a70}',
    '#hoknav .sep{width:1px;height:20px;background:#28313d;margin:0 3px;flex:none}',
    '#hoknav .env{font-size:12px;color:#98a2b3;padding:0 8px 0 2px;',
    'white-space:nowrap;flex:none;line-height:1.4}',
    // 窄屏：只留图标，但点按区保持 44px，字号不缩到看不清
    '@media(max-width:560px){#hoknav a{padding:0 12px;min-height:44px;font-size:13px}',
    '#hoknav a .lb{display:none}#hoknav{gap:2px;padding:4px 6px}}'
  ].join('');

  function build() {
    var st = document.createElement('style');
    st.textContent = STYLE;
    document.head.appendChild(st);

    var bar = document.createElement('nav');
    bar.id = 'hoknav';
    bar.setAttribute('aria-label', 'AI 面板导航');

    var cur = current();
    PAGES.forEach(function (p) {
      var a = document.createElement('a');
      a.href = href(p.rel);
      a.title = p.label;
      if (p.id === cur) {
        a.className = 'on';
        a.setAttribute('aria-current', 'page');
      }
      var ic = document.createElement('span');
      ic.textContent = p.icon;
      var lb = document.createElement('span');
      lb.className = 'lb';
      lb.textContent = p.label;
      a.appendChild(ic);
      a.appendChild(lb);
      bar.appendChild(a);
    });

    // 本机环境下，服务端三页是"跨站"，显式标出来，别让人以为是 bug
    if (!onServer) {
      var sep = document.createElement('span');
      sep.className = 'sep';
      bar.appendChild(sep);
      var env = document.createElement('span');
      env.className = 'env';
      env.textContent = '本机模式 · 后三页跳到公网';
      env.title = '本机 8771 只有看板和操控；报表/回放/档案在服务器上';
      bar.appendChild(env);
    }

    document.body.appendChild(bar);
  }

  // 正文留出底部空间，避免导航条盖住内容（尤其是回放页的时间轴）
  function pad() {
    try {
      var d = document.createElement('div');
      d.id = 'hoknavpad';
      d.style.cssText = 'height:64px';
      document.body.appendChild(d);
    } catch (e) {}
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { build(); pad(); });
  } else {
    build(); pad();
  }
})();
