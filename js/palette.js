/* ============================================================
 *  js/palette.js —— Ctrl+K 全局命令面板（2026-12-09，E1）
 *
 *  目的：一个键盘入口跳到任何页面 / 文件库某个库 / 打开某条短链。
 *  号主是自用站，最常用的动作就是「跳过去」和「找东西」，不该每次都点悬浮按钮。
 *
 *  设计：
 *    · Ctrl+K / Cmd+K 打开，Esc 关闭，↑↓ 选择，Enter 执行
 *    · 输入即过滤（页面、库、短链混排，前缀可强制分类：/ 页面、@ 文件、> 短链）
 *    · 数据源：内置页面清单（静态，秒开）+ 文件库四库（登录后才有）
 *    · 绝不整页重载 —— 跳转是新导航，符合"自动刷新不许 reload"的边界
 *    · 不依赖任何第三方库；与 sitenav.js 互不干扰
 *
 *  加载：任何页面 <script src="js/palette.js" defer></script> 即可。
 * ========================================================== */
(function (w) {
  'use strict';
  if (w.__mnPalette) { return; }
  w.__mnPalette = 1;

  var isMac = /Mac|iPhone|iPad/i.test(navigator.platform || '');
  var KEYTXT = isMac ? '⌘K' : 'Ctrl+K';

  /* ---------- 静态页面清单 ---------- */
  var PAGES = [
    ['index.html', '名片 / 主页', '首页'],
    ['files.html', '文件库 · 自传', '自传 上传 文件'],
    ['files.html?lib=relay', '文件库 · 中转', '中转 relay 下载'],
    ['files.html?lib=run', '文件库 · 可预览', '可预览 html 脚本 运行'],
    ['files.html?lib=doc', '文件库 · 文档 MD', '文档 md markdown'],
    ['dashboard.html', '驾驶舱 · 访问日志', '日志 nginx 访问'],
    ['dashboard.html?t=backup', '驾驶舱 · 备份验证', '备份 还原 backup'],
    ['dashboard.html?t=go', '驾驶舱 · 短链', '短链 go 跳转'],
    ['dashboard.html?t=todo', '驾驶舱 · 待办', '待办 todo 备忘'],
    ['dashboard.html?t=dev', '驾驶舱 · 设备遥测', '设备 电量 帧率 fps'],
    ['notes.html', '随手记', '随手 笔记'],
    ['message.html', '留言板', '留言 评论'],
    ['games.html', '一起玩游戏', '游戏 开黑'],
    ['links.html', '链接池', '链接 友链'],
    ['stats.html', '关于我', '关于 个人'],
    ['analytics.html', '访客足迹', '访客 统计'],
    ['status.html', '站点状态', '状态 健康'],
    ['changelog.html', '建站日志', '日志 更新'],
    ['explore.html', '全站索引', '索引 全站'],
    ['search.html', '搜索', '搜索 查找'],
    ['admin/index.php', '后台', '管理 后台 admin'],
    ['/ai/', 'AI 看板', 'ai 真机 实时']
  ];

  /* ---------- 样式 ---------- */
  var css = ''
    + '.pl-mask{position:fixed;inset:0;background:rgba(0,0,0,.42);z-index:9800;opacity:0;'
    + 'pointer-events:none;transition:opacity .15s;backdrop-filter:blur(2px)}'
    + '.pl-mask.on{opacity:1;pointer-events:auto}'
    + '.pl-box{position:fixed;left:50%;top:12vh;transform:translateX(-50%) scale(.97);width:min(560px,92vw);'
    + 'z-index:9801;background:#fff;color:#1f2328;border-radius:14px;overflow:hidden;'
    + 'box-shadow:0 24px 64px -20px rgba(0,0,0,.42);opacity:0;pointer-events:none;'
    + 'transition:opacity .15s,transform .15s}'
    + 'html[data-theme="dark"] .pl-box{background:#202124;color:#e8eaed}'
    + '.pl-box.on{opacity:1;pointer-events:auto;transform:translateX(-50%) scale(1)}'
    + '.pl-in{width:100%;box-sizing:border-box;border:0;border-bottom:1px solid rgba(0,0,0,.08);'
    + 'padding:15px 18px;font:inherit;font-size:15px;background:transparent;color:inherit;outline:0}'
    + 'html[data-theme="dark"] .pl-in{border-bottom-color:rgba(255,255,255,.12)}'
    + '.pl-in::placeholder{color:rgba(0,0,0,.32)}'
    + 'html[data-theme="dark"] .pl-in::placeholder{color:rgba(255,255,255,.3)}'
    + '.pl-list{max-height:min(56vh,420px);overflow:auto;padding:6px}'
    + '.pl-it{display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:9px;cursor:pointer;'
    + 'font-size:13.5px;line-height:1.4}'
    + '.pl-it .ic{font-size:15px;width:20px;text-align:center;flex:none;opacity:.85}'
    + '.pl-it .tx{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}'
    + '.pl-it .sub{font-size:10.5px;opacity:.45;margin-left:6px;font-weight:400}'
    + '.pl-it.sel{background:rgba(14,154,78,.13)}'
    + 'html[data-theme="dark"] .pl-it.sel{background:rgba(67,207,130,.16)}'
    + '.pl-grp{font-size:10.5px;opacity:.4;padding:8px 12px 3px;letter-spacing:.06em}'
    + '.pl-empty{padding:26px 18px;text-align:center;font-size:12.5px;opacity:.45}'
    + '.pl-foot{border-top:1px solid rgba(0,0,0,.07);padding:7px 14px;font-size:10.5px;opacity:.42;'
    + 'display:flex;gap:12px;flex-wrap:wrap}'
    + 'html[data-theme="dark"] .pl-foot{border-top-color:rgba(255,255,255,.1)}'
    + '.pl-btn{position:fixed;right:14px;bottom:calc(68px + env(safe-area-inset-bottom));z-index:8999;'
    + 'width:34px;height:34px;border-radius:50%;border:1px solid rgba(0,0,0,.08);'
    + 'background:rgba(255,255,255,.94);color:#1f2328;font-size:14px;line-height:34px;text-align:center;'
    + 'box-shadow:0 4px 12px rgba(0,0,0,.14);cursor:pointer;user-select:none;backdrop-filter:blur(8px);'
    + 'opacity:.72;transition:opacity .18s}'
    + '.pl-btn:hover{opacity:1}'
    + 'html[data-theme="dark"] .pl-btn{background:rgba(32,33,36,.94);color:#e8eaed;'
    + 'border-color:rgba(255,255,255,.12)}'
    + '@media (max-width:420px){.pl-btn{display:none}}';

  /* ---------- 状态 ---------- */
  var items = [];      /* [{label, sub, icon, run, group}] */
  var sel = 0;
  var shown = [];

  function el(tag, cls, txt) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (txt !== undefined) { e.textContent = txt; }
    return e;
  }

  /* ---------- 动态数据：文件库四库计数 + 短链 ---------- */
  var dynamic = null;
  function loadDynamic() {
    if (dynamic !== null) { return; }
    dynamic = false;   /* 标记已请求，避免重复 */
    /* 只打一次轻量接口；失败就算了（未登录时就会失败） */
    fetch('api/hub.php?a=stats', { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) {
        var ct = r.headers.get('content-type') || '';
        if (ct.indexOf('json') < 0) { return null; }
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok) { return; }
        var c = d.counts || {};
        var names = { self: '自传', relay: '中转', run: '可预览', doc: '文档 MD' };
        Object.keys(c).forEach(function (k) {
          items.push({
            label: '文件库 · ' + (names[k] || k),
            sub: c[k] + ' 个条目',
            icon: '📁',
            group: '文件库',
            run: function () { location.href = 'files.html?lib=' + k; }
          });
        });
      })
      .catch(function () {});
    fetch('api/go.php?a=list', { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) {
        var ct = r.headers.get('content-type') || '';
        if (ct.indexOf('json') < 0) { return null; }
        return r.json();
      })
      .then(function (d) {
        if (!d || !d.ok || !d.list) { return; }
        d.list.slice(0, 40).forEach(function (x) {
          items.push({
            label: '/go/' + x.name + (x.title ? ' · ' + x.title : ''),
            sub: x.hits + ' 次',
            icon: '🔗',
            group: '短链',
            run: function () { window.open('go/' + x.name, '_blank', 'noopener'); }
          });
        });
      })
      .catch(function () {});
  }

  /* ---------- 建立索引 ---------- */
  function buildItems() {
    items = PAGES.map(function (p) {
      return {
        label: p[1],
        sub: p[0],
        icon: '↗',
        group: '页面',
        kw: (p[1] + ' ' + p[2] + ' ' + p[0]).toLowerCase(),
        run: function () {
          if (p[0].charAt(0) === '/') { window.open(p[0], '_blank', 'noopener'); }
          else { location.href = p[0]; }
        }
      };
    });
    loadDynamic();
  }

  /* ---------- 过滤 ---------- */
  function filter(q) {
    q = (q || '').trim().toLowerCase();
    if (q === '') { return items.slice(0, 40); }
    var out = [];
    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      var hay = (it.label + ' ' + (it.sub || '') + ' ' + (it.kw || '')).toLowerCase();
      /* 简单打分：开头命中 > 包含命中 */
      if (hay.indexOf(q) === 0) { out.unshift(it); }
      else if (hay.indexOf(q) >= 0) { out.push(it); }
    }
    return out.slice(0, 40);
  }

  /* ---------- 渲染 ---------- */
  var mask, box, input, list, foot;

  function render(q) {
    shown = filter(q);
    sel = 0;
    if (!shown.length) {
      list.innerHTML = '<div class="pl-empty">没有匹配项</div>';
      return;
    }
    var h = '';
    var lastGroup = '';
    shown.forEach(function (it, i) {
      if (it.group && it.group !== lastGroup) {
        h += '<div class="pl-grp">' + it.group + '</div>';
        lastGroup = it.group;
      }
      h += '<div class="pl-it' + (i === sel ? ' sel' : '') + '" data-i="' + i + '">'
        + '<span class="ic">' + it.icon + '</span>'
        + '<span class="tx">' + escHtml(it.label)
        + (it.sub ? '<span class="sub">' + escHtml(it.sub) + '</span>' : '')
        + '</span></div>';
    });
    list.innerHTML = h;
  }

  function escHtml(s) {
    return String(s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function highlight(i) {
    var nodes = list.querySelectorAll('.pl-it');
    if (!nodes.length) { return; }
    if (i < 0) { i = nodes.length - 1; }
    if (i >= nodes.length) { i = 0; }
    sel = i;
    Array.prototype.forEach.call(nodes, function (n, k) {
      n.classList.toggle('sel', k === i);
    });
    var act = nodes[i];
    if (act && act.scrollIntoView) { act.scrollIntoView({ block: 'nearest' }); }
  }

  function exec() {
    var it = shown[sel];
    if (!it) { return; }
    close();
    setTimeout(function () { it.run(); }, 30);
  }

  function open() {
    if (!mask) { build(); }
    mask.classList.add('on');
    box.classList.add('on');
    input.value = '';
    render('');
    setTimeout(function () { input.focus(); }, 40);
  }
  function close() {
    if (!mask) { return; }
    mask.classList.remove('on');
    box.classList.remove('on');
  }

  /* ---------- 构建 DOM ---------- */
  function build() {
    var st = document.createElement('style');
    st.textContent = css;
    document.head.appendChild(st);

    mask = el('div', 'pl-mask');
    box = el('div', 'pl-box');
    input = el('input', 'pl-in');
    input.setAttribute('placeholder', '跳到页面 / 文件库 / 短链…');
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('spellcheck', 'false');
    list = el('div', 'pl-list');
    foot = el('div', 'pl-foot');
    foot.innerHTML = '<span>↑↓ 选择</span><span>Enter 打开</span><span>Esc 关闭</span>'
      + '<span style="margin-left:auto">' + KEYTXT + '</span>';

    box.appendChild(input);
    box.appendChild(list);
    box.appendChild(foot);
    document.body.appendChild(mask);
    document.body.appendChild(box);

    /* 小圆钮：手机/触屏也能进 */
    var btn = el('div', 'pl-btn', '⌘');
    btn.setAttribute('role', 'button');
    btn.setAttribute('aria-label', '打开命令面板');
    btn.addEventListener('click', open);
    document.body.appendChild(btn);

    mask.addEventListener('click', close);

    input.addEventListener('input', function () { render(input.value); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); highlight(sel + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(sel - 1); }
      else if (e.key === 'Enter') { e.preventDefault(); exec(); }
      else if (e.key === 'Escape') { e.preventDefault(); close(); }
    });
    list.addEventListener('click', function (e) {
      var it = e.target.closest('.pl-it');
      if (!it) { return; }
      sel = +it.getAttribute('data-i');
      exec();
    });

    document.addEventListener('keydown', function (e) {
      var k = e.key ? e.key.toLowerCase() : '';
      if ((e.ctrlKey || e.metaKey) && k === 'k') {
        e.preventDefault();
        if (box.classList.contains('on')) { close(); } else { open(); }
        return;
      }
      if (k === 'escape' && box.classList.contains('on')) { close(); }
    });
  }

  /* ---------- 启动 ---------- */
  function ready(fn) {
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', fn); }
    else { fn(); }
  }
  ready(function () {
    buildItems();
    build();
  });
})(window);
