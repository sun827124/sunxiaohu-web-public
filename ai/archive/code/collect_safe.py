"""多轮采集（安全版）—— 只在「大厅 ↔ 对战 ↔ 5v5」之间走，不碰匹配队列。

【为什么改路径】
原路径最后一步是「开始匹配」，会进入队列。多次进队列又不确认会累积惩罚
（实测已到 11 分钟）。而训练界面分类器只需要界面画面，根本不需要进队列。

【安全路径（纯浏览，零风险）】
  大厅 → 对战(5张卡片) → 5v5峡谷页 → 返回 → 返回 → 大厅 ...
  三个界面来回走，每轮都是独立访问（动画/推荐位/好友列表都在变）。

这样既拿到独立样本，又不会触发任何惩罚。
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

OUT = "ds_multi2"
SW, SH = 160, 72
ROUNDS = 6
os.makedirs(OUT, exist_ok=True)

BACK = (270, 62)          # 界面左上返回箭头
BATTLE = (1176, 914)      # 大厅「对战」
CARD_5V5 = (980, 893)     # 对战页 5v5 卡片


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


def record_state(target: str, rnd: int, rows: list) -> int:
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
    return kept


def ensure_state(target: str, max_try=6) -> bool:
    for _ in range(max_try):
        st = sv.classify(b.screencap())
        if st == target:
            return True
        # 安全导航：只用返回箭头和大厅对战按钮
        if st == "lobby" and target != "lobby":
            b.tap(*BATTLE)
        elif st == "battle" and target == "mode5v5":
            b.tap(*CARD_5V5)
        else:
            b.tap(*BACK)
        time.sleep(3.0)
    return sv.classify(b.screencap()) == target


def main():
    rows = []
    for rnd in range(ROUNDS):
        print(f"\n=== 第 {rnd+1}/{ROUNDS} 轮 ===")
        # 1) 回大厅
        if not ensure_state("lobby"):
            print("  ✗ 回不到大厅")
            continue
        record_state("lobby", rnd, rows)

        # 2) 对战页
        b.tap(*BATTLE)
        time.sleep(3.5)
        if ensure_state("battle"):
            record_state("battle", rnd, rows)
        else:
            print("  ✗ 到不了 battle")
            continue

        # 3) 5v5 峡谷页
        b.tap(*CARD_5V5)
        time.sleep(3.5)
        if ensure_state("mode5v5"):
            record_state("mode5v5", rnd, rows)
        else:
            print("  ✗ 到不了 mode5v5")

        # 4) 返回大厅（不清空，直接连按两次返回）
        b.tap(*BACK)
        time.sleep(3.0)
        b.tap(*BACK)
        time.sleep(3.0)

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)

    from collections import Counter
    print(f"\n总计 {len(rows)} 样本")
    print("状态:", dict(Counter(r["state"] for r in rows)))
    print("轮次:", len(set(r["round"] for r in rows)))


if __name__ == "__main__":
    main()
