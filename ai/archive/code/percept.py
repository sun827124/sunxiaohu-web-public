"""感知层骨架：抓帧 + 关键区域裁剪 + 界面状态分类。

先用最朴素的模板/颜色统计把界面状态分开，证明「模型能看懂屏幕」这条链是通的。
后续用 CNN 替换 classify()，接口不变。
"""
from __future__ import annotations

import json
import os
import time

import cv2
import numpy as np

W, H = 1260, 2800


def crop(frame, x1, y1, x2, y2):
    return frame[y1:y2, x1:x2]


# 预定义感兴趣区域（物理像素）
ROI = {
    "minimap": (0, 0, 300, 300),            # 左上小地图
    "hp_bar": (60, 2620, 400, 2680),         # 左下血条（局内）
    "skill_q": (980, 2380, 1100, 2500),      # 技能区
    "joystick": (60, 2200, 340, 2500),       # 左下摇杆
    "gold": (520, 2620, 760, 2680),
}


def frame_stats(frame, roi):
    x1, y1, x2, y2 = ROI[roi]
    reg = crop(frame, x1, y1, x2, y2)
    if reg.size == 0:
        return None
    hsv = cv2.cvtColor(reg, cv2.COLOR_BGR2HSV)
    return {
        "mean_bgr": reg.reshape(-1, 3).mean(axis=0).round(1).tolist(),
        "mean_hsv": hsv.reshape(-1, 3).mean(axis=0).round(1).tolist(),
        "std": float(reg.std().round(1)),
        "has_red": int(((hsv[:, :, 0] < 10) | (hsv[:, :, 0] > 170)).sum()),
        "has_green": int(((hsv[:, :, 0] > 45) & (hsv[:, :, 0] < 85)).sum()),
    }


def describe(frame) -> dict:
    """把一帧变成可判定的特征字典。"""
    out = {"shape": list(frame.shape), "rois": {}}
    for k in ROI:
        s = frame_stats(frame, k)
        if s:
            out["rois"][k] = s
    # 全局亮度/色彩复杂度
    gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
    out["global_mean"] = float(gray.mean().round(1))
    out["global_std"] = float(gray.std().round(1))
    # 边缘密度（界面越复杂越高）
    edges = cv2.Canny(gray, 60, 160)
    out["edge_density"] = float((edges > 0).mean().round(4))
    return out


def grab_once(serial: str | None = None, path: str | None = None) -> np.ndarray:
    """单帧抓取（exec-out，约 0.8s），解码为 BGR。"""
    cmd = ["adb"] + (["-s", serial] if serial else []) + ["exec-out", "screencap", "-p"]
    p = subprocess_run(cmd)
    data = p
    if path:
        with open(path, "wb") as f:
            f.write(data)
    arr = np.frombuffer(data, dtype=np.uint8)
    return cv2.imdecode(arr, cv2.IMREAD_COLOR)


def subprocess_run(cmd) -> bytes:
    import subprocess
    p = subprocess.run(cmd, capture_output=True, timeout=30)
    return p.stdout


if __name__ == "__main__":
    import sys
    s = sys.argv[1] if len(sys.argv) > 1 else None
    t0 = time.time()
    f = grab_once(s)
    print(f"grab {time.time()-t0:.2f}s shape={f.shape}")
    d = describe(f)
    print(json.dumps(d, indent=2, ensure_ascii=False))
    cv2.imwrite("percept_test.png", f)
