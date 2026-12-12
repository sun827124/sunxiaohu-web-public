"""实战：从登录页一路推进到对局，边走边采集训练数据。

关键坐标（真实 2800x1260）：
  登录页 开始游戏   (2346, 1032)
  大厅   对战       (1176, 914)
  对战页 5v5        (980, 893)
  组队页 开始匹配   (1778, 1120)
  匹配成功 确认     (1400, 1092)
"""
from __future__ import annotations

import json
import os
import time

import cv2
import numpy as np

import bot_base as b

DATA = "train_data3"
W, H = 2800, 1260
SAVE_W, SAVE_H = 224, 100

# 状态 -> (动作名, 真实 x, 真实 y)
STATE_ACTION = {
    "login":   ("tap_start_game", 2346, 1032),
    "lobby":   ("tap_battle",     1176, 914),
    "battle":  ("tap_5v5",         980, 893),
    "room":    ("tap_start_match", 1778, 1120),
    "matched": ("tap_confirm",    1400, 1092),
    "pick":    ("tap_confirm",    1400, 1134),
    "exit_dlg":("tap_cancel",     1204, 907),
}


def save_frame(col, idx, f, st):
    os.makedirs(DATA, exist_ok=True)
    name = f"{idx:05d}_{st}.png"
    cv2.imwrite(os.path.join(DATA, name),
                cv2.resize(f, (SAVE_W, SAVE_H), interpolation=cv2.INTER_AREA))
    act, x, y = STATE_ACTION.get(st, ("noop", 1400, 630))
    return {"file": name, "state": st, "action": act,
            "x": round(x / W, 4), "y": round(y / H, 4),
            "t": time.strftime("%H:%M:%S")}


def gold_button(f, region):
    """在指定区域找金色按钮，返回中心。"""
    x1, y1, x2, y2 = region
    roi = f[y1:y2, x1:x2]
    if roi.size == 0:
        return None
    mask = cv2.inRange(roi, (0, 120, 160), (100, 200, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((7, 7), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    best = None
    for i in range(1, n):
        a = st[i][4]
        if a > 3000:
            if best is None or a > best[0]:
                best = (a, int(ce[i][0]) + x1, int(ce[i][1]) + y1)
    return (best[1], best[2]) if best else None


if __name__ == "__main__":
    os.makedirs(DATA, exist_ok=True)
    idx = 0
    rows = []

    f = b.screencap("run0.png")
    print("start mean:", round(float(f.mean()), 1))
    rows.append(save_frame(None, idx, f, "login")); idx += 1

    print("点开始游戏")
    b.tap(2346, 1032)
    time.sleep(9)

    for step in range(8):
        f = b.screencap(f"run_{step}.png")
        st = "lobby"
        # 用底部金色按钮位置辅助判断
        g = gold_button(f, (1000, 850, 1800, 1000))
        print(f"[{step}] mean={float(f.mean()):.1f} gold@bottom={g}")
        rows.append(save_frame(None, idx, f, st)); idx += 1

        # 大厅点对战
        b.tap(1176, 914)
        time.sleep(3.5)
        f = b.screencap(f"run_{step}_b.png")
        g2 = gold_button(f, (0, 600, 2800, 1260))
        print(f"    after battle tap: mean={float(f.mean()):.1f} gold={g2}")
        rows.append(save_frame(None, idx, f, "battle")); idx += 1

        if g2:
            b.tap(g2[0], g2[1]); time.sleep(3.5)
            f = b.screencap(f"run_{step}_c.png")
            print(f"    after card tap: mean={float(f.mean()):.1f}")
            rows.append(save_frame(None, idx, f, "room")); idx += 1
            b.tap(1778, 1120); time.sleep(6)
        break

    with open(os.path.join(DATA, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)
    print("saved", len(rows))
