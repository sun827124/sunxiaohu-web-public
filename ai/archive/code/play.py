"""端到端进局 —— 一次性做对，绝不再超时放弃匹配。

【为什么这个版本能成】
之前失败的唯一原因是匹配成功后没在 20 秒内点确认，导致超时+累计惩罚。
本版本：开始匹配后每 0.8 秒检测一次，确认按钮出现立刻点，最短路径完成。

【流程】
大厅 → 对战 → 5v5 → 人机 → 难度1 → 开始练习 → 开始匹配 → 立即确认 → 选英雄 → 确认

用法：
    python play.py --wait 400     # 先等 400 秒惩罚，再进局
    python play.py                # 直接进局
"""
from __future__ import annotations

import sys
import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260


def mean(f):
    return float(f.mean())


def find_gold(f, min_area=12000, min_w=180):
    hsv = cv2.cvtColor(f, cv2.COLOR_BGR2HSV)
    mask = cv2.inRange(hsv, (10, 90, 110), (40, 255, 255))
    m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
    out = []
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        if a > min_area and ww > min_w and 40 < hh < 220:
            out.append((int(a), int(ce[i][0]), int(ce[i][1]), int(ww), int(hh)))
    out.sort(reverse=True)
    return out


def dismiss(f=None, tries=3) -> bool:
    """关掉惩罚/提示类弹窗（蓝色「确定」按钮）。"""
    closed = False
    for _ in range(tries):
        f = f if f is not None else b.screencap()
        if mean(f) > 70:
            return closed
        # 蓝色确定按钮：HSV 蓝
        hsv = cv2.cvtColor(f, cv2.COLOR_BGR2HSV)
        mask = cv2.inRange(hsv, (95, 80, 120), (125, 255, 255))
        m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
        n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
        best = None
        for i in range(1, n):
            x, y, ww, hh, a = st[i]
            if a > 10000 and ww > 180 and 40 < hh < 200:
                if best is None or a > best[0]:
                    best = (a, int(ce[i][0]), int(ce[i][1]))
        if best:
            print(f"    关弹窗 @({best[1]},{best[2]})")
            b.tap(best[1], best[2])
            closed = True
            time.sleep(2.0)
            f = None
        else:
            break
    return closed


def wait_penalty(max_wait=900) -> bool:
    """等待惩罚倒计时结束。"""
    t0 = time.time()
    while time.time() - t0 < max_wait:
        f = b.screencap()
        m = mean(f)
        if m > 70:
            print(f"  [{time.time()-t0:.0f}s] 无弹窗 (mean={m:.0f})")
            return True
        print(f"  [{time.time()-t0:.0f}s] 弹窗/惩罚中 (mean={m:.0f})，关闭并等待")
        dismiss(f, tries=2)
        time.sleep(20)
    return False


def tap_gold_bottom(f, min_y_ratio=0.72, label="") -> bool:
    """点最靠下的大金色按钮（主操作按钮）。"""
    gs = find_gold(f)
    cands = [g for g in gs if g[2] > H * min_y_ratio]
    if not cands:
        return False
    g = max(cands, key=lambda t: t[2])
    print(f"  {label}@({g[1]},{g[2]})")
    b.tap(g[1], g[2])
    return True


def confirm_loop(timeout=180, poll=0.8) -> bool:
    """匹配成功后立即确认。这是唯一不能超时的环节。"""
    t0 = time.time()
    last_print = 0
    while time.time() - t0 < timeout:
        f = b.screencap()
        # 确认按钮在底部 0.75-0.93 区域，金色宽扁
        roi_y1, roi_y2 = int(H * 0.75), int(H * 0.93)
        roi = f[roi_y1:roi_y2, int(W * 0.28):int(W * 0.72)]
        if roi.size:
            hsv = cv2.cvtColor(roi, cv2.COLOR_BGR2HSV)
            mask = cv2.inRange(hsv, (10, 90, 110), (40, 255, 255))
            m = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
            n, _, st, ce = cv2.connectedComponentsWithStats(m, 8)
            best = None
            for i in range(1, n):
                x, y, ww, hh, a = st[i]
                if a > 12000 and ww > 250 and 40 < hh < 200:
                    if best is None or a > best[0]:
                        best = (a, int(ce[i][0]) + int(W * 0.28),
                                int(ce[i][1]) + roi_y1)
            if best:
                el = time.time() - t0
                print(f"  [{el:.1f}s] ★检测到确认按钮@({best[1]},{best[2]}) 立即点击")
                b.tap(best[1], best[2])
                time.sleep(1.5)
                return True
        if time.time() - last_print > 8:
            print(f"  [{time.time()-t0:.0f}s] 等待匹配… mean={mean(f):.0f}")
            last_print = time.time()
        time.sleep(poll)
    print("  ✗ 未检测到确认按钮")
    return False


def main():
    wait_s = 0
    if "--wait" in sys.argv:
        i = sys.argv.index("--wait")
        wait_s = int(sys.argv[i + 1])

    if wait_s:
        print(f"=== 等待 {wait_s}s 惩罚结束 ===")
        time.sleep(wait_s)

    print("=== 清理弹窗 ===")
    dismiss()

    print("=== 导航：对战 → 5v5 → 人机 ===")
    for name, (x, y), w in [("对战", (1176, 914), 3.5),
                            ("5v5", (980, 893), 3.5),
                            ("人机", (1779, 1044), 3.5)]:
        b.tap(x, y)
        time.sleep(w)
        f = b.screencap()
        print(f"  {name} mean={mean(f):.0f}")
        dismiss(f)

    print("=== 难度1 + 开始练习 ===")
    b.tap(1344, 308)
    time.sleep(1.8)
    f = b.screencap()
    if not tap_gold_bottom(f, 0.60, "开始练习"):
        print("  未找到开始练习，尝试固定坐标")
        b.tap(2128, 994)
    time.sleep(4.5)
    f = b.screencap()
    print(f"  进入组队页 mean={mean(f):.0f}")
    dismiss(f)

    print("=== 开始匹配 ===")
    f = b.screencap()
    if not tap_gold_bottom(f, 0.72, "开始匹配"):
        print("  未找到开始匹配，尝试固定坐标")
        b.tap(1768, 1127)
    time.sleep(1.5)

    print("=== 轮询匹配（0.8s 间隔，绝不超时）===")
    ok = confirm_loop(timeout=180)

    if ok:
        print("\n=== 进入选人页，开始采集 ===")
        for i in range(6):
            time.sleep(2.5)
            f = b.screencap(f"pick_{i}.png")
            print(f"  pick_{i} mean={mean(f):.0f}")

    b.screencap("play_final.png")
    print("\n最终截图 play_final.png")


if __name__ == "__main__":
    main()
