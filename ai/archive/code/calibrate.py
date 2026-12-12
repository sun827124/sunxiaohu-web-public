"""用已知状态的截图标定特征阈值 —— 数据驱动，不猜。

我手上有大量逐张人工确认过状态的截图。把它们全部过一遍特征提取，
打印特征表，再据此定阈值。这比一次次改代码猜阈值靠谱得多。
"""
from __future__ import annotations

import glob
import os

import cv2
import numpy as np

from states_v3 import features

# 我逐张确认过的截图 -> 真实状态
KNOWN = {
    # 大厅
    "bk1.png": "lobby", "cur.png": "lobby", "g5.png": "lobby",
    "state_now.png": "lobby", "res2.png": "lobby", "ev_8.png": "lobby",
    # 对战模式页（5 张卡片）
    "lb2.png": "battle", "frame_h3.png": "battle",
    # 5v5 峡谷页（开房间/人机/开始游戏）
    "v5.png": "mode5v5", "frame_m1.png": "mode5v5",
    # 人机难度页
    "ai1.png": "aimode", "cur_state.png": "aimode", "verify.png": "aimode",
    "s_d1.png": "aimode", "loop_check.png": "aimode", "q_d1.png": "aimode",
    # 组队页
    "ai2.png": "room", "frame_m2.png": "room", "frame_m6.png": "room",
    "y3.png": "room",
    # 结算页
    "result2.png": "result", "r1.png": "result", "vs3.png": "result",
}

KEYS = ["mean", "gold_battle", "gold_bottom", "blue_bottom",
        "right_edges", "center_edges", "mid_edges", "top_edges"]


def main():
    rows = []
    for fn, truth in KNOWN.items():
        p = fn
        if not os.path.exists(p):
            continue
        f = cv2.imread(p)
        if f is None or f.shape[0] < 100:
            continue
        ft = features(f)
        rows.append((truth, fn, ft))

    # 按状态分组打印
    from collections import defaultdict
    groups = defaultdict(list)
    for truth, fn, ft in rows:
        groups[truth].append((fn, ft))

    print(f"{'state':10s} {'file':20s} " + " ".join(f"{k[:9]:>9s}" for k in KEYS))
    print("-" * 120)
    for st in ["lobby", "battle", "mode5v5", "aimode", "room", "result"]:
        for fn, ft in groups.get(st, []):
            print(f"{st:10s} {fn:20s} "
                  + " ".join(f"{ft[k]:9.2f}" for k in KEYS))
        print()

    # 每类的特征范围（min-max），用于定阈值
    print("=" * 120)
    print("各类特征范围（min ~ max）：")
    print(f"{'state':10s} " + " ".join(f"{k[:9]:>19s}" for k in KEYS))
    for st in ["lobby", "battle", "mode5v5", "aimode", "room", "result"]:
        if st not in groups:
            continue
        vals = []
        for k in KEYS:
            xs = [ft[k] for _, ft in groups[st]]
            vals.append(f"{min(xs):7.2f}~{max(xs):7.2f}")
        print(f"{st:10s} " + " ".join(f"{v:>19s}" for v in vals))


if __name__ == "__main__":
    main()
