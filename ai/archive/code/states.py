"""稳健的界面状态机 —— 用包名 + 画面特征双重判定。

【血泪教训】
- 游戏内按 KEYCODE_BACK 会弹「是否退出游戏?」，点「确定」直接退到桌面。
  所以导航绝不能用 back 键，必须点游戏内自带的返回箭头。
- 之前 classify_state 把手机桌面（亮度 161）误判成 lobby（大厅）。
  修法：先看 mCurrentFocus 的包名，不是 sgame 一律返回 not_game。
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260
SAVE_W, SAVE_H = 224, 100
PKG = "com.tencent.tmgp.sgame"

# 每个状态对应的正确动作（真实归一化坐标）
STATE_ACTION = {
    "lobby":    ("tap_battle",  0.416, 0.790),
    "battle":   ("tap_5v5",     0.350, 0.709),
    "room":     ("tap_start",   0.640, 0.847),
    "matched":  ("tap_confirm", 0.500, 0.867),
    "pick":     ("tap_confirm", 0.500, 0.900),
    "exit_dlg": ("tap_cancel",  0.430, 0.720),
}


def focused_pkg() -> str:
    out = b.sh("dumpsys window | grep -m1 mCurrentFocus")
    if PKG in out:
        return PKG
    for part in out.split():
        if "/" in part and "." in part:
            return part.split("/")[0]
    return "unknown"


def in_game() -> bool:
    return focused_pkg() == PKG


def detect_exit_dialog(f: np.ndarray) -> bool:
    """中央深蓝弹窗 + 底部两个按钮（左取消蓝、右确定金）。"""
    h, w = f.shape[:2]
    c = f[int(h * 0.32):int(h * 0.62), int(w * 0.36):int(w * 0.64)]
    if c.size == 0:
        return False
    return float(c.mean()) < 75 and float(f.mean()) < 100


def detect_lobby(f: np.ndarray) -> bool:
    """大厅：底部中央的「对战」金色三角按钮。"""
    h, w = f.shape[:2]
    roi = f[int(h * 0.66):int(h * 0.78), int(w * 0.38):int(w * 0.62)]
    if roi.size == 0:
        return False
    bgr = roi.reshape(-1, 3).mean(axis=0)
    gold = bgr[2] > 110 and bgr[1] > 85 and bgr[0] < 110
    return gold


def state(f: np.ndarray) -> str:
    if float(f.mean()) < 6:
        return "black"
    if not in_game():
        return "not_game"
    if detect_exit_dialog(f):
        return "exit_dlg"
    if detect_lobby(f):
        return "lobby"
    return "other"


def launch_game(timeout=40) -> bool:
    """冷启动到大厅。"""
    b.sh(f"am start -n {PKG}/{PKG}.SGameActivity", timeout=20)
    t0 = time.time()
    while time.time() - t0 < timeout:
        time.sleep(2.5)
        f = b.screencap()
        s = state(f)
        if s == "lobby":
            return True
    return False


if __name__ == "__main__":
    print("focus:", b.focus())
    print("pkg:", focused_pkg(), "in_game:", in_game())
    f = b.screencap("st.png")
    print("mean:", round(float(f.mean()), 1), "state:", state(f))
