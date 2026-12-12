"""用 h264 流在每个界面连采多帧 —— 20 张变 200+ 张。

为什么这样做：
  单张 screencap 要 0.7s，20 张截图只能得到 20 个样本。
  但 screenrecord 能 60fps 出流，同一界面录 1.5s 就能抽 10 帧。
  10 个界面 × 10 帧 = 100+ 样本，且每帧有细微差异（动画/粒子），
  相当于免费的数据增量。

导航路径（实测可用，真实坐标 2800x1260）：
  登录页 -> 开始游戏(2346,1032) -> 大厅
  大厅 -> 对战(1176,914) -> 对战模式页
  对战模式页 -> 5v5卡片(980,893) -> 5v5峡谷页
  5v5峡谷页 -> 人机(1779,1044) -> 人机难度页
  人机难度页 -> 难度1(1344,308) -> 开始练习(2133,1042) -> 组队页
  组队页 -> 开始匹配(1778,1120) -> 匹配中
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

OUT = "ds_big"
SW, SH = 224, 100
os.makedirs(OUT, exist_ok=True)

# 状态 -> 离开该状态的动作（真实坐标）
NEXT = {
    "login":   (2346, 1032),   # 开始游戏
    "lobby":   (1176,  914),   # 对战
    "battle":  ( 980,  893),   # 5v5
    "mode5v5": (1779, 1044),   # 人机
    "aimode":  (1344,  308),   # 难度1
    "room":    (1778, 1120),   # 开始匹配
}
ORDER = ["login", "lobby", "battle", "mode5v5", "aimode", "room"]


def burst(seconds=1.5, size="1280x576", bitrate="6M", target_fps=7):
    """录一小段并抽帧。"""
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", f"--bit-rate={bitrate}",
            "--time-limit", str(int(seconds) + 1), "--size", size, "-"])
    p = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                         stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    t0 = time.time()
    nxt = 0.0
    out = []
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
                            out.append(fr.to_ndarray(format="bgr24"))
                            nxt = now + 1.0 / target_fps
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return out


def main():
    rows = []
    total = 0
    for state in ORDER:
        print(f"=== {state} ===")
        frames = burst()
        # 过滤掉全黑/异常帧
        kept = [f for f in frames if 8 < float(f.mean()) < 250]
        for i, f in enumerate(kept):
            small = cv2.resize(f, (SW, SH), interpolation=cv2.INTER_AREA)
            name = f"{state}_{i:02d}.png"
            cv2.imwrite(os.path.join(OUT, name), small)
            rows.append({"file": name, "state": state})
            total += 1
        print(f"  抽到 {len(frames)} 帧, 保留 {len(kept)}")

        x, y = NEXT[state]
        print(f"  -> 点 ({x},{y})")
        b.tap(x, y)
        time.sleep(4.0)

        # 保存一张全尺寸供核对
        b.screencap(os.path.join(OUT, f"full_after_{state}.png"))

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as f:
        json.dump(rows, f, ensure_ascii=False, indent=1)
    from collections import Counter
    print(f"\n总样本 {total}")
    print("分布:", dict(Counter(r["state"] for r in rows)))


if __name__ == "__main__":
    main()
