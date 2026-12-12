"""界面状态识别 —— 阈值来自实测标定（calibrate.py 的输出）。

【标定数据（多张人工确认截图，归一化到 640x288 后提特征）】
state      mean           gold_battle      gold_bottom      blue_bottom     right_edges   center_edges
lobby      86.6~ 89.3     76.4~114.0       0.0~  0.2        3.0~  3.2       0.12~ 0.13    0.15~ 0.17
battle    100.7~100.9    102.4~107.3       0.0~  0.0      254.9~254.9       0.08~ 0.08    0.19~ 0.19
mode5v5   124.7~124.7      4.0~  4.3      12.6~ 13.1        0.0~  0.0       0.08~ 0.08    0.15~ 0.15
aimode     75.4~ 75.5      1.7~  1.7       1.1~  1.1       65.2~ 65.3       0.14~ 0.14    0.09~ 0.09
room       75.9~ 81.7      0.0~  0.6       0.3~ 31.2       21.4~121.9       0.12~ 0.13    0.03~ 0.05
result     73.9~ 74.2      0.3~  0.3      21.8~ 21.8       42.1~ 42.1       0.05~ 0.06    0.12~ 0.13

【判别顺序（每步用区分度最大的特征）】
1. mean < 8                          → black
2. blue_bottom > 200                 → battle   （唯一，其余都 < 122）
3. gold_battle > 50                  → lobby    （76+，battle 也 100+ 但已被第 2 步拦掉）
4. mean > 115                        → mode5v5  （124.7，其余都 < 101）
5. center_edges < 0.07               → room     （0.03-0.05，其余都 > 0.09）
6. right_edges < 0.08                → result   （0.05-0.06，aimode 是 0.14）
7. 其余                              → aimode
"""
from __future__ import annotations

import cv2
import numpy as np

NORM_W, NORM_H = 640, 288


def normalize(f: np.ndarray) -> np.ndarray:
    return cv2.resize(f, (NORM_W, NORM_H), interpolation=cv2.INTER_AREA)


def _r(hsv, lo, hi) -> float:
    """HSV 范围内的像素占比，0-255 量纲（cv2.inRange 输出 0/255）。"""
    if hsv.size == 0:
        return 0.0
    return float(cv2.inRange(hsv, lo, hi).mean())


def _e(bgr) -> float:
    if bgr.size == 0:
        return 0.0
    g = cv2.cvtColor(bgr, cv2.COLOR_BGR2GRAY)
    return float((cv2.Canny(g, 50, 150) > 0).mean())


def features(f_raw: np.ndarray) -> dict:
    f = normalize(f_raw)
    h, w = f.shape[:2]

    def reg(a, b, c, d):
        return f[int(h * a):int(h * b), int(w * c):int(w * d)]

    def hsv(a, b, c, d):
        r = reg(a, b, c, d)
        return cv2.cvtColor(r, cv2.COLOR_BGR2HSV) if r.size else np.zeros((0, 3), np.uint8)

    return {
        "mean": float(f.mean()),
        "gold_battle": _r(hsv(0.63, 0.76, 0.30, 0.50), (10, 90, 110), (40, 255, 255)),
        "gold_bottom": _r(hsv(0.85, 1.00, 0.25, 0.75), (10, 90, 110), (40, 255, 255)),
        "blue_bottom": _r(hsv(0.86, 0.96, 0.25, 0.72), (95, 80, 120), (125, 255, 255)),
        "right_edges": _e(reg(0.10, 0.95, 0.72, 1.0)),
        "center_edges": _e(reg(0.25, 0.75, 0.30, 0.72)),
        "mid_edges": _e(reg(0.15, 0.80, 0.12, 0.72)),
        "top_edges": _e(reg(0.0, 0.10, 0.10, 0.90)),
    }


def classify(f: np.ndarray, verbose=False) -> str:
    ft = features(f)
    if verbose:
        for k, v in ft.items():
            print(f"    {k:14s} {v:.2f}")

    if ft["mean"] < 8:
        return "black"
    if ft["blue_bottom"] > 200:
        return "battle"
    if ft["gold_battle"] > 50:
        return "lobby"
    if ft["mean"] > 115:
        return "mode5v5"
    if ft["center_edges"] < 0.07:
        return "room"
    if ft["right_edges"] < 0.08:
        return "result"
    return "aimode"


# 各状态对应的「离开」动作（真实坐标）
LEAVE = {
    "lobby":   (1176,  914),
    "battle":  ( 980,  893),
    "mode5v5": (1779, 1044),
    "aimode":  (2128,  994),   # 开始练习
    "room":    (1774, 1155),   # 开始匹配
    "result":  (1226, 1139),   # 返回大厅
    "other":   (270,    62),   # 返回箭头
    "black":   (1400,  630),
}


if __name__ == "__main__":
    import os
    import sys
    import subprocess

    # 先用标定图集自检
    sys.path.insert(0, ".")
    from calibrate import KNOWN
    ok = 0
    tot = 0
    for fn, truth in KNOWN.items():
        if not os.path.exists(fn):
            continue
        img = cv2.imread(fn)
        if img is None:
            continue
        pred = classify(img)
        tot += 1
        ok += int(pred == truth)
        mark = "✓" if pred == truth else f"✗ (pred={pred})"
        if pred != truth:
            print(f"  {fn:22s} truth={truth:8s} {mark}")
    print(f"\n标定集准确率: {ok}/{tot} = {ok/max(tot,1):.1%}")

    # 再测当前实时画面（必须用当前设备序列号，不能沿用旧 vivo）
    from bot_base import SERIAL as _serial
    p = subprocess.run(["adb", "-s", _serial, "exec-out",
                        "screencap", "-p"], capture_output=True, timeout=30)
    cur = cv2.imdecode(np.frombuffer(p.stdout, np.uint8), cv2.IMREAD_COLOR)
    print("\n当前画面:", classify(cur, verbose=True))
