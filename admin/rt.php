<?php
/**
 * 后台 · 实时刷新组件（所有后台页共享，由 nav.php 统一 include）
 *
 * 目标：所有后台页面的数据都自己更新，不用手动刷新。
 * 原则（2026-11-05 号主定调）：
 *   · 自动刷新**永远不整页重载**——只做原地更新；
 *   · 页面若没有原地能力（既无 RT_REFRESH 也无 [data-rt]），
 *     或声明 RT_MODE='none'，则整个刷新条不出现（不用刷新就不给刷新的入口）。
 *
 *   ① 原地刷新（推荐，无闪烁）：页面里定义 window.RT_REFRESH = function(){…}
 *      · JS 渲染的列表（文件库/闪送/音乐/蜜罐日志）→ 直接调各自的 load()
 *      · 服务端渲染的区块 → 调 RT.regions()，它会把页面上带 data-rt="名字" 的容器
 *        用同 URL 重新抓回来的 HTML 原地换掉（不整页重载，不打断滚动与输入）
 *   ② 整页刷新（兜底，图表类页面用）：不带 RT_REFRESH 就走它
 *      · 保留滚动位置（sessionStorage）；正在输入/开着灯箱/页面在后台时自动跳过
 *
 * 页面可调：window.RT_MODE='manual' 默认关闭（如「接口」页每次刷新都要重测全部端点，费时）；
 *          window.RT_SEC_DEFAULT=60 自定义默认间隔。
 * 间隔与开关记在 localStorage，滚一次页面就一直有效。
 */
?>
<div id="rtBar" class="rtbar">
  <span id="rtDot" class="rtdot"></span>
  <label><input type="checkbox" id="rtOn"> 实时刷新</label>
  <select id="rtSec">
    <option value="10">10 秒</option><option value="30">30 秒</option><option value="60">1 分钟</option>
    <option value="180">3 分钟</option><option value="300">5 分钟</option>
  </select>
  <span id="rtTip" class="rttip">未启用</span>
  <button type="button" id="rtNow">立即刷新</button>
  <span id="rtNote" class="rtnote"></span>
