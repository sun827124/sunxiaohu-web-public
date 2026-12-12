"""批量采集界面样本 —— 用已验证的导航路径，每个界面录多帧。

【为什么能采这么多】
h264 流 60fps，每个界面录 3 秒能抽 20+ 帧（含动画差异）。
沿导航路径走一圈：6 个界面 × 20 帧 ≈ 120 样本，是之前 39 的 3 倍。

导航路径（全部实测验证）：
  大厅 对战      (1176,  914)
  battle 5v5    ( 980,  893)
  v5 人机       (1779, 1044)
  aimode 难度1  (1344,  308)
  aimode 开始练习 (2128, 994)
  room 开始匹配 (1774, 1155)
"""
from __future__ import annotations

import json
import os
import subprocess
import time

import av
import cv2
import numpy as np

import bot_base as b

OUT = "ds_v2"
SW, SH = 160, 72
os.makedirs(OUT, exist_ok=True)

# (状态名, 在什么界面采, 采完后点哪里离开)
ROUTE = [
    ("lobby",   (1176, 914)),
    ("battle",  (980,  893)),
    ("mode5v5", (1779, 1044)),
    ("aimode",  (1344, 308)),
    ("room",    (1774, 1155)),
]


def burst(seconds=3.0, size="1280x576", fps=8):
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", "--bit-rate=6M",
            "--time-limit", str(int(seconds) + 2), "--size", size, "-"])
    p = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                         stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    t0 = time.time()
    nxt = 0.0
    frames = []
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
                            frames.append(fr.to_ndarray(format="bgr24"))
                            nxt = now + 1.0 / fps
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return frames


def ensure_lobby():
    """回到大厅：点左上返回箭头直到亮度正常。"""
    for _ in range(5):
        f = b.screencap()
        m = float(f.mean())
        if 80 < m < 100:
            return True
        b.tap(270, 62)
        time.sleep(1.8)
    return False


def main():
    rows = []
    print("=== 回大厅 ===")
    ensure_lobby()

    for idx, (state, next_xy) in enumerate(ROUTE):
        print(f"=== {state} ===")
        frames = burst(3.0, fps=8)
        kept = [f for f in frames if 8 < float(f.mean()) < 250]
        for i, f in enumerate(kept):
            name = f"{state}_{i:03d}.png"
            cv2.imwrite(os.path.join(OUT, name),
                        cv2.resize(f, (SW, SH), interpolation=cv2.INTER_AREA))
            rows.append({"file": name, "state": state})
        print(f"  采 {len(frames)} 帧, 保留 {len(kept)}")

        b.tap(*next_xy)
        time.sleep(4.0)

        # 清理弹窗
        f = b.screencap()
        if float(f.mean()) < 75:
            for px, py in [(1400, 878), (2185, 162)]:
                b.tap(px, py)
                time.sleep(1.2)

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)
    from collections import Counter
    print(f"\n总样本 {len(rows)}")
    print(dict(Counter(r["state"] for r in rows)))


if __name__ == "__main__":
    main()
