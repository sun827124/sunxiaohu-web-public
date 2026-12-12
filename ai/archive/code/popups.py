"""通用弹窗处理 + 稳健采集。

弹窗处理策略（覆盖王者荣耀里绝大多数弹窗）：
  1. 找右上角白色 X（阈值 + 连通块）
  2. 找底部金色主按钮（确定/同意/开始）
  3. 都找不到就按坐标兜底
"""
from __future__ import annotations

import os
import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260


def find_white_x(f: np.ndarray, min_area=150, max_area=8000):
    """在整个画面上找白色 X。"""
    gray = cv2.cvtColor(f, cv2.COLOR_BGR2GRAY)
    _, m = cv2.threshold(gray, 190, 255, cv2.THRESH_BINARY)
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    cands = []
    for i in range(1, n):
        x, y, w, h, a = st[i]
        if min_area < a < max_area and 0.5 < w / max(h, 1) < 2.0 and w < 110 and h < 110:
            cands.append((int(a), int(ce[i][0]), int(ce[i][1])))
    # 优先右上区域
    cands.sort(key=lambda c: -c[0])
    return cands


def find_gold_buttons(f: np.ndarray, min_area=5000):
    mask = cv2.inRange(f, (0, 120, 160), (100, 200, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((7, 7), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, a = st[i]
        if a > min_area and w > 120 and h > 35:
            out.append({"area": int(a), "center": (int(ce[i][0]), int(ce[i][1])),
                        "bbox": (int(x), int(y), int(w), int(h))})
    out.sort(key=lambda d: -d["area"])
    return out


def dismiss_popups(max_rounds=6, verbose=True) -> int:
    """反复关弹窗，直到画面稳定。返回关闭次数。"""
    closed = 0
    prev = None
    for i in range(max_rounds):
        f = b.screencap()
        if prev is not None and f.shape == prev.shape:
            diff = float(cv2.absdiff(f, prev).mean())
            if diff < 1.0:
                break
        prev = f

        golds = find_gold_buttons(f)
        xes = find_white_x(f)

        # 优先点中央偏下的金色按钮（弹窗的确定/同意）
        center_golds = [g for g in golds
                        if abs(g["center"][0] - W / 2) < W * 0.30
                        and g["center"][1] > H * 0.5]
        if center_golds:
            g = center_golds[0]
            if verbose:
                print(f"    点金色按钮 {g['center']}")
            b.tap(*g["center"])
            closed += 1
            time.sleep(2.0)
            continue

        # 找 X（右上优先）
        if xes:
            xs = [x for x in xes if x[1] > W * 0.6 and x[2] < H * 0.35]
            tgt = xs[0] if xs else xes[0]
            if verbose:
                print(f"    点 X {tgt[1:]}")
            b.tap(tgt[1], tgt[2])
            closed += 1
            time.sleep(1.8)
            continue
        break
    return closed


if __name__ == "__main__":
    print("当前 focus:", b.focus())
    f = b.screencap("pp.png")
    print("mean:", round(float(f.mean()), 1))
    print("gold:", [(g["area"], g["center"]) for g in find_gold_buttons(f)][:4])
    print("white_x:", find_white_x(f)[:4])
    n = dismiss_popups()
    print("关闭弹窗数:", n)
    f2 = b.screencap("pp2.png")
    print("after mean:", round(float(f2.mean()), 1))
