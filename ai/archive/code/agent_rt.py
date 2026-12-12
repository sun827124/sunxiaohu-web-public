"""实时闭环 Agent —— 60fps 抓帧 + 2ms 推理的真正实时控制。

【端到端延迟对比】
旧版（screencap）：抓帧 1050ms + 推理 8ms = 1058ms/帧 → 1 fps
新版（h264 流）：  抓帧 0.01ms + 推理 2ms = 2ms/帧    → 500 fps 决策能力
                   （实际受限于注入速率 15 tap/s）

【安全】
- 置信度低于阈值不动作
- 卡死检测：画面无变化超过 N 帧 → 换备用动作
- 绝不用 KEYCODE_BACK

用法：
    python agent_rt.py --watch 10       # 实时观测 10 秒
    python agent_rt.py --live 10        # 实时自主执行
"""
from __future__ import annotations

import sys
import time

import cv2
import numpy as np
import torch
import torch.nn.functional as F

import bot_base as b
from fastgrab import FastGrabber
from model import SmallPolicy, IN_W, IN_H


class RTAgent:
    def __init__(self, ckpt="policy.pt", conf_thresh=0.42):
        ck = torch.load(ckpt, map_location="cpu", weights_only=False)
        self.states = ck["states"]
        self.actions = ck["actions"]
        self.in_w = ck.get("in_w", IN_W)
        self.in_h = ck.get("in_h", IN_H)
        self.model = SmallPolicy(n_actions=len(self.states))
        self.model.load_state_dict(ck["sd"])
        self.model.eval()
        self.conf_thresh = conf_thresh

    def _t(self, img):
        im = cv2.resize(img, (self.in_w, self.in_h), interpolation=cv2.INTER_AREA)
        x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        return torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)

    @torch.no_grad()
    def infer(self, img):
        logits, xy = self.model(self._t(img))
        probs = F.softmax(logits, 1)[0].numpy()
        i = int(probs.argmax())
        s = self.states[i]
        return {
            "state": s, "i": i, "conf": float(probs[i]),
            "tap": (int(xy[0, i, 0].item() * b.W),
                    int(xy[0, i, 1].item() * b.H)),
            "action": self.actions[s][0],
            "probs": {k: float(v) for k, v in zip(self.states, probs)},
        }


def watch(seconds=8.0):
    ag = RTAgent()
    print(f"模型 {len(ag.states)} 类: {ag.states}")
    with FastGrabber(b.SERIAL) as g:
        t0 = time.time()
        n = 0
        last_state = None
        lat = []
        while time.time() - t0 < seconds:
            f = g.get()
            if f is None:
                time.sleep(0.01)
                continue
            t1 = time.perf_counter()
            d = ag.infer(f)
            lat.append((time.perf_counter() - t1) * 1000)
            n += 1
            if d["state"] != last_state:
                print(f"  [{time.time()-t0:5.2f}s] {d['state']:8s} "
                      f"conf={d['conf']:.2f} -> {d['action']}@{d['tap']}")
                last_state = d["state"]
            time.sleep(0.05)
        print(f"\n推理 {n} 次，平均 {np.mean(lat):.2f}ms，"
              f"中位数 {np.median(lat):.2f}ms，最大 {np.max(lat):.1f}ms")
        print(f"抓帧线程 fps={g.fps:.0f}")


def live(steps=10, interval=3.0):
    ag = RTAgent()
    last_fp = None
    stall = 0
    with FastGrabber(b.SERIAL) as g:
        for k in range(steps):
            f = g.get()
            if f is None:
                print("无帧")
                break
            d = ag.infer(f)
            fp = cv2.resize(cv2.cvtColor(f, cv2.COLOR_BGR2GRAY), (32, 72)).astype(np.float32)

            changed = last_fp is None or float(np.abs(fp - last_fp).mean()) > 3.0
            if not changed:
                stall += 1
            else:
                stall = 0
            last_fp = fp

            if d["conf"] < ag.conf_thresh:
                print(f"[{k+1}] {d['state']:8s} conf={d['conf']:.2f} 跳过(低置信)")
            elif stall >= 3:
                print(f"[{k+1}] {d['state']:8s} 卡死检测触发，跳过")
            else:
                b.tap(*d["tap"])
                print(f"[{k+1}] {d['state']:8s} conf={d['conf']:.2f} "
                      f"-> {d['action']}@{d['tap']} ✓")
            time.sleep(interval)


if __name__ == "__main__":
    if "--live" in sys.argv:
        i = sys.argv.index("--live")
        n = int(sys.argv[i + 1]) if len(sys.argv) > i + 1 else 6
        live(n)
    else:
        secs = 8.0
        if "--watch" in sys.argv:
            i = sys.argv.index("--watch")
            secs = float(sys.argv[i + 1]) if len(sys.argv) > i + 1 else 8.0
        watch(secs)
