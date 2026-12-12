"""界面样本采集 v3 —— 强制状态验证，杜绝错标。

【v2 的 bug（已修）】
ensure_lobby() 只判断亮度区间 80-100，但结算页亮度 73.9 不在此区间，
于是它循环点了 5 次返回箭头后仍返回 False，而主流程没检查返回值就继续，
结果 94 张样本全是同一张结算页，被错标成 5 个界面，训练准确率掉到随机水平。

【v3 的修法】
1. 每个界面采集前，用规则分类器验证当前状态；不符就尝试导航过去
2. 只有验证通过的帧才写入标签
3. 采完记录实际状态分布，供人工核对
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

OUT = "ds_v3"
SW, SH = 160, 72
W, H = 2800, 1260
os.makedirs(OUT, exist_ok=True)


def verify_state(f: np.ndarray) -> str:
    """规则分类器（这些规则在上百次实测中验证过）。

    lobby   : 底部中央有金色「对战」三角按钮，画面较亮
    battle  : 竞技对抗页，5 张竖长卡片，顶部有「竞技对抗」标题
    mode5v5 : 王者峡谷页，底部有「开房间/人机/开始游戏」
    aimode  : 人机模式页，中央有多行难度列表
    room    : 组队页，左侧队伍格子 + 右侧好友列表
    result  : 结算页，顶部有大比分数字
    other   : 无法判定
    """
    m = float(f.mean())
    if m < 8:
        return "black"

    hsv = cv2.cvtColor(f, cv2.COLOR_BGR2HSV)

    # 结算页特征（最高优先级）：中下部有两列横向队伍行。
    # 实测结算页有「返回大厅」(蓝) + 「返回房间」(金) 两个按钮，
    # 且顶部中央有金/红大字。用「底部同时存在蓝色大按钮和金色大按钮」判定，
    # 比只看顶部金色更稳（顶部金色实测只有 6.87%）。
    bot_band = f[int(H * 0.86):int(H * 0.96), int(W * 0.25):int(W * 0.72)]
    if bot_band.size:
        hb = cv2.cvtColor(bot_band, cv2.COLOR_BGR2HSV)
        blue_big = float(cv2.inRange(hb, (95, 80, 120), (125, 255, 255)).mean())
        gold_big = float(cv2.inRange(hb, (10, 90, 130), (45, 255, 255)).mean())
        if blue_big > 6 and gold_big > 6:
            return "result"

    # 大厅特征：中央偏下有巨大的金色「对战/排位」三角按钮（y≈0.63-0.76）
    battle_btn = f[int(H * 0.63):int(H * 0.76), int(W * 0.30):int(W * 0.50)]
    gold_battle = 0
    if battle_btn.size:
        hbb = cv2.cvtColor(battle_btn, cv2.COLOR_BGR2HSV)
        gold_battle = int(cv2.inRange(hbb, (10, 90, 110), (40, 255, 255)).sum())

    # 底部金色主按钮（组队页的「开始匹配」等，y>0.85）
    bottom = f[int(H * 0.85):H, int(W * 0.25):int(W * 0.75)]
    gold_bottom = 0
    if bottom.size:
        hb = cv2.cvtColor(bottom, cv2.COLOR_BGR2HSV)
        gold_bottom = int(cv2.inRange(hb, (10, 90, 110), (40, 255, 255)).sum())

    # 中央金色（难度列表的选中行 / 主按钮）
    center = f[int(H * 0.25):int(H * 0.75), int(W * 0.30):int(W * 0.72)]
    center_edges = 0.0
    if center.size:
        center_edges = float((cv2.Canny(cv2.cvtColor(center, cv2.COLOR_BGR2GRAY),
                                        50, 150) > 0).mean())

    # 右侧好友列表（组队页）：右 25% 有大量小头像块
    right = f[int(H * 0.10):int(H * 0.95), int(W * 0.72):W]
    right_edges = 0.0
    if right.size:
        right_edges = float((cv2.Canny(cv2.cvtColor(right, cv2.COLOR_BGR2GRAY),
                                       50, 150) > 0).mean())

    # 5 张竖长卡片（battle 页）：中央区域有 5 个等宽竖直块
    mid = f[int(H * 0.15):int(H * 0.80), int(W * 0.12):int(W * 0.72)]
    mid_edges = 0.0
    if mid.size:
        mid_edges = float((cv2.Canny(cv2.cvtColor(mid, cv2.COLOR_BGR2GRAY),
                                     50, 150) > 0).mean())

    if right_edges > 0.075 and center_edges > 0.05:
        return "room"
    if gold_battle > 3000000:
        return "lobby"
    if mid_edges > 0.075 and gold_bottom < 40000:
        return "battle"
    if center_edges > 0.10:
        return "aimode"
    if gold_bottom > 20000:
        return "mode5v5"
    return "other"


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
    fr_list = []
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
                            fr_list.append(fr.to_ndarray(format="bgr24"))
                            nxt = now + 1.0 / fps
            except Exception:
                continue
    finally:
        try:
            p.terminate()
        except Exception:
            pass
    return fr_list


# 各状态的「离开」动作
LEAVE = {
    "lobby":   (1176, 914),
    "battle":  (980, 893),
    "mode5v5": (1779, 1044),
    "aimode":  (1344, 308),
    "room":    (1774, 1155),
}

TARGET = ["lobby", "battle", "mode5v5", "aimode", "room"]


def goto(target: str, max_try=6) -> bool:
    """导航到目标界面并验证。"""
    for attempt in range(max_try):
        f = b.screencap()
        st = verify_state(f)
        if st == target:
            return True
        print(f"    当前 {st}，目标 {target}（第 {attempt+1} 次）")
        # 结算页/未知 → 点返回
        if st in ("result", "other", "black"):
            b.tap(270, 62)
            time.sleep(2.0)
        elif st in LEAVE and st != target:
            # 顺着路径走
            path = {"lobby": ["lobby"],
                    "battle": ["lobby", "battle"],
                    "mode5v5": ["lobby", "battle", "mode5v5"],
                    "aimode": ["lobby", "battle", "mode5v5", "aimode"],
                    "room": ["lobby", "battle", "mode5v5", "aimode", "room"]}
            want = path.get(target, [])
            if st in want:
                b.tap(*LEAVE[st])
                time.sleep(3.5)
            else:
                b.tap(270, 62)
                time.sleep(2.0)
        else:
            b.tap(270, 62)
            time.sleep(2.0)
    return verify_state(b.screencap()) == target


def main():
    rows = []
    counts = {}
    for target in TARGET:
        print(f"=== 目标 {target} ===")
        if not goto(target):
            print(f"  ✗ 无法到达 {target}，跳过（不写入错标数据）")
            continue
        frames = burst(2.5, fps=8)
        kept = 0
        for i, fr in enumerate(frames):
            # ★ 关键：逐帧验证状态，不符的丢弃
            if verify_state(fr) != target:
                continue
            name = f"{target}_{kept:03d}.png"
            cv2.imwrite(os.path.join(OUT, name),
                        cv2.resize(fr, (SW, SH), interpolation=cv2.INTER_AREA))
            rows.append({"file": name, "state": target})
            kept += 1
        counts[target] = kept
        print(f"  采 {len(frames)} 帧 → 验证通过 {kept} 帧")
        b.screencap(os.path.join(OUT, f"_verify_{target}.png"))
        if target in LEAVE:
            b.tap(*LEAVE[target])
            time.sleep(3.5)

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)
    print(f"\n总计 {len(rows)} 帧")
    for k, v in counts.items():
        print(f"  {k:8s} {v}")


if __name__ == "__main__":
    main()
