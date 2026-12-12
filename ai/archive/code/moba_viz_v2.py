"""对局可视化 v2 —— 让人一眼看懂发生了什么。

【v1 的问题（看图后确认）】
· 小兵是 4px 小点，看不出双方兵线在哪、谁在打谁
· 没有攻击/技能的视觉反馈（打到了还是空放了？）
· 没有关键时刻标记（补兵、击杀、死亡、推塔）
· 布局散，信息密度低

【v2 改进】
1. 小兵画成小三角，双方颜色分明，带血量条
2. 攻击画红线，技能画大范围紫圈，命中/落空颜色不同
3. 右侧事件流水（最近 6 条：CS+1 / KILL / DEATH / TOWER）
4. 顶部进度条：我方水晶血 / 敌方水晶血
5. 攻击范围用扇形高亮
"""
from __future__ import annotations

import os
from collections import deque

import cv2
import numpy as np

from moba_env_v2 import (MOBAEnvV2, LANE_LEN, HERO_ATTACK_RANGE,
                         SKILL_RANGE, TOWER_RANGE)

W, H = 1160, 400
LANE_Y = 250
X0, X1 = 60, 780                 # 战场区
INFO_X = 820                     # 右侧信息面板
EVENT_H = 22


def lane2px(x: float) -> int:
    return int(X0 + (x / LANE_LEN) * (X1 - X0))


