/* 名片页 Service Worker
 * 缓存更新策略：
 *  - 页面请求（导航）：网络优先，失败回退缓存 → 内容更新立即生效，断网可用
 *  - 静态资源：缓存优先（未命中才联网）
 *  - 发布新版本时：递增 VERSION 常量 → activate 删掉所有旧缓存 → 下个版本从零开始
 *
 * ⚠️ 这里有一条踩过坑才写下的硬规矩：**预缓存必须绕过 HTTP 缓存**。
 *   本站静态资源由 nginx 带了 `Cache-Control: max-age=43200`（12 小时）。
 *   如果 install 里直接把预缓存清单整个丢给缓存，这个请求会命中浏览器的 HTTP 缓存，
 *   把「12 小时内还没过期的旧文件」原样存进新版本的 SW 缓存 ——
 *   于是新 HTML 配旧 CSS，页面直接崩成没样式的一坨，
 *   而且因为已经进了 SW 缓存，之后刷新也一直坏着，普通人根本救不回来。
 *   解法就是 fetch 时带 `cache: 'reload'`（Workbox 预缓存内部也是这么干的）。
 *
 *   同理，原来「缓存优先 + 后台 fetch 回写」那套也删掉了：
 *   后台那次 fetch 一样会命中 HTTP 缓存，会把刚拿到的正确文件用旧副本覆盖回去，
 *   等于自断更新路。现在未命中才联网，且联网也走 cache:'reload'。
 *   代价是同一版本内不会后台重校验 —— 无所谓，反正每次部署都会升 VERSION，
 *   升版本 = 清空全部缓存 = 全部重新拉一遍。
 *
 * ⚠️ 光靠 `cache:'reload'` 还不够（2026-10-22 又栽了一次）。真正兜底的是**资源 URL 带版本号**：
 *   构建时把 HTML / 本文件里的 `css/app.css`、`js/store.js` 之类统一改写成 `...?v=<VERSION 的数字>`。
 *   原因是「导航 = 网络优先、静态资源 = 缓存优先」这套组合本身会错配：
 *   旧版 SW 还在跑的时候刷新一次，HTML 拿的是网络上的新版，CSS 却从旧 SW 缓存里吐出旧版，
 *   新类名在旧 CSS 里全都没有 → 页面塌成一堆大图标。
 *   URL 带版本号之后，新 HTML 要到的是**旧缓存里不存在的 key** → 必然回网络 → 必然是新文件。
 *   所以：**改版面必须升 VERSION**，它是资源版本号的唯一真相源（build.py 直接读它）。
 */
var VERSION = 'v74';   /* RT-BAR 实时刷新（前后台） */
var CACHE = 'card-' + VERSION;
/* 预缓存清单只放「首屏必经」的资源。刻意排除的三项及其原因：
 *   js/chart.umd.min.js  208KB —— 只有后台看图表时用，前台 4 页零引用，
 *                                 预缓存等于给每个首次访客白送 208KB
 *   qqcode-480.png           13KB —— QQ 面板默认隐藏，首访不必下；
 *                                 进入该 tab 后由运行时缓存接住
 *   avatar-512.jpg        17KB —— PWA 图标，装到桌面时浏览器自行抓取，无需离线留存
 *
 *  两份 CSS 都预缓存：页面在解析期按「认不认 @layer」二选一加载，
 *  而 SW 运行在 Worker 里没有 DOM、判断不了 —— 只缓存其中一份，另一类设备
 *  断网打开就是裸页面。两者合计约 120KB，换来「谁都离线可用」，值。 */
var ASSETS = ['./index.html', './message.html', './stats.html', './games.html',
              './css/app.css?v=74', './css/app.legacy.css?v=74', './css/ui2.css?v=74', './manifest.webmanifest?v=74',
              './avatar.jpg?v=74', './avatar-192.jpg?v=74', './qrcode-400.png?v=74',
              './js/store.js?v=74', './js/helpers.js?v=74', './js/common.js?v=74', './js/admin-entry.js?v=74'];

/* 强制走网络的 fetch：绕过 HTTP 缓存，确保拿到的是服务器当前那一份。
   个别老浏览器不认 cache:'reload'（构造 Request 时就抛），退回普通请求 ——
   宁可拿到 HTTP 缓存的副本，也不能让预缓存整体失败。 */
function fetchFresh(req){
  try {
    return fetch(req, { cache: 'reload' }).catch(function(){ return fetch(req); });
  } catch (e) {
    return fetch(req);
  }
}

