"""采集 v4 —— 用实测标定的分类器（校准集 100% 准确）强制验证。

每个界面采 burst 帧后，**逐帧**用 states_v3.classify 复核，
只有判定与目标一致的帧才写入数据集。这样不可能再出现错标。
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
import states_v3 as sv

OUT = "ds_v4"
SW, SH = 160, 72
os.makedirs(OUT, exist_ok=True)

TARGETS = ["lobby", "battle", "mode5v5", "aimode", "room"]


def burst(seconds=2.5, size="1280x576", fps=8):
    cmd = (["adb", "-s", b.SERIAL, "exec-out", "screenrecord",
            "--output-format=h264", "--bit-rate=6M",
            "--time-limit", str(int(seconds) + 2), "--size", size, "-"])
    p = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                         stderr=subprocess.DEVNULL, bufsize=0)
    codec = av.CodecContext.create("h264", "r")
    codec.thread_type = "AUTO"
    t0 = time.time()
    nxt = 0.0
    out = []
    try:
        while time.time() - t0 < seconds:
            ch = p.stdout.read(32768)
            if not ch:
                break
            try:
                for pkt in codec.parse(ch):
                    for fr in codec.decode(pkt):
                        now = time.time() - t0
                        if now >= nxt:
                            out.append(fr.to_ndarray(format="bgr24"))
                            nxt = now + 1.0 / fps
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return out


def goto(target: str, max_try=8) -> bool:
    """用已验证的路径导航到目标界面。"""
    # 从大厅出发的固定路径
    paths = {
        "lobby": [],
        "battle": ["lobby"],
        "mode5v5": ["lobby", "battle"],
        "aimode": ["lobby", "battle", "mode5v5"],
        "room": ["lobby", "battle", "mode5v5", "aimode"],
    }
    need = paths.get(target, [])

    for attempt in range(max_try):
        st = sv.classify(b.screencap())
        if st == target:
            return True
        print(f"      [{attempt+1}] 当前 {st}")
        if st in need:
            # 在正确路径上，前进
            b.tap(*sv.LEAVE[st])
            time.sleep(3.5)
        elif st in ("result", "other", "black", "login"):
            b.tap(*sv.LEAVE.get(st, (270, 62)))
            time.sleep(2.5)
        else:
            # 走过头了，回退
            b.tap(*sv.LEAVE[st])
            time.sleep(2.5)
            b.tap(*sv.LEAVE.get(st, (270, 62)))
            time.sleep(2.0)
    return sv.classify(b.screencap()) == target


def main():
    rows = []
    counts = {}
    for target in TARGETS:
        print(f"=== {target} ===")
        if not goto(target):
            print(f"  ✗ 到不了，跳过")
            counts[target] = 0
            continue
        frames = burst(2.5, fps=8)
        kept = 0
        for fr in frames:
            # 逐帧复核，不符就丢
            if sv.classify(fr) != target:
                continue
            name = f"{target}_{kept:03d}.png"
            cv2.imwrite(os.path.join(OUT, name),
                        cv2.resize(fr, (SW, SH), interpolation=cv2.INTER_AREA))
            rows.append({"file": name, "state": target})
            kept += 1
        counts[target] = kept
        print(f"  采 {len(frames)} 帧 → 复核通过 {kept}")

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)
    print(f"\n总计 {len(rows)}")
    for k, v in counts.items():
        print(f"  {k:8s} {v}")


if __name__ == "__main__":
    main()
