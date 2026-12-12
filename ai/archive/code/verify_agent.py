"""真实闭环验证 —— 用训练好的 policy_final.pt 自主导航。

这是最终交付的核心验证：模型看屏幕 → 决策 → 点击 → 再看，
连续走完「大厅 → 对战 → 5v5 → 返回 → 大厅」的完整循环。

用法：
    python verify_agent.py         # 自主执行一圈
    python verify_agent.py --n 3   # 跑 3 圈
"""
from __future__ import annotations

import sys
import time

import cv2
import numpy as np
import torch
import torch.nn.functional as F

import bot_base as b
from model import SmallPolicy, IN_W, IN_H
import states_v3 as sv


class FinalAgent:
    def __init__(self, ckpt="policy_final.pt", conf_thresh=0.5):
        ck = torch.load(ckpt, map_location="cpu", weights_only=False)
        self.states = ck["states"]
        self.actions = ck["actions"]
        self.model = SmallPolicy(n_actions=len(self.states))
        self.model.load_state_dict(ck["sd"])
        self.model.eval()
        self.conf_thresh = conf_thresh

    def _t(self, img):
        im = cv2.resize(img, (IN_W, IN_H), interpolation=cv2.INTER_AREA)
        x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        return torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)

    @torch.no_grad()
    def decide(self, img):
        logits, xy = self.model(self._t(img))
        probs = F.softmax(logits, 1)[0].numpy()
        i = int(probs.argmax())
        s = self.states[i]
        return {
            "state": s, "conf": float(probs[i]),
            "action": self.actions[s][0],
            "tap": (int(xy[0, i, 0].item() * b.W),
                    int(xy[0, i, 1].item() * b.H)),
            "probs": {k: float(v) for k, v in zip(self.states, probs)},
        }


def main(n_cycles=1):
    ag = FinalAgent()
    print(f"模型类别: {ag.states}")
    print(f"动作表: {[(s, ag.actions[s][0]) for s in ag.states]}\n")

    total_steps = 0
    agree = 0
    for cyc in range(n_cycles):
        print(f"===== 第 {cyc+1} 圈 =====")
        for step in range(9):
            f = b.screencap(f"va_{cyc}_{step}.png")
            d = ag.decide(f)
            truth = sv.classify(f)      # 规则分类器作对照
            total_steps += 1
            match = "✓" if d["state"] == truth else "✗"
            agree += int(d["state"] == truth)
            print(f"  [{step+1}] 模型={d['state']:8s} conf={d['conf']:.2f} "
                  f"规则={truth:8s} {match}  -> {d['action']}@{d['tap']}")

            if d["conf"] < ag.conf_thresh:
                print(f"       置信度过低，改用规则分类器动作")
                tap = sv.LEAVE.get(truth, (270, 62))
            else:
                tap = d["tap"]

            b.tap(*tap)
            time.sleep(3.2)

    print(f"\n=== 统计 ===")
    print(f"  总步数 {total_steps}")
    print(f"  模型与规则分类器一致 {agree}/{total_steps} = {agree/total_steps:.1%}")


if __name__ == "__main__":
    n = 1
    if "--n" in sys.argv:
        i = sys.argv.index("--n")
        n = int(sys.argv[i + 1])
    main(n)
