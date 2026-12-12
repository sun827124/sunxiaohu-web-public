/* ============================================================
 *  js/track.js —— 页面级访问明细上报（2026-12-10）
 *
 *  和 nginx access.log 的区别：
 *    nginx 只知道"有人请求了 /files.html"，
 *    这里知道"谁、从哪来、停在哪个页面多久、滚到多深、点了什么"。
 *
 *  上报三类事件（都用 sendBeacon，不阻塞渲染、关页也能发出去）：
 *    view  进入页面（带语言/时区/屏幕/视口/是否 PWA）
 *    stay  停留时长 + 滚动深度 + 点击次数（离开时发；长停留每 60s 补一次心跳）
 *    click 站内跳转（谁把人从 A 页带到了 B 页 —— 这是页面价值的核心指标）
 *
 *  隐私与尊重：
 *    · 不存 cookie、不做指纹、不跨站
 *    · 尊重 DNT（Do Not Track）：开着就不上报
 *    · 单页停留少于 1 秒不记（误触、闪电返回不算）
 *
 *  加载：<script src="js/track.js" defer></script>（放在 common.js 之后即可）
 * ========================================================== */
(function (w) {
  'use strict';
  if (w.__mnTrack) { return; }
  w.__mnTrack = 1;

  /* 尊重 DNT —— 号主自己也可能是开着的，别自作聪明绕过 */
  if (navigator.doNotTrack === '1' || w.doNotTrack === '1') { return; }

  var API = 'api/track.php';
  var visitId = 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
  var t0 = Date.now();
  var clicks = 0;
  var maxScroll = 0;
  var sentStay = false;
  var lastBeat = 0;

  function path() {
    /* 站内路径；带 ?lib=xxx 的库页面视作不同页面，方便区分四库 */
    var p = location.pathname;
    if (location.search) { p += location.search; }
    return p;
  }

  function tz() {
    try { return Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { return ''; }
  }

  function viewport() {
    return {
      vw: w.innerWidth || 0,
      vh: w.innerHeight || 0,
      dp: w.devicePixelRatio || 1,
      sa: (w.matchMedia && w.matchMedia('(display-mode: standalone)').matches) ? 1 : 0
    };
  }

  function send(obj) {
    var body;
    try { body = new Blob([JSON.stringify(obj)], { type: 'application/json' }); }
    catch (e) { return; }
    try {
      if (navigator.sendBeacon) {
        /* 204 响应 + keepalive：关页时也能发出去 */
        navigator.sendBeacon(API, body);
        return;
      }
    } catch (e) {}
    try {
      fetch(API, {
        method: 'POST', body: body, credentials: 'omit', keepalive: true,
        headers: { 'Content-Type': 'application/json' }
      }).catch(function () {});
    } catch (e) {}
  }

  /* ---------- 滚动深度 ---------- */
  function calcScroll() {
    var doc = document.documentElement;
    var h = Math.max(
      document.body ? document.body.scrollHeight : 0,
      doc ? doc.scrollHeight : 0
    );
    var vh = w.innerHeight || doc.clientHeight || 1;
    if (h <= vh) { return 100; }          /* 一屏放得下 = 看完了 */
    var sc = (w.pageYOffset || doc.scrollTop || 0) + vh;
    return Math.min(100, Math.max(0, Math.round(sc / h * 100)));
  }

  var scrollTimer = null;
  function onScroll() {
    if (scrollTimer) { return; }
    scrollTimer = setTimeout(function () {
      scrollTimer = null;
      var s = calcScroll();
      if (s > maxScroll) { maxScroll = s; }
    }, 240);
  }

  /* ---------- 停留上报 ---------- */
  function reportStay(force) {
    var dur = Math.round((Date.now() - t0) / 1000);
    if (dur < 1 && !force) { return; }
    var v = viewport();
    send({
      a: 'stay', v: visitId, p: path(),
      d: dur, s: Math.max(maxScroll, calcScroll()), c: clicks
    });
  }

  /* 长停留心跳：每 60 秒补一次，避免"看了 20 分钟"被记成"离开时才发"而丢失 */
  function beat() {
    var dur = Math.round((Date.now() - t0) / 1000);
    if (dur - lastBeat < 60) { return; }
    lastBeat = dur;
    send({
      a: 'beat', v: visitId, p: path(),
      d: dur, s: Math.max(maxScroll, calcScroll())
    });
  }

  /* ---------- 站内跳转 ---------- */
  function onDocClick(e) {
    clicks++;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a) { return; }
    var href = a.getAttribute('href') || '';
    if (!href || href.charAt(0) === '#') { return; }
    /* 只记站内跳转（外链另有 nginx 统计，且不该把用户带去外部也叫"站内流转"） */
    var same = href.charAt(0) !== '/' && href.indexOf('://') < 0;
    var host = '';
    try { host = new URL(href, location.href).host; } catch (err) { host = ''; }
    if (!same && host !== location.host) { return; }
    var tag = (a.textContent || '').trim().slice(0, 30) || (a.getAttribute('aria-label') || '');
    send({ a: 'click', v: visitId, p: path(), to: href.slice(0, 200), tag: tag });
    /* 点击即视为"这一页的价值兑现"，顺手记一次停留 */
    reportStay(true);
  }

  /* ---------- 启动 ---------- */
  function boot() {
    var v = viewport();
    send({
      a: 'view',
      p: path(),
      t: (document.title || '').slice(0, 120),
      r: (document.referrer || '').slice(0, 300),
      v: visitId,
      lg: navigator.language || '',
      tz: tz(),
      sc: (screen.width || 0) + 'x' + (screen.height || 0),
      vw: v.vw, vh: v.vh, dp: v.dp, sa: v.sa
    });

    maxScroll = calcScroll();
    w.addEventListener('scroll', onScroll, { passive: true });
    document.addEventListener('click', onDocClick, true);

    /* 离开：优先 pagehide（iOS 只有它可靠），visiblechange 补一刀 */
    document.addEventListener('pagehide', function () { reportStay(true); });
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') { reportStay(true); }
    });
    w.addEventListener('beforeunload', function () { reportStay(true); });

    /* 心跳：每 30 秒检查一次，够 60 秒才真发 */
    setInterval(function () {
      if (document.visibilityState === 'visible') { beat(); }
    }, 30000);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window);