</div>
<script>
(function(){
  var $ = function(id){ return document.getElementById(id); };
  var KeyOn = 'rt_on', KeySec = 'rt_sec';
  /* ⚠ 页面声明的 RT_MODE / RT_SEC_DEFAULT / RT_NOTE / RT_REFRESH 在 body 末尾才出现，
     而本组件是 nav.php 在 <body> 开头 include 的 —— 所以这些必须在页面脚本跑完之后再读，
     否则「默认手动」会失效、说明文字为空。见 boot()。 */
  var mode = 'auto';
  var st = { count: 0, lastAt: 0, refreshing: false, sec: 30, on: false, booted: false };
  window.RT = st;

  function fmt(t){ var d = new Date(t), p = function(n){ return (n < 10 ? '0' : '') + n; };
    return p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds()); }

  function tip(txt, color){ var e = $('rtTip'); if (!e) { return; } e.textContent = txt; if (color) { e.style.color = color; } }
  function dot(c){ var e = $('rtDot'); if (e) { e.style.background = c; } }

  /* 正在编辑 / 开着浮层 / 页面在后台 → 这一轮不刷，别打断用户 */
  function busy(){
    if (document.hidden) { return '页面在后台'; }
    var a = document.activeElement;
    if (a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT' || a.isContentEditable)) { return '正在输入'; }
    if (document.querySelector('.lb.on, .lightbox.show, [data-rt-pause]:not([hidden])')) { return '浮层打开中'; }
    return '';
  }

  /* 服务端渲染区块的原地替换：同 URL 重抓，把 [data-rt] 容器的内容换新 */
  st.regions = function(){
    var els = document.querySelectorAll('[data-rt]');
    if (!els.length) { return Promise.resolve(0); }
    return fetch(location.pathname + location.search, { credentials: 'same-origin', cache: 'no-store' })
      .then(function(r){ return r.ok ? r.text() : ''; })
      .then(function(html){
        if (!html) { return 0; }
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var n = 0;
        Array.prototype.forEach.call(els, function(el){
          var id = el.getAttribute('data-rt');
          var fresh = doc.querySelector('[data-rt="' + id + '"]');
          if (fresh && el.innerHTML !== fresh.innerHTML) { el.innerHTML = fresh.innerHTML; n++; }
        });
        return n;
      });
  };

  function refresh(manual){
    if (!st.booted || st.refreshing) { return; }
    var why = manual ? '' : busy();
    if (why) { tip('暂停（' + why + '）', '#b45309'); return; }
    st.refreshing = true; dot('#12a150');
    var job;
    if (typeof window.RT_REFRESH === 'function') {
      job = Promise.resolve().then(function(){ return window.RT_REFRESH(); });
    } else {
      job = st.regions();                         /* 服务端区块原地替换 */
    }
    job.then(function(){
      st.refreshing = false; st.count++; st.lastAt = Date.now();
      tip('已更新 ' + fmt(st.lastAt), '#0a7d3b'); dot('#12a150');
    }).catch(function(e){
      st.refreshing = false;
      console.warn('[RT] 原地刷新失败（不整页重载）', e);
      tip('刷新失败：' + (e && e.message ? e.message : '未知错误'), '#b91c1c');
      dot('#dc2626');
    });
  }

  /* （历史遗留）整页刷新已废弃；此段仅兼容旧书签带 rt_scroll 的场景 */
  try {
    var sv = sessionStorage.getItem('rt_scroll');
    if (sv !== null) {
      sessionStorage.removeItem('rt_scroll');
      var y = parseInt(sv, 10) || 0;
      if (y > 0) { setTimeout(function(){ window.scrollTo(0, y); }, 30); }
    }
  } catch (e) {}

  function boot(){
    if (st.booted) { return; }
    mode = window.RT_MODE || 'auto';
    /* 号主要求：不需要刷新的页面连入口都别给 */
    var canFn = (typeof window.RT_REFRESH === 'function');
    var canRegion = !!document.querySelector('[data-rt]');
    if (mode === 'none' || (!canFn && !canRegion)) {
      var bar = $('rtBar');
      if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
      return;
    }
    var defSec = parseInt(window.RT_SEC_DEFAULT || 30, 10) || 30;
    var on = $('rtOn'), sec = $('rtSec'), ne = $('rtNote');
    if (window.RT_NOTE && ne) { ne.textContent = window.RT_NOTE; }

    var o = null, s = 0;
    try { o = localStorage.getItem(KeyOn); s = parseInt(localStorage.getItem(KeySec) || '', 10); } catch (e) {}
    /* 用户手动调过就以他的为准；没调过才用页面默认（manual 页默认关） */
    st.on = (o === '1') ? true : (o === '0' ? false : (mode !== 'manual'));
    st.sec = s || defSec;

    if (on) { on.checked = st.on; }
    if (sec) { sec.value = String(st.sec); }
    if (!window.RT_REFRESH) {
      if (ne && !window.RT_NOTE) { ne.textContent = '整页刷新（图表类页面需要）'; }
    }
    st.booted = true;
    st.lastAt = Date.now();
    tip(st.on ? '就绪 · 每 ' + st.sec + ' 秒' : '未启用', st.on ? '#0a7d3b' : '#8a877e');
    setInterval(function(){
      if (!st.on || !st.booted) { return; }
      var wait = st.sec - Math.floor((Date.now() - st.lastAt) / 1000);
      if (wait > 0) { tip('下次 ' + wait + ' 秒'); return; }
      refresh(false);
    }, 1000);
  }

  /* UI 绑定（不依赖页面声明的变量，可以立刻做） */
  var on0 = $('rtOn'), sec0 = $('rtSec'), now0 = $('rtNow');
  if (on0) {
    on0.addEventListener('change', function(){
      st.on = on0.checked; st.lastAt = Date.now();
      try { localStorage.setItem(KeyOn, st.on ? '1' : '0'); } catch (e) {}
      tip(st.on ? '已启用' : '已关闭', st.on ? '#0a7d3b' : '#8a877e');
      if (st.on) { refresh(true); }
    });
  }
  if (sec0) {
    sec0.addEventListener('change', function(){
      st.sec = parseInt(sec0.value, 10) || 30; st.lastAt = Date.now();
      try { localStorage.setItem(KeySec, String(st.sec)); } catch (e) {}
      tip('间隔 ' + st.sec + ' 秒');
    });
  }
  if (now0) { now0.addEventListener('click', function(){ refresh(true); }); }

  /* 页面脚本跑完后启动（DOMContentLoaded 之后再让一格，确保末尾的脚本已执行） */
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function(){ setTimeout(boot, 0); });
  } else {
    setTimeout(boot, 0);
  }

  document.addEventListener('visibilitychange', function(){
    if (!document.hidden && st.on && st.booted) { st.lastAt = Date.now(); refresh(false); }
  });
})();
</script>