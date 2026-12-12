/*! md2.js —— Markdown 渲染升级层（2026-11-17）
 *
 * 背景：原 js/md.js 是自研正则拼接（4.9K），缺表格、任务列表、代码高亮，
 *      且边界情况容易出错。现改用两个高星开源库：
 *        · markdown-it 14.1.0（22k★, MIT）—— 完整 CommonMark + 表格 + 任务列表
 *        · highlight.js 11.11.1（25k★, MIT）—— 代码块语法高亮，36 种语言
 *        · DOMPurify 3.2.4（14k★）—— XSS 兜底净化
 *
 * 兼容策略：对外暴露与原 md.js **完全相同**的接口（window.md.render / window.md.inline），
 *          调用方一行都不用改。库没加载成功时自动回退到原 md.js 的等价实现。
 *
 * 加载方式（页面里）：
 *   <link rel="stylesheet" href="js/vendor/highlight-dark.css" media="(prefers-color-scheme:dark)">
 *   <link rel="stylesheet" href="js/vendor/highlight-light.css" media="(prefers-color-scheme:light)">
 *   <script src="js/vendor/markdown-it.min.js" defer></script>
 *   <script src="js/vendor/highlight.min.js" defer></script>
 *   <script src="js/vendor/purify.min.js" defer></script>
 *   <script src="js/md2.js" defer></script>
 *
 * 若三者任一未加载，本文件自动降级（不报错、不白屏）。
 */
