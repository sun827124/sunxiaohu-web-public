"""用 h264 流高速采集数据集 —— 比 screencap 快 50 倍。

screencap: 0.7s/帧 = 1.4fps
screenrecord h264 + PyAV: 69fps（实测）

采集策略：进入目标界面后，录 3 秒，抽 10 帧存盘。
这样一次采集 10 帧有效样本，而不是 1 帧。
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

OUT = "dataset"
# screenrecord 的 --size 必须被编码器接受：700x315 失败，640x288 / 1280x576 可用
SIZE = "1280x576"
SAVE_W, SAVE_H = 224, 100   # 最终训练尺寸


def record_frames(seconds=3.0, size=SIZE, bitrate="6M", target_fps=8):
    """录一段，返回抽好的帧列表（BGR）。"""
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", f"--bit-rate={bitrate}",
            "--time-limit", str(int(seconds) + 1), "--size", size, "-"])
    proc = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    frames = []
    t0 = time.time()
    interval = 1.0 / target_fps
    next_keep = 0.0
    try:
        while time.time() - t0 < seconds:
            chunk = proc.stdout.read(32768)
            if not chunk:
                break
            try:
                for pkt in codec.parse(chunk):
                    for fr in codec.decode(pkt):
                        now = time.time() - t0
                        if now >= next_keep:
                            frames.append(fr.to_ndarray(format="bgr24"))
                            next_keep = now + interval
            except Exception:
                continue
    finally:
        try:
            proc.terminate()
        except Exception:
            pass
    return frames


def save_frames(frames, label, max_save=12):
    os.makedirs(OUT, exist_ok=True)
    saved = 0
    for i, f in enumerate(frames[:max_save]):
        small = cv2.resize(f, (SAVE_W, SAVE_H), interpolation=cv2.INTER_AREA)
        cv2.imwrite(os.path.join(OUT, f"{label}_{int(time.time()*1000)}_{i}.png"), small)
        saved += 1
    return saved


def collect_scene(label, seconds=2.5):
    frames = record_frames(seconds=seconds)
    n = save_frames(frames, label)
    print(f"  {label:14s} 抽帧 {len(frames):3d} -> 存 {n}")
    return n


if __name__ == "__main__":
    print("=== 采集器自检：录当前画面 ===")
    t0 = time.time()
    fr = record_frames(seconds=2.0)
    dt = time.time() - t0
    print(f"录 2s 得 {len(fr)} 帧, 耗时 {dt:.1f}s -> 有效 {len(fr)/dt:.1f} fps")
    if fr:
        print("帧尺寸:", fr[0].shape)
