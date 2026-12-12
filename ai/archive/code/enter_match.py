"""等待惩罚结束 → 自动进入人机对局 → 局内采集 + 基础操作。

【已知惩罚】
账号因此前反复拒绝匹配被限 3.5 分钟（"进入队列失败...不能加入队列"）。
本脚本会轮询等待，然后一次性进局。

【局内可做的事 —— 诚实的能力边界】
触控注入上限 15 tap/s（无 root、SELinux enforcing，无法用 minitouch/evdev）。
- 王者支持「点地面移动」，所以 15 tap/s 足以做粗粒度走位
- 技能可以点击施放
- 但无法做需要按住摇杆持续微调的操作（那需要 >30Hz 的持续 MOVE 事件）
结论：可以做「能走动、能放技能、能打到人」的基础对局，做不了精细连招。

局内可识别元素（用颜色/形状，不依赖模型）：
- 小地图（左上角，可看敌我分布）
- 血条（左下，红色/绿色）
- 技能 CD（右下圆形按钮变灰）
- 金币数字（顶部）
"""
from __future__ import annotations

import json
import os
import sys
import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260
OUT = "in_game_data"


def dismiss_all_popups(max_rounds=5) -> None:
    """暴力关弹窗：按确定/关闭的常见位置。"""
    for _ in range(max_rounds):
        f = b.screencap()
        m = float(f.mean())
        # 弹窗特征：中央有大片深蓝，整体亮度低
        if 25 < m < 80:
            for x, y in [(1400, 878), (2185, 162), (1620, 885), (1364, 991)]:
                b.tap(x, y)
                time.sleep(1.0)
        else:
            break


def wait_for_penalty(timeout=900) -> bool:
    """轮询直到能进队列（惩罚结束）。"""
    t0 = time.time()
    while time.time() - t0 < timeout:
        f = b.screencap()
        m = float(f.mean())
        # 惩罚弹窗：中央有白色倒计时数字，画面很暗
        if m < 60:
            print(f"  [{int(time.time()-t0)}s] 仍在惩罚/弹窗 (mean={m:.0f})")
            time.sleep(15)
            continue
        print(f"  [{int(time.time()-t0)}s] 画面正常 (mean={m:.0f})")
        return True
    return False


def find_gold(f):
    """找金色按钮（确定/开始/匹配）。"""
    mask = cv2.inRange(f, (0, 120, 160), (100, 200, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, a = st[i]
        if a > 8000 and w > 150 and h > 40:
            out.append((int(a), int(ce[i][0]), int(ce[i][1]), int(w), int(h)))
    out.sort(reverse=True)
    return out


def in_match() -> bool:
    """对局内特征：左下摇杆圈 + 右下技能圈同时存在，且顶部有计时。"""
    f = b.screencap()
    # 摇杆区域：半透明圆形，边缘有明显环
    joy = f[2150:2550, 100:500]
    skill = f[2150:2550, 2200:2700]
    if joy.size == 0 or skill.size == 0:
        return False
    joy_e = float((cv2.Canny(cv2.cvtColor(joy, cv2.COLOR_BGR2GRAY), 50, 150) > 0).mean())
    skill_e = float((cv2.Canny(cv2.cvtColor(skill, cv2.COLOR_BGR2GRAY), 50, 150) > 0).mean())
    return joy_e > 0.04 and skill_e > 0.04


def collect_in_game(seconds=25.0, fps=4) -> int:
    """局内连拍，存帧供后续训练。"""
    import av
    import subprocess
    os.makedirs(OUT, exist_ok=True)
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", "--bit-rate=8M",
            "--time-limit", str(int(seconds) + 2), "--size", "1280x576", "-"])
    p = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                         stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    t0 = time.time()
    nxt = 0.0
    n = 0
    try:
        while time.time() - t0 < seconds:
            chunk = p.stdout.read(32768)
            if not chunk:
                break
            try:
                for pkt in codec.parse(chunk):
                    for fr in codec.decode(pkt):
                        now = time.time() - t0
                        if now >= nxt:
                            img = fr.to_ndarray(format="bgr24")
                            small = cv2.resize(img, (160, 72))
                            cv2.imwrite(os.path.join(OUT, f"g_{n:04d}.png"), small)
                            n += 1
                            nxt = now + 1.0 / fps
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return n


if __name__ == "__main__":
    print("=== 1. 清理弹窗 ===")
    dismiss_all_popups()

    print("=== 2. 等待惩罚结束 ===")
    ok = wait_for_penalty(timeout=600)
    print("  可继续:", ok)

    print("=== 3. 导航进局 ===")
    steps = [
        ("对局入口", (1176, 914), 3.0),
        ("5v5", (980, 893), 3.0),
        ("人机", (1779, 1044), 3.0),
        ("难度1", (1344, 308), 1.2),
        ("开始练习", (2133, 1042), 4.0),
        ("开始匹配", (1778, 1120), 5.0),
        ("确认", (1400, 1092), 6.0),
    ]
    for name, (x, y), w in steps:
        print(f"  {name} @({x},{y})")
        b.tap(x, y)
        time.sleep(w)
        dismiss_all_popups(2)

    print("=== 4. 判定是否进局 ===")
    for i in range(8):
        if in_match():
            print(f"  ✓ 已进入对局 (第 {i+1} 次检测)")
            break
        print(f"  第{i+1}次: 未进局，继续等")
        time.sleep(6)
        dismiss_all_popups(1)
    else:
        print("  未能确认进局，抓当前画面核对")
        b.screencap("not_in_match.png")

    print("=== 5. 局内采帧 ===")
    n = collect_in_game(seconds=20, fps=4)
    print(f"  采集 {n} 帧 -> {OUT}/")
    b.screencap("in_game_check.png")
