"""重建 live.html —— 用 Python 精确改写，避免 PowerShell 字符串替换的坑。

改了这些：
1. 对局区改为「实时流」：每 400ms 拉 /api/live，显示播放器正在跑的那一局
2. 移除旧的回放按钮（播放/单步/拖拽/随机对照），换成实时状态
3. 所有 canvas 高度固定（CSS + CANVAS_H 常量），永不撑大页面
4. 曲线降采样到 160 点
"""
from __future__ import annotations

import io
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.join(HERE, "live.html")

NEW_ARENA_JS = r'''
// ---------- 实时对局（拉 /api/live）----------
let liveData = null;
let liveErrs = 0;

async function tickLive(){
  try{
    const d = await jget('/api/live');
    liveErrs = 0;
    if(!d.ready){
      $('#liveInfo').textContent = d.reason || '播放器未启动';
      $('#rlTag').textContent = '未启动';
      return;
    }
    liveData = d;
    drawLive(d);
    $('#liveInfo').textContent =
      `第 ${d.episode_id} 局 · 第 ${d.seq} 步 · 延迟 ${d.age_ms}ms`;
    $('#rlTag').textContent = d.policy === 'best' ? '最佳权重实时' : '随机基线';
  }catch(e){
    liveErrs++;
    if(liveErrs === 1)
      $('#liveInfo').textContent = '播放器未启动（python live_watch.py）';
  }
}

function drawLive(d){
  const c = $('#arena');
  const {ctx,W,H} = setupCanvas(c);
  const s = d.snap, meta = d.meta;
  const lane = meta.lane_len, maxhp = meta.hero_max_hp;
  const padL = 44, padR = 22, laneY = H * 0.55;
  const X = x => padL + (x / lane) * (W - padL - padR);

  ctx.clearRect(0, 0, W, H);
  ctx.fillStyle = '#080b10'; ctx.fillRect(0, 0, W, H);
  ctx.fillStyle = 'rgba(60,140,200,.05)';
  ctx.fillRect(padL, 0, (W - padL - padR) / 2, H);
  ctx.fillStyle = 'rgba(220,80,100,.05)';
  ctx.fillRect((W + padL - padR) / 2, 0, (W - padL - padR) / 2, H);

  ctx.strokeStyle = '#28313d'; ctx.lineWidth = 2;
  ctx.beginPath(); ctx.moveTo(padL, laneY); ctx.lineTo(W - padR, laneY); ctx.stroke();

  // 我方轨迹
  if(d.trail && d.trail.length > 1){
    ctx.strokeStyle = 'rgba(115,232,140,.25)'; ctx.lineWidth = 2;
    ctx.beginPath();
    d.trail.forEach((p, i) => {
      const px = X(p[0]), py = laneY + 34;
      i ? ctx.lineTo(px, py) : ctx.moveTo(px, py);
    });
    ctx.stroke();
  }

  // 范围
  const range = (len, color) => {
    const px = (len / lane) * (W - padL - padR);
    ctx.fillStyle = color; ctx.beginPath();
    ctx.ellipse(X(s.hx), laneY, px, px * 0.22, 0, 0, 7); ctx.fill();
  };
  range(22, 'rgba(120,60,160,.12)');
  range(12, 'rgba(60,140,90,.15)');

  // 塔
  const tower = (x, hp, col) => {
    if(hp <= 0){
      ctx.strokeStyle = '#3a4552'; ctx.lineWidth = 2; ctx.beginPath();
      ctx.moveTo(X(x) - 7, laneY - 44); ctx.lineTo(X(x) + 7, laneY - 22);
      ctx.moveTo(X(x) + 7, laneY - 44); ctx.lineTo(X(x) - 7, laneY - 22);
      ctx.stroke(); return;
    }
    ctx.fillStyle = col;
    ctx.fillRect(X(x) - 7, laneY - 44, 14, 22);
    ctx.fillRect(X(x) - 9, laneY - 23, 18, 5);
    const w = 30, r = Math.max(0, hp / 1500);
    ctx.fillStyle = '#28313d'; ctx.fillRect(X(x) - w/2, laneY - 53, w, 4);
    ctx.fillStyle = col; ctx.fillRect(X(x) - w/2, laneY - 53, w * r, 4);
  };
  tower(8, s.mt, '#4ac4e6');
  tower(92, s.et, '#e6545e');

  // 水晶
  const crystal = (x, hp, col) => {
    if(hp <= 0) return;
    ctx.fillStyle = col; ctx.beginPath();
    ctx.arc(X(x), laneY - 70, 9, 0, 7); ctx.fill();
    ctx.strokeStyle = col; ctx.lineWidth = 1; ctx.beginPath();
    ctx.arc(X(x), laneY - 70, 13, 0, 7); ctx.stroke();
    const w = 28, r = Math.max(0, hp / 3000);
    ctx.fillStyle = '#28313d'; ctx.fillRect(X(x) - w/2, laneY - 88, w, 4);
    ctx.fillStyle = col; ctx.fillRect(X(x) - w/2, laneY - 88, w * r, 4);
  };
  crystal(2, s.mc, '#78ebfc');
  crystal(98, s.ec, '#fc7ee8');

  // 小兵
  (s.m || []).forEach(([mx, team, mhp]) => {
    const px = X(mx), cy = team > 0 ? laneY + 15 : laneY - 15;
    ctx.fillStyle = team > 0 ? '#82e1ff' : '#ff9b73';
    ctx.beginPath();
    if(team > 0){ ctx.moveTo(px, cy-6); ctx.lineTo(px-5, cy+4); ctx.lineTo(px+5, cy+4); }
    else { ctx.moveTo(px, cy+6); ctx.lineTo(px-5, cy-4); ctx.lineTo(px+5, cy-4); }
    ctx.closePath(); ctx.fill();
    if(mhp < 99){
      const r = mhp / 100;
      ctx.fillStyle = '#3fb950';
      ctx.fillRect(px - 6, team > 0 ? cy + 7 : cy - 10, 12 * r, 2.5);
    }
  });

  // 英雄
  const hero = (x, hp, alive, col, up, name) => {
    const px = X(x), cy = up ? laneY - 32 : laneY + 32;
    if(!alive){
      ctx.strokeStyle = '#f85149'; ctx.lineWidth = 3; ctx.beginPath();
      ctx.moveTo(px-8, cy-8); ctx.lineTo(px+8, cy+8);
      ctx.moveTo(px+8, cy-8); ctx.lineTo(px-8, cy+8);
      ctx.stroke(); return;
    }
    const g = ctx.createRadialGradient(px, cy, 2, px, cy, 19);
    g.addColorStop(0, col + '80');
    g.addColorStop(1, col + '00');
    ctx.fillStyle = g; ctx.beginPath(); ctx.arc(px, cy, 19, 0, 7); ctx.fill();
    ctx.fillStyle = col; ctx.beginPath(); ctx.arc(px, cy, 12, 0, 7); ctx.fill();
    ctx.strokeStyle = '#fff'; ctx.lineWidth = 1.5; ctx.stroke();
    const bw = 56, r = Math.max(0, hp / maxhp), by = up ? cy - 23 : cy + 13;
    ctx.fillStyle = '#21262d'; ctx.fillRect(px - bw/2, by, bw, 6);
    ctx.fillStyle = r > 0.5 ? '#3fb950' : (r > 0.25 ? '#d29922' : '#f85149');
    ctx.fillRect(px - bw/2, by, bw * r, 6);
    ctx.fillStyle = '#c9d1d9'; ctx.font = '10px sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(`${name} ${Math.round(hp)}`, px, up ? by - 5 : by + 18);
    ctx.textAlign = 'left';
  };
  hero(s.ex, s.ehp, s.ealive, '#f2737d', true, '敌方');
  hero(s.hx, s.hhp, s.halive, '#73e88c', false, '我方');

  const actCn = meta.action_names_cn[parseInt(s.a)] || s.a;
  ctx.fillStyle = '#c9d1d9'; ctx.font = '12px sans-serif';
  ctx.fillText(`时间 ${s.t}s   步 ${s.n}   动作：${actCn}`, padL, 20);

  if(d.done && d.result){
    const t = d.result.win === true ? '胜 利'
            : (d.result.win === false ? '失 败' : '时间到');
    ctx.font = 'bold 26px sans-serif'; ctx.textAlign = 'center';
    ctx.fillStyle = d.result.win === true ? '#3fb950'
                  : (d.result.win === false ? '#f85149' : '#d29922');
    ctx.fillText(t, W/2, laneY - 92);
    ctx.textAlign = 'left';
  }

  $('#sT').textContent = s.t + 's / ' + s.n;
  $('#sCs').textContent = s.cs;
  $('#sKD').textContent = s.k + ' / ' + s.d;
  const rr = $('#sR');
  rr.textContent = (s.rsum > 0 ? '+' : '') + s.rsum;
  rr.className = 'v ' + (s.rsum >= 0 ? 'c-ok' : 'c-bad');
}
'''

