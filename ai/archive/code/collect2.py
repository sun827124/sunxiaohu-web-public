"""按界面状态采集训练数据 —— 比"动作前一帧"标注更稳健。

核心思路：
  每个界面(状态)对应一个确定的正确动作。先可靠识别状态，再给该状态的帧打标签。
  这样即使导航脚本走岔了，只要我确认了当前是哪个界面，标签就是对的。

状态 → 动作：
  lobby        大厅          -> 点对战
  battle       对战模式页     -> 点 5v5
  room         组队/房间页    -> 点开始匹配
  matched      匹配成功页     -> 点确认
  pick         选人页        -> 点确定
  dialog       弹窗(是否返回) -> 点确定关闭
  unknown      未知          -> 返回

识别手段（都是实测稳定的）：
  - 大厅: 底部有 3 个金色主按钮，左侧好友栏，平均亮度 85-95
  - 对战页: 5 张竖长卡片
  - 弹窗: 中央有深蓝矩形 + 底部两个按钮(取消/确定)，亮度骤降
"""
from __future__ import annotations

import json
import os
import time

import cv2
import numpy as np

import bot_base as b

DATA = "train_data2"
W, H = 2800, 1260
SAVE_W, SAVE_H = 224, 100

# 状态 -> (动作名, 归一化 x, 归一化 y)
STATE_ACTION = {
    "lobby":   ("tap_battle",   0.416, 0.790),
    "battle":  ("tap_5v5",      0.350, 0.709),
    "room":    ("tap_start",    0.640, 0.847),
    "matched": ("tap_confirm",  0.500, 0.867),
    "pick":    ("tap_confirm",  0.500, 0.900),
    "dialog":  ("tap_ok",       0.550, 0.720),
    "unknown": ("tap_back",     0.070, 0.046),
}


def detect_dialog(f: np.ndarray) -> bool:
    """中央深蓝矩形弹窗 + 整体变暗。"""
    h, w = f.shape[:2]
    c = f[int(h * 0.30):int(h * 0.70), int(w * 0.35):int(w * 0.65)]
    if c.size == 0:
        return False
    mean_c = float(c.mean())
    mean_all = float(f.mean())
    # 弹窗区比周围明显更暗，且整体亮度低
    return mean_c < 70 and mean_all < 95


def detect_lobby(f: np.ndarray) -> bool:
    """大厅：底部中央金色三角按钮区域亮。"""
    h, w = f.shape[:2]
    roi = f[int(h * 0.68):int(h * 0.80), int(w * 0.36):int(w * 0.64)]
    if roi.size == 0:
        return False
    bgr = roi.reshape(-1, 3).mean(axis=0)
    return bool(bgr[2] > 120 and bgr[1] > 90)


def classify_state(f: np.ndarray) -> str:
    if float(f.mean()) < 6:
        return "black"
    if detect_dialog(f):
        return "dialog"
    if detect_lobby(f):
        return "lobby"
    gray = cv2.cvtColor(f, cv2.COLOR_BGR2GRAY)
    edges = cv2.Canny(gray, 60, 160)
    d = float((edges > 0).mean())
    if d > 0.08:
        return "battle"
    return "unknown"


def frame_for_model(f):
    return cv2.resize(f, (SAVE_W, SAVE_H), interpolation=cv2.INTER_AREA)


class Collector:
    def __init__(self, out_dir=DATA):
        self.out = out_dir
        os.makedirs(out_dir, exist_ok=True)
        self.index = []

    def add(self, frame, state):
        name = f"{len(self.index):05d}_{state}.png"
        cv2.imwrite(os.path.join(self.out, name), frame_for_model(frame))
        act, nx, ny = STATE_ACTION[state]
        self.index.append({"file": name, "state": state, "action": act,
                           "x": nx, "y": ny, "t": time.strftime("%H:%M:%S")})

    def save(self):
        with open(os.path.join(self.out, "index.json"), "w", encoding="utf-8") as f:
            json.dump(self.index, f, ensure_ascii=False, indent=1)
        from collections import Counter
        c = Counter(r["state"] for r in self.index)
        print(f"数据集 {len(self.index)} 条:", dict(c))


def burst_collect(col: Collector, seconds=1.8, fps=6, size="1280x576"):
    """用 h264 流一次采多帧（比 screencap 快得多），全部标同一状态。"""
    import av
    import subprocess
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", "--bit-rate=6M",
            "--time-limit", str(int(seconds) + 1), "--size", size, "-"])
    p = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    t0 = time.time()
    interval = 1.0 / fps
    nxt = 0.0
    added = 0
    try:
        while time.time() - t0 < seconds:
            chunk = p.stdout.read(32768)
            if not chunk:
                break
            try:
                for pkt in codec.parse(chunk):
                    for fr in codec.decode(pkt):
                        now = time.time() - t0
                        if now >= nxt:
                            img = fr.to_ndarray(format="bgr24")
                            st = classify_state(img)
                            if st not in ("black",):
                                col.add(img, st)
                                added += 1
                            nxt = now + interval
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return added


def tap_state(state):
    act, nx, ny = STATE_ACTION[state]
    b.tap(int(nx * W), int(ny * H))


if __name__ == "__main__":
    col = Collector()
    # 清空旧数据
    for f in os.listdir(DATA):
        if f.endswith(".png") or f == "index.json":
            os.remove(os.path.join(DATA, f))

    for rnd in range(4):
        print(f"--- round {rnd+1} ---")
        n = burst_collect(col, seconds=1.8)
        print(f"  采到 {n} 帧")
        st = classify_state(b.screencap())
        print(f"  当前状态: {st}")
        tap_state(st)
        time.sleep(2.5)

    col.save()
