/*!
 * ChunkUp —— 文件库分块上传客户端（2026-11-29）
 *
 * 为什么要有它：原来三个上传入口各写一套 XMLHttpRequest，直接 POST 整个文件到
 * api/file_upload.php。一个 2GB 的单请求，弱网/切后台/手机断流一失败就全废，
 * 而且服务端必须把 nginx 和 PHP 的限制一起抬到 2GB。
 *
 * 现在统一走 api/file_chunk.php：
 *   init → chunk × N → finish        （每块独立重试 3 次，整体进度按字节算）
 *
 * 用法：
 *   ChunkUp.upload(file, {
 *     expDays: 0,                    // 有效期天数，0=永久
 *     note: '',                      // 备注名
 *     pv: 'pub',                     // 仅号主有效：pub/link/hide
 *     onProgress: function(p, s){},  // p=0..1 总进度，s=人类可读状态
 *     onStatus: function(s){}
 *   }).then(function(item){
 *     // item: {code,name,ext,kind,size,view,url,link_md,at,...}
 *   }).catch(function(err){ ... });   // err.message 是给人看的失败原因
 *
 * 也可以一次传多个：ChunkUp.uploadAll(files, opts, onEach)
 */
(function (w) {
  'use strict';

  var API = 'api/file_chunk.php';
  var RETRY = 3;
  var TIMEOUT = 15 * 60 * 1000;   /* 单块超时 15 分钟（2GB/4MB=512 块，每块都很小） */

  function apiBase() {
    /* 页面可能在根目录，也可能在 /admin/ 下 */
    var p = location.pathname;
    if (/\/admin\//.test(p)) { return '/api/file_chunk.php'; }
    return 'api/file_chunk.php';
  }

  function human(n) {
    n = Number(n || 0);
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  }

  /* 一次 XHR POST，带进度回调和超时 */
  function post(fd, onProg) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', apiBase(), true);
      xhr.timeout = TIMEOUT;
      if (onProg && xhr.upload) {
        xhr.upload.onprogress = function (e) {
          if (e.lengthComputable) { onProg(e.loaded, e.total); }
        };
      }
      xhr.onload = function () {
        var body = null;
        try { body = JSON.parse(xhr.responseText); } catch (e) { body = null; }
        if (!body) {
          reject(new Error('返回不是 JSON（HTTP ' + xhr.status + '）'));
          return;
        }
        if (xhr.status >= 200 && xhr.status < 300 && body.ok) { resolve(body); }
        else { reject(new Error(body.error || ('HTTP ' + xhr.status))); }
      };
      xhr.onerror = function () { reject(new Error('网络错误')); };
      xhr.ontimeout = function () { reject(new Error('请求超时')); };
      xhr.onabort = function () { reject(new Error('已取消')); };
      xhr.send(fd);
    });
  }

  function upload(file, opts) {
    opts = opts || {};
    var onProgress = opts.onProgress || function () {};
    var onStatus = opts.onStatus || function () {};
    var id = '';
    var cancelled = false;

    function status(s) { if (!cancelled) { onStatus(s); } }

    var initFd = new FormData();
    initFd.append('action', 'init');
    initFd.append('name', file.name || 'file');
    initFd.append('size', String(file.size));
    if (opts.note) { initFd.append('note', opts.note); }
    initFd.append('exp_days', String(opts.expDays || 0));
    if (opts.pv) { initFd.append('pv', opts.pv); }
    /* 2026-12-09：库归属（self/relay/run/doc）+ 自定义短码，仅号主生效 */
    if (opts.lib) { initFd.append('lib', opts.lib); }
    if (opts.code) { initFd.append('code', opts.code); }

    status('准备中…');
    return post(initFd).then(function (r) {
      id = r.id;
      var cs = r.chunk_size;
      var total = r.total;
      var sent = 0;          /* 已完成块累计字节 */
      var curLoaded = 0;     /* 当前块已发字节 */

      function tick() {
        var p = file.size > 0 ? (sent + curLoaded) / file.size : 0;
        onProgress(Math.min(1, p), '上传中 ' + Math.round(Math.min(1, p) * 100) + '% · ' +
          Math.min(total, Math.floor(sent / cs) + 1) + '/' + total + ' 块');
      }

      function sendChunk(i, attempt) {
        if (cancelled) { return Promise.reject(new Error('已取消')); }
        var start = i * cs;
        var end = Math.min(file.size, start + cs);
        var blob = file.slice(start, end);
        var fd = new FormData();
        fd.append('action', 'chunk');
        fd.append('id', id);
        fd.append('index', String(i));
        fd.append('chunk', blob, 'blob');

        curLoaded = 0;
        return post(fd, function (loaded) { curLoaded = loaded; tick(); }).then(function () {
          sent += (end - start);
          curLoaded = 0;
          tick();
        }).catch(function (e) {
          if (cancelled) { throw e; }
          if (attempt >= RETRY) { throw new Error('第 ' + (i + 1) + ' 块重试 ' + RETRY + ' 次仍失败：' + e.message); }
          status('第 ' + (i + 1) + ' 块失败，重试 ' + attempt + '/' + RETRY + '…');
          return new Promise(function (res) { setTimeout(res, 600 * attempt); })
            .then(function () { return sendChunk(i, attempt + 1); });
        });
      }

      /* 顺序传：每块都很小，顺序不会比并发慢多少，但服务端压力平稳、错误定位清楚 */
      var chain = Promise.resolve();
      for (var i = 0; i < total; i++) {
        (function (idx) { chain = chain.then(function () { return sendChunk(idx, 1); }); })(i);
      }

      return chain.then(function () {
        status('合并中…');
        var finFd = new FormData();
        finFd.append('action', 'finish');
        finFd.append('id', id);
        return post(finFd);
      }).then(function (r2) {
        onProgress(1, '完成');
        var item = (r2.list && r2.list[0]) || null;
        if (!item) { throw new Error('服务端没有返回文件信息'); }
        return item;
      }).catch(function (e) {
        /* 任何失败都通知服务端清理临时块，别把 60G 盘当垃圾场 */
        try {
          var ab = new FormData();
          ab.append('action', 'abort');
          ab.append('id', id);
          post(ab).catch(function () {});
        } catch (x) {}
        throw e;
      });
    });
  }

  /* 串行传多个文件，每个都完整走完再下一个（避免占满 FPM 子进程） */
  function uploadAll(files, opts, onEach) {
    var arr = Array.prototype.slice.call(files || []);
    var out = [];
    var i = 0;
    function next() {
      if (i >= arr.length) { return Promise.resolve(out); }
      var f = arr[i];
      var cur = i;
      i++;
      if (onEach) { onEach('start', cur, arr.length, f); }
      return upload(f, opts).then(function (item) {
        out.push(item);
        if (onEach) { onEach('ok', cur, arr.length, f, item); }
        return next();
      }, function (e) {
        out.push(null);
        if (onEach) { onEach('fail', cur, arr.length, f, e); }
        return next();
      });
    }
    return next();
  }

  w.ChunkUp = {
    upload: upload,
    uploadAll: uploadAll,
    human: human,
    apiBase: apiBase
  };
})(window);