NEW_TAIL_JS = r'''
// ---------- 交互 ----------
$('#btnStop').onclick = async () => {
  $('#btnStop').disabled = true;
  const r = await jpost('/api/stop');
  $('#statusLine').innerHTML =
    `<span class="dot" style="background:var(--warn)"></span>${r.msg}（等待当前轮结束）`;
};
$('#btnStart').onclick = async () => {
  $('#btnStart').disabled = true;
  const r = await jpost('/api/start');
  $('#statusLine').innerHTML = `<span class="dot live"></span>${r.msg}`;
  lastLen = 0;
};
$('#btnRefresh').onclick = () => { tickLive(); };

// 启动
tick();
tickLive();
setInterval(tick, 1800);       // 指标 1.8 秒一次
setInterval(tickLive, 400);    // 实时对局 0.4 秒一次（真正的实时）
window.addEventListener('resize', () => {
  drawChart(); drawChart2();
  if(liveData) drawLive(liveData);
});
'''

NEW_TICK_JS = r'''async function tick(){
  try{
    const [ms, st] = await Promise.all([jget('/api/metrics'), jget('/api/status')]);
    METRICS = ms; STATUS = st;
    renderStatus();
    drawChart(); drawChart2();
    if(ms.length !== lastLen){ lastLen = ms.length; renderLog(); }
  }catch(e){
    $('#statusLine').innerHTML = '<span class="dot" style="background:var(--bad)"></span>服务未连接';
  }
}'''


