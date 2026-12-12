/*! 轻量 Markdown 渲染（本地实现，无外部依赖）
 *  支持：标题 / 粗体 / 斜体 / 行内代码 / 代码块 / 链接 / 图片 /
 *        无序列表 / 有序列表 / 引用 / 分隔线 / 段落
 *  安全：先整体 HTML 转义，再按语法还原，避免 XSS。
 */
(function (global) {
  function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function inline(s) {
    var out = esc(s);
    /* 行内代码优先（占位，避免内部被其它规则改写） */
    var codes = [];
    out = out.replace(/`([^`]+)`/g, function (_, t) {
      codes.push(t);
      return '\u0000C' + (codes.length - 1) + '\u0000';
    });
    /* 图片 */
    out = out.replace(/!\[([^\]]*)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g,
      '<img src="$2" alt="$1" loading="lazy" style="max-width:100%;border-radius:8px">');
    /* 链接 */
    out = out.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/[^\s)]*)\)/g,
      '<a href="$2" target="_blank" rel="noopener">$1</a>');
    /* 粗体 / 斜体 */
    out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    out = out.replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>');
    /* 还原行内代码 */
    out = out.replace(/\u0000C(\d+)\u0000/g, function (_, i) {
      return '<code style="background:rgba(0,0,0,.06);padding:1px 5px;border-radius:4px;font-size:.92em">'
        + esc(codes[+i]) + '</code>';
    });
    return out;
  }

  function render(src) {
    var lines = String(src || '').replace(/\r\n?/g, '\n').split('\n');
    var html = [];
    var i = 0;
    var inList = null;   /* 'ul' | 'ol' */

    function closeList() {
      if (inList) { html.push('</' + inList + '>'); inList = null; }
    }

    while (i < lines.length) {
      var line = lines[i];

      /* 代码块 */
      if (/^```/.test(line)) {
        closeList();
        var lang = line.replace(/^```/, '').trim();
        var buf = [];
        i++;
        while (i < lines.length && !/^```/.test(lines[i])) { buf.push(lines[i]); i++; }
        i++;
        html.push('<pre style="background:rgba(0,0,0,.05);padding:12px 14px;border-radius:9px;overflow:auto;'
          + 'font-size:12.5px;line-height:1.65"><code' + (lang ? ' data-lang="' + esc(lang) + '"' : '')
          + '>' + esc(buf.join('\n')) + '</code></pre>');
        continue;
      }

      /* 分隔线 */
      if (/^\s*([-*_])\s*\1\s*\1[\s\-*_]*$/.test(line)) {
        closeList();
        html.push('<hr style="border:0;border-top:1px solid rgba(0,0,0,.10);margin:20px 0">');
        i++; continue;
      }

      /* 标题 */
      var h = line.match(/^(#{1,6})\s+(.*)$/);
      if (h) {
        closeList();
        var lv = Math.min(h[1].length + 1, 6);   /* h1 留给页面标题，文章内从 h2 起 */
        var tid = 'h-' + (h[2].replace(/[^\w\u4e00-\u9fa5]+/g, '-').slice(0, 40)) + '-' + i;
        var size = { 2: 19, 3: 16.5, 4: 15, 5: 14, 6: 13.5 }[lv] || 14;
        html.push('<h' + lv + ' id="' + tid + '" style="font-size:' + size + 'px;margin:22px 0 10px;'
          + 'line-height:1.4;font-weight:600">' + inline(h[2]) + '</h' + lv + '>');
        i++; continue;
      }

      /* 引用 */
      if (/^>\s?/.test(line)) {
        closeList();
        var q = [];
        while (i < lines.length && /^>\s?/.test(lines[i])) { q.push(lines[i].replace(/^>\s?/, '')); i++; }
        html.push('<blockquote style="margin:12px 0;padding:8px 14px;border-left:3px solid rgba(7,193,96,.5);'
          + 'background:rgba(7,193,96,.05);border-radius:0 8px 8px 0;font-size:13.5px;line-height:1.75">'
          + inline(q.join('\n')).replace(/\n/g, '<br>') + '</blockquote>');
        continue;
      }

      /* 无序列表 */
      if (/^\s*[-*+]\s+/.test(line)) {
        if (inList !== 'ul') { closeList(); html.push('<ul style="margin:10px 0;padding-left:22px;line-height:1.8">'); inList = 'ul'; }
        html.push('<li>' + inline(line.replace(/^\s*[-*+]\s+/, '')) + '</li>');
        i++; continue;
      }

      /* 有序列表 */
      if (/^\s*\d+[.)]\s+/.test(line)) {
        if (inList !== 'ol') { closeList(); html.push('<ol style="margin:10px 0;padding-left:22px;line-height:1.8">'); inList = 'ol'; }
        html.push('<li>' + inline(line.replace(/^\s*\d+[.)]\s+/, '')) + '</li>');
        i++; continue;
      }

      /* 空行 */
      if (/^\s*$/.test(line)) {
        closeList(); i++; continue;
      }

      /* 段落（连续非空行合并） */
      closeList();
      var p = [line];
      i++;
      while (i < lines.length && !/^\s*$/.test(lines[i])
             && !/^(#{1,6}\s|```|>\s?|\s*[-*+]\s+|\s*\d+[.)]\s+)/.test(lines[i])) {
        p.push(lines[i]); i++;
      }
      html.push('<p style="margin:0 0 14px;line-height:1.85;font-size:14.5px">'
        + inline(p.join('\n')).replace(/\n/g, '<br>') + '</p>');
    }
    closeList();
    return html.join('\n');
  }

  global.MD = { render: render, esc: esc };
})(window);