class Viz:
    """带事件流水的渲染器。"""

    def __init__(self):
        self.events: deque[tuple[str, tuple[int, int, int]]] = deque(maxlen=7)
        self.shot = None          # (from_x, to_x, kind, hit) 用于画攻击特效

    def add_event(self, text: str, kind: str = "info"):
        color = {
            "cs": (90, 240, 120),
            "kill": (60, 200, 255),
            "death": (80, 80, 240),
            "tower": (200, 180, 60),
            "win": (80, 255, 180),
            "info": (170, 180, 195),
        }.get(kind, (170, 180, 195))
        self.events.append((text, color))

    def draw(self, env: MOBAEnvV2, action=None, title="", extra="") -> np.ndarray:
        img = np.zeros((H, W, 3), np.uint8)
        # 背景
        img[:] = (26, 28, 34)
        cv2.rectangle(img, (0, 0), (W, 60), (32, 35, 42), -1)
        cv2.rectangle(img, (INFO_X - 14, 0), (INFO_X - 13, H), (55, 60, 70), 1)

        # ---- 顶部：双水晶血量 ----
        self._bar(img, 20, 14, 220, 12, env.my_crystal.hp / env.my_crystal.max_hp,
                  (80, 210, 240), "我方水晶")
        self._bar(img, W - 250, 14, 220, 12,
                  env.enemy_crystal.hp / env.enemy_crystal.max_hp,
                  (240, 90, 220), "敌方水晶")

        # ---- 兵线 ----
        cv2.line(img, (X0, LANE_Y), (X1, LANE_Y), (62, 70, 84), 2)
        for i in range(11):
            x = X0 + i * (X1 - X0) // 10
            cv2.line(img, (x, LANE_Y - 3), (x, LANE_Y + 3), (48, 54, 64), 1)

        # ---- 攻击范围（我方）----
        hx = lane2px(env.hero.x)
        r1 = int((HERO_ATTACK_RANGE / LANE_LEN) * (X1 - X0))
        r2 = int((SKILL_RANGE / LANE_LEN) * (X1 - X0))
        overlay = img.copy()
        cv2.ellipse(overlay, (hx, LANE_Y), (r2, r2 // 3), 0, 0, 360,
                    (60, 40, 70), -1)
        cv2.ellipse(overlay, (hx, LANE_Y), (r1, r1 // 3), 0, 0, 360,
                    (40, 70, 50), -1)
        cv2.addWeighted(overlay, 0.5, img, 0.5, 0, img)

        # ---- 防御塔 ----
        for u, col in [(env.my_tower, (70, 190, 225)),
                       (env.enemy_tower, (225, 80, 90))]:
            px = lane2px(u.x)
            if u.alive:
                cv2.rectangle(img, (px - 8, LANE_Y - 58), (px + 8, LANE_Y - 24),
                              col, -1)
                cv2.rectangle(img, (px - 11, LANE_Y - 26), (px + 11, LANE_Y - 20),
                              col, -1)
            else:
                cv2.line(img, (px - 8, LANE_Y - 56), (px + 8, LANE_Y - 26),
                         (70, 70, 70), 2)
                cv2.line(img, (px + 8, LANE_Y - 56), (px - 8, LANE_Y - 26),
                         (70, 70, 70), 2)
            self._small_bar(img, px, LANE_Y - 66, u.hp / u.max_hp, col)

        # ---- 水晶 ----
        for u, col in [(env.my_crystal, (110, 230, 250)),
                       (env.enemy_crystal, (250, 120, 230))]:
            px = lane2px(u.x)
            if u.alive:
                cv2.circle(img, (px, LANE_Y - 88), 11, col, -1)
                cv2.circle(img, (px, LANE_Y - 88), 15, col, 1)
            self._small_bar(img, px, LANE_Y - 108, u.hp / u.max_hp, col)

        # ---- 小兵（三角，带血条）----
        for m in env.minions:
            if not m.alive:
                continue
            px = lane2px(m.x)
            if m.team > 0:
                c = (120, 220, 255)
                cy = LANE_Y + 14
                pts = np.array([[px, cy - 7], [px - 6, cy + 5], [px + 6, cy + 5]])
            else:
                c = (255, 150, 110)
                cy = LANE_Y - 14
                pts = np.array([[px, cy + 7], [px - 6, cy - 5], [px + 6, cy - 5]])
            cv2.fillPoly(img, [pts], c)
            # 小兵血条
            hr = max(0.0, m.hp / m.max_hp)
            if hr < 0.999:
                bx = px - 7
                cv2.rectangle(img, (bx, cy - 12 if m.team > 0 else cy + 9),
                              (bx + int(14 * hr), cy - 10 if m.team > 0 else cy + 11),
                              (90, 220, 120), -1)

        # ---- 英雄 ----
        self._hero(img, env.hero, (110, 235, 140), "我方", up=False)
        self._hero(img, env.enemy_hero, (240, 110, 120), "敌方", up=True)

        # ---- 攻击/技能特效 ----
        if self.shot:
            fx, tx, kind, hit = self.shot
            p1, p2 = lane2px(fx), lane2px(tx)
            if kind == "attack":
                col = (90, 250, 120) if hit else (90, 90, 110)
                cv2.line(img, (p1, LANE_Y - 20), (p2, LANE_Y + 20), col, 2)
                cv2.circle(img, (p2, LANE_Y), 6, col, 1)
            else:
                col = (220, 120, 255) if hit else (90, 90, 110)
                cv2.circle(img, (p2, LANE_Y), 16, col, 2)
                cv2.line(img, (p1, LANE_Y), (p2, LANE_Y), col, 2)

        # ---- 顶部标题 ----
        cv2.putText(img, title, (14, 44), cv2.FONT_HERSHEY_SIMPLEX,
                    0.55, (225, 230, 240), 1)
        cv2.putText(img, f"t={env.t:5.1f}s  step={env.steps:3d}", (14, H - 12),
                    cv2.FONT_HERSHEY_SIMPLEX, 0.44, (150, 160, 175), 1)
        if action is not None:
            cv2.putText(img, f"动作: {env.ACTION_NAMES[action]}",
                        (250, H - 12), cv2.FONT_HERSHEY_SIMPLEX,
                        0.5, (120, 240, 200), 1)
        cv2.putText(img, f"累计奖励 {env.episode_reward:7.2f}",
                    (430, H - 12), cv2.FONT_HERSHEY_SIMPLEX,
                    0.5, (200, 200, 120), 1)

        # ---- 右侧信息面板 ----
        cv2.putText(img, "战况", (INFO_X, 26), cv2.FONT_HERSHEY_SIMPLEX,
                    0.55, (225, 230, 240), 1)
        stats = [("补兵 CS", env.cs, (90, 240, 120)),
                 ("击杀 K", env.kills, (60, 200, 255)),
                 ("死亡 D", env.deaths, (80, 80, 240)),
                 ("推塔 T", env.towers, (200, 180, 60))]
        y = 52
        for name, val, col in stats:
            cv2.putText(img, name, (INFO_X, y), cv2.FONT_HERSHEY_SIMPLEX,
                        0.44, (160, 170, 185), 1)
            cv2.putText(img, str(val), (INFO_X + 120, y), cv2.FONT_HERSHEY_SIMPLEX,
                        0.5, col, 1)
            y += 24

        # 冷却
        y += 6
        cv2.putText(img, "冷却", (INFO_X, y), cv2.FONT_HERSHEY_SIMPLEX,
                    0.44, (160, 170, 185), 1)
        y += 20
        for name, v, mx in [("普攻", env.atk_cd, 0.6),
                            ("技能", env.skill_cd, 6.0),
                            ("回城", env.recall_cd, 15.0)]:
            ready = v <= 1e-6
            col = (90, 240, 120) if ready else (120, 130, 150)
            cv2.putText(img, f"{name} {'✓' if ready else f'{v:.1f}s'}",
                        (INFO_X, y), cv2.FONT_HERSHEY_SIMPLEX, 0.4, col, 1)
            y += 18

        # 事件流水
        y += 8
        cv2.putText(img, "事件", (INFO_X, y), cv2.FONT_HERSHEY_SIMPLEX,
                    0.44, (160, 170, 185), 1)
        y += 18
        for text, col in list(self.events)[-6:]:
            cv2.putText(img, text, (INFO_X, y), cv2.FONT_HERSHEY_SIMPLEX,
                        0.38, col, 1)
            y += EVENT_H

        if extra:
            cv2.putText(img, extra, (X0, H - 34), cv2.FONT_HERSHEY_SIMPLEX,
                        0.42, (200, 200, 120), 1)
        return img

    # ---------- 小工具 ----------
    @staticmethod
    def _bar(img, x, y, w, h, ratio, col, label):
        cv2.rectangle(img, (x, y), (x + w, y + h), (45, 48, 55), -1)
        cv2.rectangle(img, (x, y), (x + int(w * max(0, ratio)), y + h), col, -1)
        cv2.putText(img, label, (x, y - 3), cv2.FONT_HERSHEY_SIMPLEX,
                    0.38, (150, 160, 175), 1)

    @staticmethod
    def _small_bar(img, cx, y, ratio, col):
        w = 26
        cv2.rectangle(img, (cx - w // 2, y), (cx + w // 2, y + 4), (45, 48, 55), -1)
        cv2.rectangle(img, (cx - w // 2, y),
                      (cx - w // 2 + int(w * max(0, ratio)), y + 4), col, -1)

    def _hero(self, img, u, col, name, up):
        px = lane2px(u.x)
        cy = LANE_Y - 34 if up else LANE_Y + 34
        if not u.alive:
            cv2.line(img, (px - 9, cy - 9), (px + 9, cy + 9), (200, 70, 70), 3)
            cv2.line(img, (px + 9, cy - 9), (px - 9, cy + 9), (200, 70, 70), 3)
            return
        cv2.circle(img, (px, cy), 13, col, -1)
        cv2.circle(img, (px, cy), 13, (250, 250, 250), 1)
        # 血条
        bw, by = 62, (cy - 26 if up else cy + 16)
        hr = max(0.0, u.hp / u.max_hp)
        cv2.rectangle(img, (px - bw // 2, by), (px + bw // 2, by + 7),
                      (42, 45, 52), -1)
        hc = (70, 225, 95) if hr > 0.5 else ((60, 205, 235) if hr > 0.25
                                            else (60, 60, 235))
        cv2.rectangle(img, (px - bw // 2, by),
                      (px - bw // 2 + int(bw * hr), by + 7), hc, -1)
        cv2.putText(img, f"{name} {int(u.hp)}",
                    (px - 34, by - 4 if up else by + 21),
                    cv2.FONT_HERSHEY_SIMPLEX, 0.38, (215, 220, 230), 1)


def render(policy_net, out_dir="viz_v2", max_frames=500, seed=9999,
           greedy=True, tag="policy", make_gif=True):
    """渲染整局 + 生成 GIF。"""
    import torch
    os.makedirs(out_dir, exist_ok=True)
    for f in os.listdir(out_dir):
        if f.endswith(".png"):
            os.remove(os.path.join(out_dir, f))

    env = MOBAEnvV2(seed=seed)
    env.reset()
    viz = Viz()
    frames = []
    prev_info = {"cs": 0, "kills": 0, "deaths": 0, "towers": 0}
    n = 0
    viz.add_event("对局开始", "info")

    while not env.done and n < max_frames:
        if policy_net is None:
            a = env.rng.randint(0, env.N_ACTIONS)
        else:
            with torch.no_grad():
                x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                logits, _ = policy_net(x)
                a = int(logits.argmax(1).item() if greedy
                        else torch.distributions.Categorical(logits=logits).sample())

        # 预判本次动作是否命中（用于画特效）
        if a in (2, 3):
            rng_ = HERO_ATTACK_RANGE if a == 2 else SKILL_RANGE
            tgt = env._nearest_enemy(env.hero.x, rng_)
            if tgt is not None:
                kind = "attack" if a == 2 else "skill"
                viz.shot = (env.hero.x, tgt.x, kind, True)
            else:
                kind = "attack" if a == 2 else "skill"
                viz.shot = (env.hero.x, env.hero.x + 8, kind, False)

        before = dict(env._info())
        img = viz.draw(env, a, title=f"{tag}  {'贪心策略' if greedy else '采样策略'}")
        cv2.imwrite(os.path.join(out_dir, f"{n:04d}.png"), img)
        frames.append(img)
        n += 1

        _, r, done, after = env.step(a)

        # 事件检测
        if after["cs"] > before["cs"]:
            viz.add_event(f"补兵 +1  (CS={after['cs']})", "cs")
        if after["kills"] > before["kills"]:
            viz.add_event(f"击杀敌方英雄！(K={after['kills']})", "kill")
        if after["deaths"] > before["deaths"]:
            viz.add_event(f"我方阵亡 (D={after['deaths']})", "death")
        if after.get("towers", 0) > before.get("towers", 0):
            viz.add_event("推掉防御塔！", "tower")
        viz.shot = None

    # 终局
    viz.add_event("胜利！" if env.win else ("失败" if env.win is False else "超时"),
                  "win" if env.win else "death")
    final = viz.draw(env, None, title=f"{tag}  结果")
    big = "VICTORY" if env.win else ("DEFEAT" if env.win is False else "TIMEOUT")
    col = (80, 250, 130) if env.win else (80, 80, 240)
    cv2.putText(final, big, (X0 + 200, LANE_Y - 130),
                cv2.FONT_HERSHEY_SIMPLEX, 1.6, col, 4)
    cv2.imwrite(os.path.join(out_dir, "final.png"), final)
    frames.append(final)

    # GIF
    gif_path = None
    if make_gif and frames:
        try:
            pil = [cv2.cvtColor(f, cv2.COLOR_BGR2RGB) for f in frames[::2]]
            from PIL import Image
            imgs = [Image.fromarray(p) for p in pil]
            gif_path = os.path.join(out_dir, "match.gif")
            imgs[0].save(gif_path, save_all=True, append_images=imgs[1:],
                         duration=90, loop=0, optimize=True)
        except Exception as e:
            print(f"  GIF 生成失败: {e}")

    return n + 1, env._info(), gif_path


if __name__ == "__main__":
    print("=== 渲染随机策略 ===")
    n, info, gif = render(None, out_dir="viz_v2_random", tag="随机策略")
    print(f"  {n} 帧  {info}  gif={gif}")
