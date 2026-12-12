/* ============================================================
 * 统一数据层 · MNStore
 *
 *  数据源：**本站 MySQL**（经 api/*.php 读写）。
 *  单一后端，无备选、不回落 —— 接口不可用时明确失败，
 *  由各页面自己的兜底逻辑处理（如 games.html 用构建快照）。
 *
 *  HTTP 约定：
 *    GET  /api/games.php                     → { ok, list, count }
 *    GET  /api/comment.php?limit=&before=    → 游标分页 { list, total, before, has_more }
 *    POST /api/comment.php                   → 新增留言 { nick, text }
 *    DEL  /api/comment.php?id=&secret=       → 删除留言（管理员）
 *    POST /api/visit.php                     → 访客打点 / 停留时长上报
 *    GET  /api/visit.php?limit=&secret=      → 访客列表（管理员）
 *    GET  /api/settings.php                  → 站点文案（后台「前台内容」存的那份）
 *
 *  2026-10-06：原「云数据库」分支与静态备份站已按用户要求整体移除，
 *              本站只保留自建 MySQL 这一条数据链路。
 * ========================================================== */
(function () {
  'use strict';

  /* ---------------- 请求小工具 ---------------- */
  function reqJson(url, opts) {
    var o = { credentials: 'omit', cache: 'no-store' };
    if (opts) for (var k in opts) if (opts.hasOwnProperty(k)) o[k] = opts[k];
    return fetch(url, o)
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; });
  }

  /* ---------------- 接口实现 ---------------- */
  var API = {
    /* 游戏好友列表（公开） */
    games: function () {
      return reqJson('api/games.php').then(function (d) {
        return (d && d.ok) ? (d.list || []) : null;
      });
    },

    /* 留言列表：游标分页 list(limit, before)
       返回 { list, total, limit, cursor, hasMore }；cursor = 本页最后一条 id */
    comments: function (limit, before) {
      var lim = limit || 20;
      var url = 'api/comment.php?limit=' + encodeURIComponent(lim)
              + '&before=' + encodeURIComponent(before || 0);
      return reqJson(url).then(function (d) {
        if (!d || !d.ok) return null;
        var list = d.list || [];
        return {
          list: list,
          total: (typeof d.total === 'number') ? d.total : list.length,
          limit: lim,
          cursor: (typeof d.before === 'number') ? d.before : 0,
          hasMore: !!d.has_more
        };
      });
    },

    /* 新增留言（2026-11-08 修：原实现只收 nick/text，
       上层传的 email 被静默丢弃 → 邮箱通知实际失效；
       同时补 parent_id 支持楼中楼） */
    addComment: function (nick, text, email, parentId) {
      return fetch('api/comment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'omit',
        body: JSON.stringify({ nick: nick, text: text,
                               email: email || '', parent_id: parentId || 0 })
      }).then(function (r) {
        if (r.status === 429) {
          var e = new Error('留言太频繁，请稍后再试');
          e.fatal = true;
          throw e;
        }
        if (!r.ok) return null;
        return r.json().then(function (d) { return (d && d.ok) ? true : null; });
      });
    },

    /* 点赞：resolve 出服务端最新计数（数字），失败 resolve null。
       不做重试 —— 点个赞而已，失败了按钮会自己恢复可点。 */
    likeComment: function (id) {
      return fetch('api/comment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'omit',
        body: JSON.stringify({ action: 'like', id: id })
      }).then(function (r) {
        if (!r.ok) return null;
        return r.json().then(function (d) {
          return (d && d.ok && typeof d.likes === 'number') ? d.likes : null;
        });
      });
    },

    /* 删除留言（管理员） */
    removeComment: function (id, secret) {
      return reqJson('api/comment.php?id=' + encodeURIComponent(id)
                   + '&secret=' + encodeURIComponent(secret), { method: 'DELETE' })
        .then(function (d) { return (d && d.ok) ? true : null; });
    },

    /* 站点文案（公开配置）
       后台「前台内容」存进去的那份；键没存过就是空串 —— 调用方一律
       「空串 → 保留页面内置默认值」，不要用空串去覆盖界面。 */
    settings: function () {
      return reqJson('api/settings.php').then(function (d) {
        return (d && d.ok) ? d : null;
      });
    },

    /* 随手记（关于页「现在」）：公开读最新几条
       返回 [{id, text, at}]；接口不可用/表还没建 → null，调用方保持原样。 */
    notes: function (limit) {
      return reqJson('api/notes.php?limit=' + encodeURIComponent(limit || 5))
        .then(function (d) {
          return (d && d.ok) ? (d.list || []) : null;
        });
    },

    /* 访客打点 */
    addVisit: function (payload) {
      return fetch('api/visit.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'omit', cache: 'no-store', keepalive: true,
        body: JSON.stringify(payload)
      }).then(function (r) { return r.ok ? true : null; });
    },

    /* 访客列表（管理员） */
    visits: function (limit, secret) {
      return reqJson('api/visit.php?limit=' + encodeURIComponent(limit || 100)
                   + '&secret=' + encodeURIComponent(secret))
        .then(function (d) { return (d && d.ok) ? (d.list || []) : null; });
    }
  };

  function call(method, args) {
    if (!API[method]) return Promise.reject(new Error('该功能不可用'));
    try {
      return Promise.resolve(API[method].apply(API, args));
    } catch (e) {
      return Promise.reject(e);
    }
  }

  /* ---------------- 对外接口 ---------------- */
  window.MNStore = {
    games: {
      list: function () { return call('games', []); }
    },
    settings: {
      get: function () { return call('settings', []); }
    },
    notes: {
      /* 关于页「现在」：list(limit) → [{id, text, at}] */
      list: function (limit) { return call('notes', [limit || 5]); }
    },
    comments: {
      /* 游标分页：list(limit, before) → { list, total, limit, cursor, hasMore } */
      list: function (limit, before) { return call('comments', [limit || 20, before || 0]); },
      add: function (nick, text, email, parentId) { return call('addComment', [nick, text, email || '', parentId || 0]); }, /* CMT-MAIL */
      like: function (id) { return call('likeComment', [id]); },
      remove: function (id, secret) { return call('removeComment', [id, secret]); }
    },
    visits: {
      add: function (payload) { return call('addVisit', [payload]); },
      list: function (limit, secret) { return call('visits', [limit || 100, secret]); }
    }
  };
})();
