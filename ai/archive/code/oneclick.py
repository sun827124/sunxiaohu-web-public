"""一键进局 —— 带匹配确认的实时响应。

【关键教训】
匹配成功界面只给约 20-25 秒，超时未确认就自动取消并退回大厅。
而且反复"未确认"会累积惩罚（"因为你最近拒绝太多场游戏...不能加入队列"）。
所以：开始匹配后必须以 ≤1.5s 间隔轮询，检测到"确认"金色按钮立即点。

匹配成功的画面特征（实测）：
  - 中央大菱形 + 顶部蓝紫色光芒
  - 底部有金色「确认」按钮，HSV 金色，宽约 430px，位于 y≈0.84H
  - 整体 mean 约 70-75（比大厅暗）
"""
from __future__ import annotations

import sys
import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260


def find_confirm_button(f: np.ndarray):
    """找底部的金色「确认」按钮。返回 (x,y) 或 None。"""
    h, w = f.shape[:2]
    roi = f[int(h * 0.75):int(h * 0.93), int(w * 0.30):int(w * 0.70)]
    if roi.size == 0:
        return None
    hsv = cv2.cvtColor(roi, cv2.COLOR_BGR2HSV)
    mask = cv2.inRange(hsv, (10, 90, 110), (40, 255, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    best = None
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        # 「确认」按钮特征：宽扁，面积大
        if a > 12000 and ww > 250 and 40 < hh < 200:
            if best is None or a > best[0]:
                best = (int(a), int(ce[i][0]) + int(w * 0.30),
                        int(ce[i][1]) + int(h * 0.75))
    return (best[1], best[2]) if best else None


def find_gold_anywhere(f: np.ndarray, min_area=15000):
    """全画面找大金色按钮（开始匹配 / 开始练习 / 确定）。"""
    hsv = cv2.cvtColor(f, cv2.COLOR_BGR2HSV)
    mask = cv2.inRange(hsv, (10, 90, 110), (40, 255, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    out = []
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        if a > min_area and ww > 250 and 40 < hh < 220:
            out.append((int(a), int(ce[i][0]), int(ce[i][1]), int(ww), int(hh)))
    out.sort(reverse=True)
    return out


def wait_and_confirm(timeout=120, poll=0.9) -> bool:
    """轮询等匹配成功，立刻点确认。"""
    t0 = time.time()
    announced = False
    while time.time() - t0 < timeout:
        f = b.screencap()
        btn = find_confirm_button(f)
        if btn is not None:
            el = time.time() - t0
            print(f"  [{el:.1f}s] 检测到确认按钮 @{btn}，立即点击")
            b.tap(*btn)
            time.sleep(1.0)
            # 复核是否离开匹配页
            f2 = b.screencap()
            if find_confirm_button(f2) is None:
                print("  ✓ 已确认，进入选人/加载")
                return True
            print("  确认未生效，重试")
            b.tap(*btn)
            time.sleep(1.0)
            return True
        if not announced and time.time() - t0 > 3:
            print(f"  [{time.time()-t0:.0f}s] 等待匹配中...")
            announced = True
        time.sleep(poll)
    print("  ✗ 等待匹配超时")
    return False


if __name__ == "__main__":
    print("=== 当前状态 ===")
    f = b.screencap("one_start.png")
    print(f"  mean={float(f.mean()):.1f}")
    golds = find_gold_anywhere(f)
    print(f"  金色按钮: {golds[:3]}")

    # 如果在组队页，点开始匹配
    if golds:
        # 最靠下的金色大按钮通常是主操作
        g = max(golds, key=lambda t: t[2])
        if g[2] > H * 0.75:
            print(f"=== 点开始匹配 @({g[1]},{g[2]}) ===")
            b.tap(g[1], g[2])
            time.sleep(2.0)
            print("=== 轮询匹配 ===")
            ok = wait_and_confirm(timeout=150)
            print("结果:", "已进入" if ok else "失败")
            b.screencap("one_result.png")
