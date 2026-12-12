/* 迷你播放器：在音乐页以外持续显示，跨页面保持所选曲目（2026-11-04） */
(function () {
  try {
    var here = (location.pathname.split('/').pop() || 'index.html');
    if (here === 'music.html') return;           /* 音乐页本身有完整播放器 */
    var raw = localStorage.getItem('mp_track');
    if (!raw) return;
    var t = JSON.parse(raw);
    if (!t || !t.f) return;

    var audio = new Audio();
    audio.src = 'api/audio.php?f=' + encodeURIComponent(t.f);
    audio.preload = 'none';
    audio.loop = false;

    var bar = document.createElement('div');
    bar.style.cssText = 'position:fixed;left:10px;right:10px;bottom:calc(70px + env(safe-area-inset-bottom));'
      + 'z-index:8990;display:flex;align-items:center;gap:9px;padding:8px 12px;border-radius:14px;'
      + 'background:rgba(255,255,255,.96);box-shadow:0 6px 20px rgba(0,0,0,.14);font-size:13px;'
      + 'backdrop-filter:blur(10px);border:1px solid rgba(0,0,0,.06)';
    if (document.documentElement.dataset.theme === 'dark') {
      bar.style.background = 'rgba(32,33,36,.96)';
      bar.style.color = '#e8eaed';
      bar.style.borderColor = 'rgba(255,255,255,.10)';
    }

    var btn = document.createElement('span');
    btn.textContent = '▶';
    btn.style.cssText = 'font-size:16px;cursor:pointer;width:22px;text-align:center';
    var name = document.createElement('span');
    name.textContent = t.name || '正在播放';
    name.style.cssText = 'flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap';
    var close = document.createElement('span');
    close.textContent = '×';
    close.style.cssText = 'font-size:18px;opacity:.5;cursor:pointer;line-height:1';

    bar.appendChild(btn); bar.appendChild(name); bar.appendChild(close);
    document.body.appendChild(bar);

    btn.addEventListener('click', function () {
      if (audio.paused) {
        audio.play().then(function () { btn.textContent = '❚❚'; }).catch(function () { btn.textContent = '▶'; });
      } else {
        audio.pause(); btn.textContent = '▶';
      }
    });
    audio.addEventListener('ended', function () { btn.textContent = '▶'; });
    close.addEventListener('click', function () {
      audio.pause();
      bar.remove();
      try { localStorage.removeItem('mp_track'); } catch (e) {}
    });
  } catch (e) {}
})();