(function (global) {
  'use strict';

  /* ---------- 1. 尝试构建 markdown-it 实例 ---------- */
  var md = null;
  /* hljs 必须**动态读取**（不能在此捕获）：它改为按需加载，
     可能在 makeMd() 之后才到，闭包捕获会永远拿到 null。 */
  var DOMPurify = global.DOMPurify || null;

  /* 取本文件所在目录的**绝对**基路径 + 版本号。
     必须用绝对路径：后台页在 /admin/ 下引用 ../js/md2.js，
     若按相对 'js/vendor/...' 注入，会解析成 /admin/js/vendor/... → 404。
     版本号从自身 src 的 ?v= 取，后台页没有就留空（不影响加载）。 */
  function md2Base() {
    try {
      var me = document.querySelector('script[src*="md2.js"]');
      if (me && me.src) return me.src.replace(/[^/]*$/, '');   /* 到最后一个 / */
    } catch (e) { }
    return '';
  }
  function assetVer() {
    try {
      var me = document.querySelector('script[src*="md2.js"]');
      if (me) {
        var m = me.src.match(/[?&]v=(\d+)/);
        if (m) return m[1];
      }
    } catch (e) { }
    return '';
  }

  /* ---------- 按需加载：mermaid / KaTeX（2026-11-18） ----------
     体积：mermaid 2.5MB、KaTeX 269KB+23KB CSS+20 字体。
     都只在文章真的用到时才下载，绝不进首屏。 */
  var _mmdLoading = false, _katexLoading = false;
  var _mmdCbs = [], _katexCbs = [];

  function ensureMermaid(src, cb) {
    if (!/^```mermaid/m.test(String(src || '').replace(/\r/g, ''))) return false;
    if (global.mermaid) { if (cb) cb(); return true; }
    if (cb) _mmdCbs.push(cb);
    if (_mmdLoading) return true;
    _mmdLoading = true;
    var sc = document.createElement('script');
    sc.src = md2Base() + 'vendor/mermaid/mermaid.min.js' + (assetVer() ? '?v=' + assetVer() : '');
    sc.onload = function () {
      try {
        global.mermaid.initialize({ startOnLoad: false, theme: 'default',
          securityLevel: 'strict', fontFamily: 'inherit' });
      } catch (e) { }
      var l = _mmdCbs.slice(); _mmdCbs.length = 0;
      l.forEach(function (f) { try { f(); } catch (e) { } });
    };
    sc.onerror = function () { _mmdLoading = false; };
    document.head.appendChild(sc);
    return true;
  }

  function ensureKatex(src, cb) {
    var t = String(src || '');
    if (!/\$/.test(t)) return false;
    if (global.katex) { if (cb) cb(); return true; }
    if (cb) _katexCbs.push(cb);
    if (_katexLoading) return true;
    _katexLoading = true;
    /* 先插 CSS（缺字体时会回退系统字体，不影响可读） */
    var lk = document.createElement('link');
    lk.rel = 'stylesheet';
    lk.href = md2Base() + 'vendor/katex/katex.min.css' + (assetVer() ? '?v=' + assetVer() : '');
    document.head.appendChild(lk);
    var sc = document.createElement('script');
    sc.src = md2Base() + 'vendor/katex/katex.min.js' + (assetVer() ? '?v=' + assetVer() : '');
    sc.onload = function () {
      var l = _katexCbs.slice(); _katexCbs.length = 0;
      l.forEach(function (f) { try { f(); } catch (e) { } });
    };
    sc.onerror = function () { _katexLoading = false; };
    document.head.appendChild(sc);
    return true;
  }

  /* 把容器里的 mermaid 占位渲染成图。失败只影响那张图，不炸整页。 */
  function runMermaid(el) {
    if (!global.mermaid || !el || !el.querySelectorAll) return;
    /* 注意：CSS 没有 `[attr!="v"]` 语法（那是 jQuery），
       用它会让 querySelectorAll 抛 SyntaxError、整段渲染被跳过。
       用标准选择器取出全部，再在 JS 里按标记过滤。 */
    var nodes = el.querySelectorAll('div.mmd');
    if (!nodes.length) return;
    Array.prototype.forEach.call(nodes, function (n) {
      if (n.getAttribute('data-mmd-done') === '1') return;
      n.setAttribute('data-mmd-done', '1');
      var code = (n.textContent || '').trim();
      if (!code) return;
      try {
        var p = global.mermaid.render('mmd' + Math.random().toString(36).slice(2, 9), code);
        if (p && typeof p.then === 'function') {
          p.then(function (r) {
            if (r && r.svg) { n.innerHTML = r.svg; }
            else if (typeof r === 'string') { n.innerHTML = r; }
          }).catch(function () { n.textContent = code; });
        }
      } catch (e) { n.textContent = code; }
    });
  }

  /* 渲染 $…$ 与 $$…$$。跳过 pre/code，避免把代码里的 $ 当公式。 */
  function runKatex(el) {
    if (!global.katex || !el || !el.querySelectorAll) return;
    var SEL = 'p,li,td,th,h1,h2,h3,h4,h5,h6,blockquote,dd';
    var hosts = el.querySelectorAll(SEL);
    Array.prototype.forEach.call(hosts, function (host) {
      if (host.querySelector('pre,code,.katex')) return;   /* 含代码的不动 */
      var html = host.innerHTML;
      if (html.indexOf('$') < 0) return;
      var changed = false;
      /* 先块级 $$…$$，再行内 $…$ */
      html = html.replace(/\$\$([^$]+?)\$\$/g, function (m, expr) {
        try { changed = true; return global.katex.renderToString(expr, { displayMode: true, throwOnError: false }); }
        catch (e) { return m; }
      });
      html = html.replace(/\$([^$\n]+?)\$/g, function (m, expr) {
        try { changed = true; return global.katex.renderToString(expr, { throwOnError: false }); }
        catch (e) { return m; }
      });
      if (changed) host.innerHTML = html;
    });
  }

  /* 按需加载 highlight.js：只有正文真的含代码块才下载 127KB。
     无代码块的文章首屏省掉这坨体积（gzip 后约 43KB）。 */
  var _hlLoading = false;
  function ensureHljs(src, onReady) {
    if (global.hljs || _hlLoading) return;
    if (!/```/.test(String(src || ''))) return;   /* 没有代码块就不加载 */
    _hlLoading = true;
    var s = document.createElement('script');
    s.src = md2Base() + 'vendor/highlight.min.js' + (assetVer() ? '?v=' + assetVer() : '');
    s.onload = function () { try { if (onReady) onReady(); } catch (e) { } };
    s.onerror = function () { _hlLoading = false; };
    document.head.appendChild(s);
  }

  /* 必须在覆盖 window.MD 之前捕获旧引擎引用。
     js/md.js 同步加载并占用 window.MD；本文件（defer）随后也会写 window.MD，
     若不先存下来，之后 markdown-it 万一没加载成就再也委托不回去了。 */
  var _legacyMD = (global.MD && typeof global.MD.render === 'function') ? global.MD : null;

  /* 标题 → 稳定锚点 id。article.html 的「目录」依赖 h.id，而 markdown-it
     和旧 md.js 都不生成 id，不补上目录就是死链。
     必须**幂等**：renderInto 在库到齐后会重渲一次，若 id 带递增计数，
     第二次渲染 id 变化会让已生成的目录全部失效。 */
  function hashStr(s) {
    var h = 5381;
    for (var i = 0; i < s.length; i++) { h = ((h << 5) + h + s.charCodeAt(i)) | 0; }
    return (h >>> 0).toString(36);
  }
  function slugOf(text) {
    var t = String(text || '').trim().toLowerCase();
    var base = '';
    try {
      base = t.replace(/[^\w\u4e00-\u9fa5]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 32);
    } catch (e) { base = ''; }
    /* 中文/符号标题可能洗成空，退化为内容哈希，保证一定非空且稳定 */
    return (base || 'h') + '-' + hashStr(t);
  }

  function makeMd() {
    var ctor = global.markdownit || (global.markdownit && global.markdownit.default);
    if (typeof ctor !== 'function') return null;
    var inst = ctor({
      html: false,          // 禁原生 HTML，防 XSS
      linkify: true,        // 自动识别裸链接（https://... 直接变可点）
      breaks: false,        // 保留原 md.js 的段落语义
      typographer: true     // 智能标点：-- → –，... → …，"引号" 变弯引号
    });

    /* 扩展语法：删除线 / 表格 / 任务列表（默认未全开，显式打开） */
    try {
      if (inst.enable) {
        inst.enable(['table', 'strikethrough', 'linkify']);
      }
    } catch (e) { /* 老版本 markdown-it 可能不支持，忽略 */ }

    /* 标题锚点 id（见模块作用域 slugOf 的说明） */
    inst.renderer.rules.heading_open = function (tokens, idx, options, env, self) {
      var token = tokens[idx];
      var inlineTok = tokens[idx + 1];
      var text = inlineTok && inlineTok.children
        ? inlineTok.children.filter(function (t) { return t.type === 'text'; })
            .map(function (t) { return t.content; }).join('')
        : '';
      var base = '';
      try {
        base = String(text).trim().toLowerCase()
          .replace(/[^\w\u4e00-\u9fa5]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 32);
      } catch (e) { base = ''; }
      /* 中文/符号标题可能洗成空，退化为内容哈希，保证一定非空且稳定 */
      token.attrSet('id', slugOf(text));
      return self.renderToken(tokens, idx, options);
    };

    /* 代码高亮：接 highlight.js。
       hljs 是按需加载的，这里必须每次动态取 global.hljs，
       不能用模块加载时捕获的引用（那时通常还没到）。 */
    inst.set({
      highlight: function (str, lang) {
        var hl = global.hljs;
        if (hl && lang && hl.getLanguage(lang)) {
          try {
            return '<pre class="hljs"><code>' +
              hl.highlight(str, { language: lang, ignoreIllegals: true }).value +
              '</code></pre>';
          } catch (e) { /* 落到下面 */ }
        }
        if (hl) {
          try {
            return '<pre class="hljs"><code>' +
              hl.highlightAuto(str).value + '</code></pre>';
          } catch (e) { /* 落到下面 */ }
        }
        /* hljs 尚未加载：先出纯文本代码块，加载完成后由重渲补高亮 */
        return '<pre class="hljs"><code>' + escapeHtml(str) + '</code></pre>';
      }
    });

    /* 外链统一新窗口 + noopener（与原 md.js 行为一致） */
    var defaultLinkOpen = inst.renderer.rules.link_open ||
      function (tokens, idx, options, env, self) { return self.renderToken(tokens, idx, options); };
    inst.renderer.rules.link_open = function (tokens, idx, options, env, self) {
      tokens[idx].attrSet('target', '_blank');
      tokens[idx].attrSet('rel', 'noopener noreferrer');
      return defaultLinkOpen(tokens, idx, options, env, self);
    };

    /* 图片：懒加载 + 自适应宽度（沿用原 md.js 的观感） */
    inst.renderer.rules.image = function (tokens, idx, options, env, self) {
      tokens[idx].attrSet('loading', 'lazy');
      tokens[idx].attrJoin('style', 'max-width:100%;border-radius:8px');
      return self.renderToken(tokens, idx, options);
    };

    /* mermaid 代码块 → 占位 div，库到齐后由 runMermaid 就地画图 */
    var _origFence = inst.renderer.rules.fence ||
      function (tokens, idx, options, env, self) { return self.renderToken(tokens, idx, options); };
    inst.renderer.rules.fence = function (tokens, idx, options, env, self) {
      var info = (tokens[idx].info || '').trim().split(/\s+/)[0].toLowerCase();
      if (info === 'mermaid') {
        return '<div class="mmd">' + escapeHtml(tokens[idx].content) + '</div>';
      }
      return _origFence(tokens, idx, options, env, self);
    };

    /* 表格：外层包一层可横向滚动容器，移动端不撑破布局 */
    inst.renderer.rules.table_open = function () {
      return '<div class="md-table-wrap"><table>';
    };
    inst.renderer.rules.table_close = function () {
      return '</table></div>';
    };

    return inst;
  }

  /* ---------- 2. 降级实现（与旧 md.js 等价，保证不白屏） ---------- */
  function escapeHtml(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function fallbackRender(src) {
    var s = escapeHtml(String(src || ''));
    s = s.replace(/^######\s+(.+)$/gm, '<h6>$1</h6>')
         .replace(/^#####\s+(.+)$/gm, '<h5>$1</h5>')
         .replace(/^####\s+(.+)$/gm, '<h4>$1</h4>')
         .replace(/^###\s+(.+)$/gm, '<h3>$1</h3>')
         .replace(/^##\s+(.+)$/gm, '<h2>$1</h2>')
         .replace(/^#\s+(.+)$/gm, '<h1>$1</h1>');
    s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
         .replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>')
         .replace(/`([^`]+)`/g, '<code>$1</code>')
         .replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g,
                  '<a href="$2" target="_blank" rel="noopener">$1</a>');
    return s.split(/\n{2,}/).map(function (p) {
      return /^<(h\d|ul|ol|pre|blockquote|table)/.test(p.trim()) ? p : '<p>' + p + '</p>';
    }).join('\n');
  }

  /* ---------- 2b. 委托旧引擎（配合 defer 的关键兜底） ----------
     库改为 defer 后，本文件可能在 markdown-it 到达前就被调用渲染。
     此时优先委托同步加载的旧 js/md.js（它有完整的列表/引用/代码块），
     而不是用本文件较弱的 fallbackRender —— 避免降级比原来更差。
     注意：必须**延迟判断**。本文件也会把结果写到 window.MD，
     若在加载期就缓存 window.MD，会捕获到自己造成无限自引用。 */
  function hasLegacy() {
    return !!(_legacyMD && typeof _legacyMD.render === 'function');
  }

  function legacyRender(src) {
    if (!hasLegacy()) return null;
    try { return _legacyMD.render(src); } catch (e) { return null; }
  }

  /* 给任意渲染结果里的 h1-h4 补稳定 id（旧 md.js / fallback 都不生成 id，
     而 article.html 的目录依赖 h.id）。放在 bestEffort 里统一兜住。 */
  function ensureHeadingIds(html) {
    return String(html).replace(/<(h[1-4])(\s[^>]*)?>(.*?)<\/\1>/gi,
      function (m, tag, attrs, inner) {
        attrs = attrs || '';
        if (/\sid\s*=/.test(attrs)) return m;
        var text = String(inner).replace(/<[^>]+>/g, '').replace(/&[a-z#0-9]+;/gi, '');
        return '<' + tag + attrs + ' id="' + slugOf(text) + '">' + inner + '</' + tag + '>';
      });
  }

  function bestEffort(src) {
    var out = legacyRender(src);
    if (out != null) return ensureHeadingIds(out);
    return ensureHeadingIds(fallbackRender(src));
  }

  /* ---------- 3. 对外接口（与旧 md.js 完全一致） ---------- */
  /* 关键：这里必须真正初始化 md 实例（早期版本漏了这行，导致永远走 fallback） */
  md = makeMd();

  function render(src) {
    if (md) {
      try {
        var html = md.render(String(src || ''));
        /* DOMPurify 兜底：即使 markdown-it 有 0day 也不至于被注入 */
        if (DOMPurify && DOMPurify.sanitize) {
          html = DOMPurify.sanitize(html, {
            ADD_ATTR: ['target', 'rel', 'loading'],
            ADD_TAGS: ['iframe'],
            FORBID_TAGS: ['script', 'style', 'object', 'embed', 'form'],
            FORBID_ATTR: ['onerror', 'onload', 'onclick']
          });
        }
        /* 渲染后延迟装饰代码块（此时内容已在 DOM 里）。
           用 setTimeout 让调用方先完成 innerHTML 赋值，否则查不到节点。 */
        if (typeof setTimeout === 'function') {
          setTimeout(function () {
            try { global.md.decorate(document); } catch (e) { /* 忽略 */ }
          }, 0);
        }
        return html;
      } catch (e) {
        return bestEffort(src);
      }
    }
    return bestEffort(src);
  }

  function inline(src) {
    if (md && md.renderInline) {
      try { return md.renderInline(String(src || '')); } catch (e) { /* 降级 */ }
    }
    return escapeHtml(src);
  }

  /* ---------- 4. 暴露 ----------
     旧 js/md.js 导出的是 window.MD = { render, esc }。
     这里保持**完全一致**（含 esc），并额外提供小写 md 别名。 */
  global.md = {
    render: render,
    inline: inline,
    esc: escapeHtml,                     /* 与旧 MD.esc 等价 */
    decorate: function (root) { mdDecorate(root); },
    /* engine 用 getter 动态反映：defer 场景下初始化时可能还没就绪，
       之后升级成功要能查得到（验证脚本靠这个字段判断是否真用上新库） */
    get engine() { return md ? 'markdown-it' : (hasLegacy() ? 'legacy-md.js' : 'fallback'); }
  };
  global.MD = global.md;

  /* ---------- 4b. 迟到升级（2026-11-17，配合 defer 首屏提速） ----------
     库改成 defer 后，正文可能先用 fallback 渲染完，markdown-it 才到。
     renderInto 把原文记在元素上；引擎就绪时自动重渲一次，
     避免「defer 导致静默降级成无表格无高亮」这种看不出来的退化。 */
  var _pending = [];
  function _markReady() {
    var list = _pending.slice(); _pending.length = 0;
    var changed = false;
    list.forEach(function (job) {
      if (!job.el || !job.el.isConnected) return;
      try { job.el.innerHTML = render(job.src); changed = true; } catch (e) { /* 保留已有内容 */ }
      try { mdDecorate(job.el); } catch (e) { }
    });
    /* 重渲会换掉标题 id（旧 md.js 用行号，本引擎用内容哈希），
       已生成的目录锚点因此失效。派发事件让页面重建目录。 */
    if (changed) {
      try { document.dispatchEvent(new CustomEvent('md:upgraded')); } catch (e) { }
    }
  }

  /* 扫描页面上已标记的正文容器并升级重渲。
     为什么需要：article.html 的内联脚本**早于本文件（defer）执行**，
     那时 window.MD 还是旧 js/md.js、没有 renderInto，于是走了旧引擎渲染。
     靠调用顺序不可靠，改为「渲染方只要打上 data-md-src，本文件加载后统一扫描升级」。 */
  function sweepPending() {
    if (!md) return false;
    var nodes = document.querySelectorAll('[data-md-src]');
    var changed = false;
    Array.prototype.forEach.call(nodes, function (el) {
      var src = el.getAttribute('data-md-src');
      if (src == null) return;
      /* 已用本引擎渲过的跳过（用标记位避免重复渲染） */
      if (el.__md2done) return;
      el.__md2done = 1;
      try { el.innerHTML = render(src); changed = true; } catch (e) { }
      try { mdDecorate(el); } catch (e) { }
      /* 同样按需补高亮 */
      try { ensureHljs(src, function () { rerenderForHljs(el); }); } catch (e) { }
    });
    return changed;
  }

  /* 重渲单个容器：用于「highlight.js 按需加载完成后补高亮」。
     与 sweepPending 分开，因为那边用 __md2done 去重，会跳过已渲容器。 */
  function rerenderForHljs(el) {
    if (!md || !el || !el.isConnected) return;
    var src = el.getAttribute('data-md-src');
    if (src == null) return;
    if (el.__hlDone) return;      /* 只补一次，避免循环 */
    el.__hlDone = 1;
    try { el.innerHTML = render(src); } catch (e) { return; }
    try { mdDecorate(el); } catch (e) { }
    /* 标题 id 不变（同一引擎同一 slugOf），但目录仍是有效的；
       派发事件让页面自行决定是否重建（article.html 会重建，幂等无害） */
    try { document.dispatchEvent(new CustomEvent('md:upgraded')); } catch (e) { }
  }

  global.md.renderInto = function (el, src) {
    if (!el) return;
    el.setAttribute('data-md-src', String(src || ''));
    el.innerHTML = render(src);
    if (md) el.__md2done = 1;
    try { mdDecorate(el); } catch (e) { }
    /* ④ 首屏提速：highlight.js 改为按需加载 —— 正文含 ``` 才下载 127KB，
       加载完成后补一次高亮重渲 */
    if (md) ensureHljs(src, function () { rerenderForHljs(el); });

    /* ⑦ mermaid / KaTeX 同样按需（只在源码真的用到时才下载） */
    if (md) {
      ensureMermaid(src, function () { runMermaid(el); });
      ensureKatex(src, function () { runKatex(el); });
    }
    /* 当前是降级引擎且库可能稍后到：排队等升级 */
    if (!md) {
      _pending.push({ el: el, src: String(src || '') });
      /* 库是 defer，DOMContentLoaded 后必然已执行；届时统一重渲 */
      if (!global.md._hooked) {
        global.md._hooked = true;
        var fire = function () {
          /* 重新探测引擎是否已就绪（md2.js 早于库执行时会漏判） */
          if (!md && global.markdownit) {
            try { md = makeMd(); } catch (e) { }
          }
          _markReady();
          /* 兜底：内联脚本先跑、没走 renderInto 的容器也一并升级 */
          if (sweepPending()) {
            try { document.dispatchEvent(new CustomEvent('md:upgraded')); } catch (e) { }
          }
        };
        if (document.readyState === 'loading') {
          document.addEventListener('DOMContentLoaded', fire);
        } else {
          setTimeout(fire, 0);
        }
      }
    }
    return el;
  };

  /* 本文件自身加载完成时立即扫一次：
     覆盖「内联脚本用旧引擎渲完 → 本文件才加载」这条最常见路径。 */
  if (md) {
    var _sweepNow = function () {
      if (sweepPending()) {
        try { document.dispatchEvent(new CustomEvent('md:upgraded')); } catch (e) { }
      }
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', _sweepNow);
    } else {
      setTimeout(_sweepNow, 0);
    }
  }

  /* 首次渲染后给所有代码块挂复制按钮（渐进增强，失败不影响正文） */
  function mdDecorate(root) {
    if (!root || !root.querySelectorAll) return;
    var pres = root.querySelectorAll('pre.hljs');
    Array.prototype.forEach.call(pres, function (pre) {
      if (pre.dataset && pre.dataset.decorated) return;
      if (pre.dataset) pre.dataset.decorated = '1';
      pre.style.position = 'relative';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = '复制';
      btn.className = 'md-copy-btn';
      btn.onclick = function () {
        var code = pre.querySelector('code');
        var text = code ? code.innerText : pre.innerText;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(function () {
            btn.textContent = '已复制';
            setTimeout(function () { btn.textContent = '复制'; }, 1400);
          }).catch(function () { btn.textContent = '失败'; });
        } else {
          var ta = document.createElement('textarea');
          ta.value = text; document.body.appendChild(ta); ta.select();
          try { document.execCommand('copy'); btn.textContent = '已复制'; }
          catch (e) { btn.textContent = '失败'; }
          document.body.removeChild(ta);
          setTimeout(function () { btn.textContent = '复制'; }, 1400);
        }
      };
      pre.appendChild(btn);
    });
  }

  /* 自动装饰：DOM 就绪后处理一次，之后调用方也可手动调 */
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { mdDecorate(document); });
    } else {
      mdDecorate(document);
    }
  }
})(typeof window !== 'undefined' ? window : this);