self.addEventListener('install', function (e) {
  e.waitUntil(caches.open('mn-offline-v1').then(function (c) {
    return c.addAll(['/offline.html']).catch(function () {});
  }).then(function () { return self.skipWaiting(); }));
});

/* 原 install 逻辑保留在下方（同名监听器会叠加执行） */
self.addEventListener('install', function(e){
  e.waitUntil(
    caches.open(CACHE).then(function(cache){
      return Promise.all(ASSETS.map(function(u){
        return fetchFresh(u).then(function(res){
          if (res && res.ok) return cache.put(u, res);
        }).catch(function(){});
      }));
    }).then(function(){ return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function(e){
  e.waitUntil(
    caches.keys().then(function(keys){
      return Promise.all(keys.filter(function(k){
        return k !== CACHE;
      }).map(function(k){ return caches.delete(k); }));
    }).then(function(){ return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (e) {
  if (e.request.mode === 'navigate') {
    e.respondWith(fetch(e.request).catch(function () {
      return caches.match('/offline.html');
    }));
  }
});

self.addEventListener('fetch', function(e){
  if (e.request.method !== 'GET') return;
  var url = new URL(e.request.url);
  if (url.origin !== location.origin) return;          /* 仅接管同源请求 */
  if (url.pathname.indexOf('/api/') === 0) return;     /* API 请求不缓存，直接走网络（保证数据实时） */
  if (url.pathname.indexOf('/manage') === 0) return;   /* 蜜罐假后台绝不缓存 */
  if (url.pathname.indexOf('/admin/') === 0) return;   /* 后台页面不缓存（含登录态，且不宜离线留存） */
  /* 文件库（/d/ 取文件、/v/ 播放页）不接管：链接即私密凭证，
     不能让访客浏览器把别人的视频/文档存进离线缓存留在本地。 */
  if (url.pathname.indexOf('/d/') === 0 || url.pathname.indexOf('/v/') === 0) return;
  /* AI 看板（/ai/）不接管：它带 HTTP Basic 认证、内容全是实时数据，
     缓存了既无意义（离线也是空壳）又会让认证后的页面残留在本地。 */
  if (url.pathname.indexOf('/ai/') === 0) return;

  if (e.request.mode === 'navigate' || e.request.destination === 'document'){
    /* 导航请求：网络优先，断网回退缓存。
       只缓存 2xx —— 否则一次 500/502 会被写进缓存，之后断网一直吐错误页。 */
    e.respondWith(
      fetch(e.request).then(function(res){
        if (res && res.ok){
          var copy = res.clone();
          caches.open(CACHE).then(function(c){ c.put(e.request, copy); });
        }
        return res;
      }).catch(function(){
        return caches.match(e.request).then(function(hit){
          return hit || caches.match('./index.html');
        });
      })
    );
    return;
  }

  /* 其余资源：缓存优先；只有未命中才联网。
     联网这一路必须走 fetchFresh —— 否则一次联网会把 HTTP 缓存里的旧文件
     写进 SW 缓存，把本来正确的条目覆盖掉（见文件头的说明）。 */
  e.respondWith(
    caches.match(e.request).then(function(hit){
      if (hit) return hit;
      return fetchFresh(e.request).then(function(res){
        /* 只写 2xx；且只缓存同源 basic 响应，避免把 opaque 响应存成永久缓存 */
        if (res && res.ok && res.type === 'basic'){
          var copy = res.clone();
          caches.open(CACHE).then(function(c){ c.put(e.request, copy); });
        }
        return res;
      });
    })
  );
});

/* ---- 通知（2026-11-04）---- */
self.addEventListener('push', function (e) {
  var d = { title: '我有一个小站', body: '有新内容', url: '/' };
  try { if (e.data) { var j = e.data.json(); d = Object.assign(d, j); } } catch (err) {}
  e.waitUntil(self.registration.showNotification(d.title, {
    body: d.body, icon: 'avatar-192.jpg', badge: 'avatar-192.jpg', data: { url: d.url }
  }));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var url = (e.notification.data && e.notification.data.url) || '/';
  e.waitUntil(clients.matchAll({ type: 'window' }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      if (list[i].url.indexOf(url) >= 0 && 'focus' in list[i]) return list[i].focus();
    }
    if (clients.openWindow) return clients.openWindow(url);
  }));
});
