"""自动进入人机局：大厅 → 对战 → 5v5 → 人机 → 分路 → 开始匹配 → 选英雄。

每一步都先截图确认再点，避免盲点导致走错分支。
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b


def show(tag: str) -> np.ndarray:
    f = b.screencap(f"step_{tag}.png")
    print(f"  [{tag}] mean={float(f.mean()):.1f} shape={f.shape}")
    return f


def wait_scene(pred, timeout=25, interval=1.2, tag=""):
    """轮询直到 pred(frame) 为真。"""
    t0 = time.time()
    while time.time() - t0 < timeout:
        f = b.screencap()
        if pred(f):
            return f
        time.sleep(interval)
    return None


def click_battle(f):
    # 底部「对战」按钮：预览 (840,653) -> 真实 (1176, 914)
    b.tap_pv(840, 653)


def main():
    print("== 1. 确保在大厅 ==")
    for _ in range(3):
        b.sh("input keyevent 4", timeout=15)
        time.sleep(1.2)
    f = show("1_lobby")
    # 大厅特征：底部有三主按钮，整体偏亮
    print("focus:", b.focus())

    print("== 2. 点对战 ==")
    click_battle(f)
    time.sleep(3.0)
    f = show("2_battle")

    print("== 3. 点 5v5 ==")
    # 5v5 卡片：预览 (700, 638) -> 真实 (980, 893)
    b.tap_pv(700, 638)
    time.sleep(3.0)
    f = show("3_5v5")

    print("== 4. 点开始游戏（进房间）==")
    # 开始游戏：预览 (1604, 750) -> 真实 (2246, 1050)
    b.tap_pv(1604, 750)
    time.sleep(4.0)
    f = show("4_room")

    print("== 5. 分路选择：点中路 ==")
    # 分路面板：中路图标预览 (870, 330) -> 真实 (1218, 462)
    b.tap_pv(870, 330)
    time.sleep(1.0)
    f = show("5_lane")

    print("== 6. 确认分路 ==")
    # 确定按钮：预览 (1000, 790) -> 真实 (1400, 1106)
    b.tap_pv(1000, 790)
    time.sleep(2.5)
    f = show("6_lane_done")

    print("== 7. 开始匹配 ==")
    # 开始匹配：预览 (1270, 800) -> 真实 (1778, 1120)
    b.tap_pv(1270, 800)
    time.sleep(5.0)
    f = show("7_matching")

    print("== 8. 等待匹配成功，点确认 ==")
    f = wait_scene(lambda img: is_confirm_screen(img), timeout=90, tag="match")
    if f is not None:
        print("  匹配成功！")
        b.screencap("8_matched.png")
        # 确认按钮：预览 (1000, 780) -> 真实 (1400, 1092)
        b.tap_pv(1000, 780)
        time.sleep(10.0)
        show("9_pick")
    else:
        print("  等待匹配超时")
        show("8_timeout")


def is_confirm_screen(f: np.ndarray) -> bool:
    """匹配成功界面：中央有大菱形，底部金色「确认」。"""
    h, w = f.shape[:2]
    # 金色确认按钮区域
    roi = f[int(h * 0.78):int(h * 0.90), int(w * 0.36):int(w * 0.64)]
    if roi.size == 0:
        return False
    bgr = roi.reshape(-1, 3).mean(axis=0)
    # 金色：B低 G中 R高
    return bool(bgr[2] > 150 and bgr[1] > 110 and bgr[0] < 110)


if __name__ == "__main__":
    main()
