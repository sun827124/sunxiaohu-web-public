"""采集数据集：自动走一遍游戏各界面，边切界面边截帧并打标签。

标签来源：用「已知我点了什么」+「界面的可判定特征」交叉标注。
这是训练「界面感知模型」的监督信号来源——不需要真人，也不需要 root。
"""
from __future__ import annotations

import json
import os
import time

import cv2
import numpy as np

import bot_base as b

OUT = "dataset"
os.makedirs(OUT, exist_ok=True)

# 界面导航脚本：(标签, 操作列表)  操作用真实坐标
# 大厅底部：对战(1176,914) 排位(1750,914) 英雄(490,1120)
STEPS = [
    ("lobby", []),
    ("battle_menu", [("tap", 1176, 914), ("wait", 2.5)]),
    ("back_to_lobby", [("tap", 245, 59), ("wait", 2.0)]),
    ("rank_menu", [("tap", 1750, 914), ("wait", 2.5)]),
    ("back2", [("tap", 245, 59), ("wait", 2.0)]),
    ("hero_list", [("tap", 490, 1120), ("wait", 3.0)]),
    ("back3", [("tap", 245, 59), ("wait", 2.0)]),
]


def do(op):
    kind = op[0]
    if kind == "tap":
        b.tap(op[1], op[2])
    elif kind == "wait":
        time.sleep(op[1])


def capture(label: str, burst: int = 3, gap: float = 0.35) -> int:
    """连续抓几帧，增加多样性（动画/粒子在动）。"""
    n = 0
    for i in range(burst):
        f = b.screencap()
        if b.is_screen_black(f):
            time.sleep(0.5)
            continue
        # 统一缩到 320x640 存，节省空间也够小模型用
        small = cv2.resize(f, (320, 640), interpolation=cv2.INTER_AREA)
        path = os.path.join(OUT, f"{label}_{int(time.time()*1000)}_{i}.png")
        cv2.imwrite(path, small)
        n += 1
        time.sleep(gap)
    return n


def main():
    manifest = []
    for label, ops in STEPS:
        for op in ops:
            do(op)
        time.sleep(0.8)
        n = capture(label)
        print(f"{label:16s} -> {n} frames")
        manifest.append({"label": label, "frames": n,
                         "time": time.strftime("%H:%M:%S")})
    with open(os.path.join(OUT, "manifest.json"), "w", encoding="utf-8") as f:
        json.dump(manifest, f, ensure_ascii=False, indent=2)
    print("total:", sum(m["frames"] for m in manifest))


if __name__ == "__main__":
    main()
