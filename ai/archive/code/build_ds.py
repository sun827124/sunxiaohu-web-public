"""从已采集的真实截图构建标注数据集。

每个文件都是我亲眼确认过的界面，标签可信：
"""
from __future__ import annotations

import json
import os

import cv2
import numpy as np

SRC = "."
OUT = "ds"
SW, SH = 224, 100

# (文件名, 状态, 该状态下正确动作)
# 动作坐标是真实 2800x1260，归一化后存
LABELS = {
    # 登录页
    "lobby_now.png":  ("login",   "tap_start",  2346, 1032),
    # 大厅
    "bk1.png":        ("lobby",   "tap_battle", 1176,  914),
    "cur.png":        ("lobby",   "tap_battle", 1176,  914),
    "g5.png":         ("lobby",   "tap_battle", 1176,  914),
    "state_now.png":  ("lobby",   "tap_battle", 1176,  914),
    "p1.png":         ("lobby",   "tap_battle", 1176,  914),
    # 对战模式页（竞技对抗，5 张卡片）
    "lb2.png":        ("battle",  "tap_5v5",     980,  893),
    "frame_h3.png":   ("battle",  "tap_5v5",     980,  893),
    # 5v5 峡谷页（开房间/人机/开始游戏）
    "v5.png":         ("mode5v5", "tap_ai",     1779, 1044),
    "frame_m1.png":   ("mode5v5", "tap_ai",     1779, 1044),
    # 人机难度选择
    "ai1.png":        ("aimode",  "tap_diff1",  1344,  308),
    # 5v5 组队房间
    "ai2.png":        ("room",    "tap_match",  1778, 1120),
    "frame_m2.png":   ("room",    "tap_match",  1778, 1120),
    "frame_m6.png":   ("room",    "tap_match",  1778, 1120),
    # 分路选择
    "frame_m3.png":   ("lane",    "tap_mid",     870,  330),
    "frame_m4.png":   ("lane",    "tap_mid",     870,  330),
    # 匹配成功
    "frame_m7.png":   ("matched", "tap_confirm", 1400, 1092),
    # 商城
    "s1.png":         ("shop",    "tap_back",    252,   70),
    # 皮肤投票活动
    "n1.png":         ("event",   "tap_back",    274,   64),
    "c2.png":         ("event",   "tap_back",    274,   64),
}


def main():
    os.makedirs(OUT, exist_ok=True)
    rows = []
    for fn, (state, action, x, y) in LABELS.items():
        p = os.path.join(SRC, fn)
        if not os.path.exists(p):
            print("skip missing", fn)
            continue
        f = cv2.imread(p)
        if f is None or f.shape[0] < 100:
            print("skip bad", fn, None if f is None else f.shape)
            continue
        small = cv2.resize(f, (SW, SH), interpolation=cv2.INTER_AREA)
        out = f"{len(rows):03d}_{state}.png"
        cv2.imwrite(os.path.join(OUT, out), small)
        rows.append({"file": out, "state": state, "action": action,
                     "x": round(x / 2800, 4), "y": round(y / 1260, 4),
                     "src": fn})
        print(f"{fn:20s} -> {state:8s} shape={f.shape}")
    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as f:
        json.dump(rows, f, ensure_ascii=False, indent=1)
    from collections import Counter
    print("\n数据集:", len(rows), "条")
    print("状态分布:", dict(Counter(r["state"] for r in rows)))


if __name__ == "__main__":
    main()
