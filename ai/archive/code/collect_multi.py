"""多轮采集 —— 让每个界面有"多次独立访问"的样本。

【为什么必须这么做】
之前的采集：每个状态只走一次流程，连续录 2.5 秒得 15 帧。
这 15 帧本质上是「同一张图的 15 个微小变体」，分组交叉验证时是 1 个独立场景。
结果：模型看起来训练集 100%，严格分组验证只有 23%（≈随机）。

【正确做法】
沿同一路径走 N 轮，每轮都是一次独立访问：界面动画相位不同、
队友头像不同、倒计时不同、推荐位不同。这样每类有 N 个独立组，
模型才能学到"这个界面的本质特征"而不是记忆某张图。

【实测分类器保证正确性】
每轮都用 states_v3.classify 验证当前界面，不符就不采。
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

OUT = "ds_multi"
SW, SH = 160, 72
ROUNDS = 5
os.makedirs(OUT, exist_ok=True)


def burst(seconds=1.6, size="1280x576", fps=6):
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


ROUTE = ["lobby", "battle", "mode5v5", "aimode", "room"]
# 从大厅出发，依次导航
PATH_TO = {
    "lobby":   [],
    "battle":  ["lobby"],
    "mode5v5": ["lobby", "battle"],
    "aimode":  ["lobby", "battle", "mode5v5"],
    "room":    ["lobby", "battle", "mode5v5", "aimode"],
}


def go_home() -> bool:
    """回大厅（点返回箭头，最多 8 次）。"""
    for _ in range(8):
        st = sv.classify(b.screencap())
        if st == "lobby":
            return True
        b.tap(*sv.LEAVE.get(st, (270, 62)))
        time.sleep(2.2)
    return sv.classify(b.screencap()) == "lobby"


def advance(cur: str) -> None:
    """从当前界面往前走一步。"""
    b.tap(*sv.LEAVE.get(cur, (270, 62)))
    time.sleep(3.2)


def main():
    rows = []
    for rnd in range(ROUNDS):
        print(f"\n===== 第 {rnd+1}/{ROUNDS} 轮 =====")
        if not go_home():
            print("  ✗ 回不到大厅，跳过本轮")
            continue

        for target in ROUTE:
            # 确保到目标界面
            ok = False
            for _ in range(6):
                st = sv.classify(b.screencap())
                if st == target:
                    ok = True
                    break
                if st in PATH_TO.get(target, []):
                    advance(st)
                else:
                    b.tap(*sv.LEAVE.get(st, (270, 62)))
                    time.sleep(2.2)
            if not ok:
                print(f"  {target}: ✗ 到不了")
                continue

            frames = burst(1.6, fps=6)
            kept = 0
            for fr in frames:
                if sv.classify(fr) != target:
                    continue
                name = f"r{rnd}_{target}_{kept:02d}.png"
                cv2.imwrite(os.path.join(OUT, name),
                            cv2.resize(fr, (SW, SH), interpolation=cv2.INTER_AREA))
                rows.append({"file": name, "state": target, "round": rnd})
                kept += 1
            print(f"  {target:8s} {len(frames)} 帧 → 通过 {kept}")

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)
    from collections import Counter
    print(f"\n总计 {len(rows)} 样本")
    print("状态:", dict(Counter(r["state"] for r in rows)))
    print("独立轮次:", len(set(r["round"] for r in rows)))


if __name__ == "__main__":
    main()