def main():
    with open(SRC, encoding="utf-8") as f:
        html = f.read()

    # 1) 替换 tick（去掉旧的 loadReplay 调用）
    html = re.sub(
        r"async function tick\(\)\{.*?\n\}",
        NEW_TICK_JS, html, count=1, flags=re.S)

    # 2) 从 "// ---------- 回放 ----------" 到 "// ---------- 日志 ----------"
    #    整段替换为新的实时对局逻辑
    m1 = html.find("// ---------- 回放 ----------")
    m2 = html.find("// ---------- 日志 ----------")
    if m1 < 0 or m2 < 0:
        print(f"[ERROR] 找不到标记: 回放={m1} 日志={m2}")
        return 1
    html = html[:m1] + NEW_ARENA_JS.strip() + "\n\n" + html[m2:]

    # 3) 从 "// ---------- 交互 ----------" 到 </script> 替换交互段
    m3 = html.find("// ---------- 交互 ----------")
    m4 = html.rfind("</script>")
    if m3 < 0 or m4 < 0:
        print(f"[ERROR] 找不到标记: 交互={m3} script尾={m4}")
        return 1
    html = html[:m3] + NEW_TAIL_JS.strip() + "\n" + html[m4:]

    # 4) 移除已不存在的按钮引用（保险）
    html = html.replace("$('#selBest')", "/*removed*/$('#selBest')")
    html = html.replace("$('#selRandom')", "/*removed*/$('#selRandom')")

    with open(SRC, "w", encoding="utf-8") as f:
        f.write(html)
    print(f"重建完成: {SRC}  ({len(html)} 字符)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
