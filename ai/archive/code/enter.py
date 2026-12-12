"""进对局脚本：每步截图验证，打印画面指纹确认是否真的推进了。

已验证生效的坐标（横屏 2800x1260）：
  大厅 对战        (1176,  914)
  battle 5v5      ( 980,  893)
  v5 人机         (1779, 1044)
  aimode 难度1    (1344,  308)
  aimode 开始练习 (2133, 1042)
  room 开始匹配   (1778, 1120)
  匹配成功 确认   (1400, 1092)
"""
from __future__ import annotations

import sys
import time

import cv2
import numpy as np

import bot_base as b

STEPS = [
    ("回大厅",   (270, 62),    2.5),
    ("对战",     (1176, 914),  3.5),
    ("5v5",      (980, 893),   3.5),
    ("人机",     (1779, 1044), 3.5),
    ("难度1",    (1344, 308),  1.5),
    ("开始练习", (2133, 1042), 4.0),
    ("开始匹配", (1778, 1120), 5.0),
    ("匹配确认", (1400, 1092), 8.0),
]


def mean_of(f):
    return round(float(f.mean()), 1)


def main():
    prev = None
    for name, (x, y), wait in STEPS:
        print(f"--- {name} @({x},{y}) ---")
        b.tap(x, y)
        time.sleep(wait)
        f = b.screencap(f"nav_{name}.png")
        m = mean_of(f)
        diff = 0.0 if prev is None else float(cv2.absdiff(f, prev).mean())
        print(f"    mean={m:6.1f}  diff={diff:6.1f}  {'✓推进' if diff > 5 else '·无变化'}")
        prev = f
        # 弹窗兜底
        if 40 < m < 80:
            print("    疑似弹窗，尝试关闭")
            for tx, ty in [(2185, 162), (1364, 991), (1620, 885)]:
                b.tap(tx, ty)
                time.sleep(1.2)

    f = b.screencap("final.png")
    print(f"\n最终 mean={mean_of(f)}")
    return f


if __name__ == "__main__":
    main()
