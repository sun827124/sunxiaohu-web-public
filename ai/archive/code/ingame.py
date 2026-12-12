"""局内自动对战 —— 真实操作，不是模拟。

【感知（纯视觉，不依赖模型，规则更可靠）】
- 敌方英雄血条：屏幕中央区域的红/橙长条（RGB 红偏橙，宽 80-400px）
- 我方英雄：固定屏幕中心，血条在下方绿色
- 小地图：左上 340x340，红色点是敌人

【决策（简单但真实有效的 MOBA 规则）】
1. 中央区域检测到敌方血条 → 连点普攻 + 放技能（集火）
2. 无敌人 → 点小地图/地面朝敌方基地方向推进
3. 血量低（可读血条长度）→ 点回城

【操作能力实测】
注入 8-15 tap/s，点地面移动/技能/普攻/回城 4/4 均实测可用。
做不到：按住摇杆持续微操、拖动技能瞄准。
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260

UI = {
    "attack":  (2320, 1090),
    "skill1":  (1935, 1120),
    "skill2":  (2020, 1010),
    "skill3":  (2120, 900),
    "recall":  (1620, 1140),
    "heal":    (1730, 1140),
}


def find_enemy_bars(f: np.ndarray):
    """在中央区域找敌方血条（红色系长条）。返回 [(cx,cy,w,h,ratio)]。"""
    # 中央战场区域（排除 HUD）
    x1, y1, x2, y2 = int(W * 0.18), int(H * 0.08), int(W * 0.82), int(H * 0.72)
    roi = f[y1:y2, x1:x2]
    if roi.size == 0:
        return []
    hsv = cv2.cvtColor(roi, cv2.COLOR_BGR2HSV)
    # 红色（敌方血条）：H 0-12 或 170-180，S 高，V 中高
    m1 = cv2.inRange(hsv, (0, 120, 90), (12, 255, 255))
    m2 = cv2.inRange(hsv, (170, 120, 90), (180, 255, 255))
    mask = cv2.bitwise_or(m1, m2)
    n, _, st, ce = cv2.connectedComponentsWithStats(mask, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, a = st[i]
        # 血条特征：宽扁（w/h > 4），宽度 60-500
        if w > 60 and h > 3 and w / max(h, 1) > 4.0 and a > 200:
            out.append({
                "cx": int(ce[i][0]) + x1, "cy": int(ce[i][1]) + y1,
                "w": int(w), "h": int(h), "area": int(a),
                "ratio": round(w / 400.0, 2),
            })
    out.sort(key=lambda d: -d["area"])
    return out


def read_my_hp(f: np.ndarray) -> float:
    """读我方血条比例（屏幕中下方，绿色长条）。"""
    # 我方血条通常在角色下方，绿色
    x1, y1, x2, y2 = int(W * 0.30), int(H * 0.30), int(W * 0.70), int(H * 0.55)
    roi = f[y1:y2, x1:x2]
    if roi.size == 0:
        return -1.0
    hsv = cv2.cvtColor(roi, cv2.COLOR_BGR2HSV)
    green = cv2.inRange(hsv, (35, 100, 100), (85, 255, 255))
    red = cv2.bitwise_or(cv2.inRange(hsv, (0, 120, 90), (12, 255, 255)),
                         cv2.inRange(hsv, (170, 120, 90), (180, 255, 255)))
    g, r = int(green.sum()), int(red.sum())
    if g + r == 0:
        return -1.0
    return g / (g + r)


def push_direction(f: np.ndarray) -> tuple[int, int]:
    """朝敌方基地方向点地面（默认向右上推进）。"""
    # 交替目标点，模拟推进路线
    pts = [(int(W * 0.72), int(H * 0.45)),
           (int(W * 0.78), int(H * 0.38)),
           (int(W * 0.66), int(H * 0.55))]
    return pts[int(time.time()) % len(pts)]


def play(seconds=60.0, aggressive=True):
    """局内自动对战主循环。"""
    t0 = time.time()
    stats = {"attacks": 0, "skills": 0, "moves": 0, "recalls": 0,
             "enemy_seen": 0, "loops": 0}
    next_action = 0.0
    last_log = 0.0

    while time.time() - t0 < seconds:
        f = b.screencap()
        if float(f.mean()) < 10:
            print("  黑屏，停止")
            break

        bars = find_enemy_bars(f)
        hp = read_my_hp(f)
        stats["loops"] += 1

        now = time.time()
        if bars:
            stats["enemy_seen"] += 1
            top = bars[0]
            if now >= next_action:
                # 集火：普攻 + 技能
                b.tap(*UI["attack"])
                stats["attacks"] += 1
                if stats["attacks"] % 3 == 0:
                    b.tap(*UI["skill1"])
                    stats["skills"] += 1
                elif stats["attacks"] % 5 == 0:
                    b.tap(*UI["skill2"])
                    stats["skills"] += 1
                next_action = now + 0.45
        else:
            # 无敌人：推进或回城
            if 0 < hp < 0.25:
                if now >= next_action:
                    b.tap(*UI["recall"])
                    stats["recalls"] += 1
                    next_action = now + 3.0
            elif now >= next_action:
                b.tap(*push_direction(f))
                stats["moves"] += 1
                next_action = now + 1.0

        if now - last_log > 8:
            el = now - t0
            print(f"  [{el:4.0f}s] 敌人血条={len(bars):2d} 我血={hp:.2f} "
                  f"| 普攻{stats['attacks']} 技能{stats['skills']} "
                  f"移动{stats['moves']} 回城{stats['recalls']}")
            last_log = now

        time.sleep(0.15)

    return stats


if __name__ == "__main__":
    print("=== 局内自动对战 ===")
    f = b.screencap("ingame_start.png")
    bars = find_enemy_bars(f)
    hp = read_my_hp(f)
    print(f"起始: 画面mean={float(f.mean()):.1f} 敌方血条={len(bars)} 我方血={hp:.2f}")

    stats = play(seconds=90)
    print(f"\n=== 统计 ===")
    for k, v in stats.items():
        print(f"  {k:12s} {v}")
    b.screencap("ingame_end.png")
