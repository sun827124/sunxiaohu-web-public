"""自动进入对局（单人训练/人机），并在局内采集画面。

已知坐标（横屏帧缓冲 2800x1260，用 tap_pv 传 2000x900 预览坐标）：
  大厅对战 (840,653)
  battle 页 5v5 卡片 (700,638)
  开始游戏 (1604,750)
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b


def dump(tag):
    f = b.screencap(f"t_{tag}.png")
    print(f"[{tag}] mean={float(f.mean()):.1f}")
    return f


def to_lobby():
    for _ in range(4):
        b.sh("input keyevent 4", timeout=15)
        time.sleep(1.0)
    return dump("lobby")


def find_and_tap_text_fallback():
    pass


def main():
    to_lobby()
    print("在大厅，点对战")
    b.tap_pv(840, 653)
    time.sleep(3)
    dump("battle")

    print("点单人训练（右上角）")
    b.tap_pv(1120, 42)          # 单人训练按钮
    time.sleep(3)
    dump("training")

    print("点 5v5 实战训练")
    b.tap_pv(700, 430)
    time.sleep(3)
    dump("mode")

    print("点开始")
    b.tap_pv(1600, 750)
    time.sleep(4)
    dump("start")


if __name__ == "__main__":
    main()
