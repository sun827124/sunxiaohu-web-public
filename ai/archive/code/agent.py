"""闭环自主 Agent —— 带状态推进与卡死检测。

【必须承认的边界】
单帧分类器不是完整策略：它只看当前画面，没有记忆。
「点对了坐标但界面没变」时，它会无限重复同一个动作（实测连续点了 9 次难度1）。
工程修法（本文件已实现）：
  1. 记录上一帧指纹，若点击后画面几乎没变 → 判定这次点击无效
  2. 无效则走备用动作表（同一界面备选下一个按钮）
  3. 连续无进展超过阈值 → 标记该状态为 dead，不再重试并报错

【安全】
- 置信度低于阈值不动作
- 坐标必须在画面内
- 绝不用 KEYCODE_BACK（会弹退出确认，点确定直接退到桌面 —— 已踩）

用法：
    python agent.py                # 观测
    python agent.py --live 12      # 自主执行，带卡死自愈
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

# 每个界面的备用动作（主动作无效时依次尝试）
FALLBACK = {
    "aimode":  [(2133, 1042), (1779, 1044), (280, 460)],   # 开始练习 / 人机入口 / 返回
    "battle":  [(980, 893), (2244, 1050), (274, 64)],      # 5v5 / 开始游戏 / 返回
    "lobby":   [(1176, 914), (1778, 1120), (490, 1120)],   # 对战 / 开始匹配 / 英雄
    "room":    [(1778, 1120), (2244, 1050), (274, 64)],    # 开始匹配 / 开始 / 返回
    "mode5v5": [(1779, 1044), (2244, 1050), (274, 64)],    # 人机 / 开始 / 返回
    "login":   [(2346, 1032), (2185, 162)],                # 开始游戏 / 关弹窗
}


def fingerprint(frame_bgr, size=(32, 72)) -> np.ndarray:
    """用于判断画面是否变化的粗指纹。"""
    g = cv2.cvtColor(frame_bgr, cv2.COLOR_BGR2GRAY)
    return cv2.resize(g, size, interpolation=cv2.INTER_AREA).astype(np.float32)


class Agent:
    def __init__(self, ckpt="policy.pt", conf_thresh=0.42,
                 change_thresh=3.0, max_stall=3):
        ck = torch.load(ckpt, map_location="cpu", weights_only=False)
        self.states = ck["states"]
        self.actions = ck["actions"]
        self.in_w = ck.get("in_w", IN_W)
        self.in_h = ck.get("in_h", IN_H)
        self.model = SmallPolicy(n_actions=len(self.states))
        self.model.load_state_dict(ck["sd"])
        self.model.eval()
        self.conf_thresh = conf_thresh
        self.change_thresh = change_thresh
        self.max_stall = max_stall

        self.prev_fp = None
        self.prev_state = None
        self.stall = 0
        self.fallback_idx: dict[str, int] = {}
        self.dead_states: set[str] = set()
        self.log: list[dict] = []

    def _tensor(self, frame_bgr):
        im = cv2.resize(frame_bgr, (self.in_w, self.in_h),
                        interpolation=cv2.INTER_AREA)
        x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        return torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)

    @torch.no_grad()
    def decide(self, frame_bgr):
        logits, xy = self.model(self._tensor(frame_bgr))
        probs = F.softmax(logits, 1)[0].numpy()
        idx = int(probs.argmax())
        state = self.states[idx]
        return {
            "state": state, "index": idx, "conf": float(probs[idx]),
            "action": self.actions[state][0],
            "tap": (int(xy[0, idx, 0].item() * b.W),
                    int(xy[0, idx, 1].item() * b.H)),
            "probs": {s: float(p) for s, p in zip(self.states, probs)},
        }

    def _changed(self, fp) -> bool:
        if self.prev_fp is None:
            return True
        d = float(np.abs(fp - self.prev_fp).mean())
        return d > self.change_thresh

    def step(self, live=False):
        frame = b.screencap()
        if float(frame.mean()) < 8:
            return {"ok": False, "reason": "黑屏/息屏"}

        fp = fingerprint(frame)
        d = self.decide(frame)
        d["ok"] = True
        d["executed"] = False
        d["changed"] = self._changed(fp)

        # 卡死检测：同一状态且画面没变化
        if live and not d["changed"] and d["state"] == self.prev_state:
            self.stall += 1
        else:
            self.stall = 0

        if live:
            if d["conf"] < self.conf_thresh:
                d["reason"] = f"置信度{d['conf']:.2f}<{self.conf_thresh}"
                self.prev_fp = fp
                return d

            if self.stall >= self.max_stall:
                # 主动作反复无效 → 换备用动作
                fb = FALLBACK.get(d["state"], [])
                k = self.fallback_idx.get(d["state"], 0)
                if k < len(fb):
                    d["tap"] = fb[k]
                    d["fallback"] = k
                    self.fallback_idx[d["state"]] = k + 1
                    self.stall = 0
                else:
                    self.dead_states.add(d["state"])
                    d["reason"] = f"{d['state']} 全部动作无效，标记 dead"
                    self.prev_fp = fp
                    return d

            tx, ty = d["tap"]
            if not (20 < tx < b.W - 20 and 20 < ty < b.H - 20):
                d["reason"] = f"坐标越界{tx},{ty}"
                self.prev_fp = fp
                return d

            b.tap(tx, ty)
            d["executed"] = True

        self.prev_fp = fp
        self.prev_state = d["state"]
        self.log.append(d)
        return d


if __name__ == "__main__":
    live = "--live" in sys.argv
    n = 1
    if live:
        i = sys.argv.index("--live")
        n = int(sys.argv[i + 1]) if len(sys.argv) > i + 1 else 6

    ag = Agent()
    print(f"模型 {len(ag.states)} 类: {ag.states}")
    print(f"模式 {'自主执行' if live else '观测'} × {n} 步\n")

    for k in range(n):
        r = ag.step(live=live)
        if not r["ok"]:
            print(f"[{k+1}] 停止: {r['reason']}")
            break
        flag = "✓" if r["executed"] else ("·" if "reason" not in r else "✗")
        fb = f" fb={r['fallback']}" if "fallback" in r else ""
        print(f"[{k+1}] {flag} {r['state']:8s} conf={r['conf']:.2f} "
              f"-> {r['action']}@{r['tap']}{fb}"
              + (f"  变化={'是' if r['changed'] else '否'}" if live else ""))
        if "reason" in r:
            print(f"      {r['reason']}")
        if live:
            time.sleep(3.2)

    if live and ag.dead_states:
        print(f"\n卡死状态: {ag.dead_states}")
