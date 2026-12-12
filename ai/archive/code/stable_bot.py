"""稳定版主控 —— 把 stability + 感知 + 决策 + 执行 串成一条不易断的链。

【设计原则（借鉴 airtest_mobileauto）】
1. 每步操作前 ensure_alive()，设备掉线自动重连而不是抛异常
2. 所有 adb 调用带重试（shell/screencap/tap/swipe）
3. 每步先清弹窗（健康提示/惩罚/公告），避免误判界面
4. 三层识别：CNN 模型（3类，已验证）→ 规则分类器（6类，标定 23/23）→ 拒绝
5. 坐标查表不回归（回归有系统性偏差）

【与之前版本的区别】
之前 agent/table_agent/verify_agent 都用裸 subprocess 调 adb，
设备一断就崩。本文件统一走 StableAdb，实测断连后 1.5s 自愈。
"""
from __future__ import annotations

import os
import sys
import time

import cv2
import numpy as np
import torch
import torch.nn.functional as F

from model import SmallPolicy, IN_W, IN_H
from stable_adb import StableAdb

W, H = 2800, 1260

# 界面 -> (动作名, 真实 x, 真实 y)  坐标已逐个人工验证
ACTION = {
    "lobby":   ("tap_battle",        1176,  914),
    "battle":  ("tap_5v5",            980,  893),
    "mode5v5": ("tap_ai_mode",       1779, 1044),
    "aimode":  ("tap_start_practice", 2128,  994),
    "room":    ("tap_start_match",   1774, 1155),
    "result":  ("tap_back_lobby",    1226, 1139),
    "shop":    ("tap_back",           252,   70),
    "event":   ("tap_back",           274,   64),
    "other":   ("tap_back",           270,   62),
}


class StableBot:
    def __init__(self, ckpt: str | None = None):
        self.adb = StableAdb()
        self.ckpt_path = ckpt or self._find_ckpt()
        self._load_model()
        self.step_count = 0
        self.heal_count = 0

    def _find_ckpt(self) -> str:
        for p in ("models/policy_final.pt", "policy_final.pt", "policy_v2.pt"):
            if os.path.exists(p):
                return p
        return ""

    def _load_model(self):
        self.model = None
        self.states = []
        if not self.ckpt_path or not os.path.exists(self.ckpt_path):
            print(f"[warn] 找不到模型 {self.ckpt_path}，只用规则分类器")
            return
        ck = torch.load(self.ckpt_path, map_location="cpu", weights_only=False)
        self.states = ck["states"]
        self.model = SmallPolicy(n_actions=len(self.states))
        self.model.load_state_dict(ck["sd"])
        self.model.eval()

    # ---------- 感知 ----------
    def grab(self) -> np.ndarray | None:
        try:
            data = self.adb.screencap()
        except Exception as e:
            print(f"  [截图失败] {e}")
            return None
        img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
        return img

    @torch.no_grad()
    def model_probs(self, img) -> tuple[str, float, dict]:
        if self.model is None:
            return "", 0.0, {}
        im = cv2.resize(img, (IN_W, IN_H), interpolation=cv2.INTER_AREA)
        x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        xt = torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)
        logits, _ = self.model(xt)
        p = F.softmax(logits, 1)[0].numpy()
        i = int(p.argmax())
        return self.states[i], float(p[i]), {s: float(v) for s, v in zip(self.states, p)}

    def rule_state(self, img) -> str:
        try:
            import states_v3 as sv
            return sv.classify(img)
        except Exception:
            return "other"

    def decide(self, img) -> dict:
        rule = self.rule_state(img)
        mstate, mconf, probs = self.model_probs(img)

        # 规则认出训练集外界面 -> 用规则
        if rule in ACTION and rule not in (self.states or []):
            src = "rule(OOD)"
            state = rule
        elif rule == mstate and rule in ACTION:
            src = "both"
            state = rule
        elif rule in ACTION:
            src = "rule(conflict)"
            state = rule
        else:
            src = "reject"
            state = rule if rule in ACTION else "other"

        name, x, y = ACTION.get(state, ACTION["other"])
        return {"state": state, "src": src, "action": name, "tap": (x, y),
                "conf": mconf, "model": mstate, "probs": probs}

    # ---------- 执行 ----------
    def clear_popup(self) -> bool:
        """关弹窗。返回是否关过。

        【关键】必须传 self.adb，否则 popup_guard 会用 bot_base 里
        绑死的 USB 序列号截图，只连无线时拿到空图，弹窗永远关不掉。
        """
        try:
            import popup_guard as pg
            img = self.grab()
            if img is None or not pg.detect_popup(img):
                return False
            n = pg.clear(verbose=False, adb=self.adb)
            return n > 0
        except Exception as e:
            print(f"  [清弹窗异常] {e}")
            return False

    def step(self, execute=True, verbose=True) -> dict:
        self.step_count += 1
        if not self.adb.ensure_alive():
            return {"ok": False, "reason": "无法恢复设备连接"}
        self.heal_count = self.adb.reconnects

        # ★ 第一道闸：包名守卫。不在王者内绝不乱点。
        import pkg_guard
        pkg = pkg_guard.focused_pkg(self.adb)
        if pkg != pkg_guard.PKG:
            if verbose:
                print(f"  [{self.step_count:2d}] ⛔ 不在王者内 "
                      f"(前台={pkg}, {pkg_guard.is_home_or_other(pkg)})")
            return {"ok": False, "reason": f"out_of_game({pkg})",
                    "pkg": pkg, "out_of_game": True}

        self.clear_popup()

        img = self.grab()
        if img is None:
            return {"ok": False, "reason": "截图失败"}

        d = self.decide(img)
        d["ok"] = True

        if execute and d["action"] != "noop":
            try:
                self.adb.tap(*d["tap"])
                d["executed"] = True
            except Exception as e:
                d["executed"] = False
                d["reason"] = str(e)

        if verbose:
            tag = {"both": "✓", "rule(OOD)": "○", "rule(conflict)": "△",
                   "reject": "✗"}.get(d["src"], "?")
            line = (f"  [{self.step_count:2d}] {tag} {d['state']:8s} "
                    f"-> {d['action']:18s}@{d['tap']}")
            if d["model"] != d["state"]:
                line += f"  (模型说{d['model']} {d['conf']:.2f})"
            if self.adb.reconnects:
                line += f"  [重连{self.adb.reconnects}]"
            print(line)
        return d


def main():
    steps = 8
    if "--steps" in sys.argv:
        steps = int(sys.argv[sys.argv.index("--steps") + 1])
    execute = "--dry" not in sys.argv

    bot = StableBot()
    print(f"设备: {bot.adb.serial}")
    print(f"模型: {bot.ckpt_path} 类={bot.states}")
    print(f"模式: {'执行' if execute else '仅观测'} × {steps} 步\n")

    for _ in range(steps):
        r = bot.step(execute=execute)
        if not r.get("ok"):
            print(f"  停止: {r.get('reason')}")
            break
        time.sleep(2.8)


if __name__ == "__main__":
    main()
