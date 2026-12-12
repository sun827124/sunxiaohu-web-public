"""对局可视化 v3 —— 中文正常显示 + 信息分层清晰。

【v2 的致命问题（看图确认）】
OpenCV 的 cv2.putText 不支持中文，所有中文渲染成 ????，完全看不懂。
修法：改用 PIL（Pillow）渲染文字，加载系统中文字体 msyh.ttc。

【v3 同时改进可读性】
1. 用地道的中文描述代替术语（"补兵"而不是 "CS"，"我方血量"而不是 HP）
2. 关键状态用颜色和图标强调（绿色=有利，红色=危险）
3. 右侧面板按"当前局面 / 战况 / 冷却 / 事件"四块分层
4. 底部加一行"局势判断"文字，直接说明现在该进攻还是撤退
"""
from __future__ import annotations

import os
from collections import deque

import cv2
import numpy as np
from PIL import Image, ImageDraw, ImageFont

from moba_env_v2 import (MOBAEnvV2, LANE_LEN, HERO_ATTACK_RANGE,
                         SKILL_RANGE, TOWER_RANGE)

W, H = 1200, 420
LANE_Y = 260
X0, X1 = 60, 800
INFO_X = 838

FONT_CANDIDATES = [
    (r"C:\Windows\Fonts\msyh.ttc", 0),
    (r"C:\Windows\Fonts\msyhbd.ttc", 0),
    (r"C:\Windows\Fonts\simhei.ttf", 0),
    (r"C:\Windows\Fonts\simsun.ttc", 0),
]
_font_cache: dict[int, ImageFont.FreeTypeFont] = {}


def get_font(size: int) -> ImageFont.FreeTypeFont:
    if size in _font_cache:
        return _font_cache[size]
    for path, idx in FONT_CANDIDATES:
        try:
            f = ImageFont.truetype(path, size, index=idx)
            _font_cache[size] = f
            return f
        except Exception:
            continue
    f = ImageFont.load_default()
    _font_cache[size] = f
    return f


def lane2px(x: float) -> int:
    return int(X0 + (x / LANE_LEN) * (X1 - X0))


class VizV3:
    def __init__(self):
        self.events: deque[tuple[str, tuple[int, int, int]]] = deque(maxlen=6)
        self.shot = None

    def add_event(self, text: str, kind: str = "info"):
        color = {"cs": (110, 250, 140), "kill": (90, 220, 255),
                 "death": (110, 110, 250), "tower": (230, 200, 90),
                 "win": (100, 255, 190), "info": (185, 195, 210)
                 }.get(kind, (185, 195, 210))
        self.events.append((text, color))

    def draw(self, env: MOBAEnvV2, action=None, title="", extra="") -> np.ndarray:
        # 先画图形（OpenCV，BGR）
        img = np.full((H, W, 3), 28, np.uint8)
        cv2.rectangle(img, (0, 0), (W, 66), (34, 37, 45), -1)
        cv2.rectangle(img, (0, H - 46), (W, H), (34, 37, 45), -1)
        cv2.line(img, (INFO_X - 16, 66), (INFO_X - 16, H - 46), (58, 63, 74), 1)
        cv2.line(img, (0, 66), (W, 66), (58, 63, 74), 1)
        cv2.line(img, (0, H - 46), (W, H - 46), (58, 63, 74), 1)

        # ---- 顶部双水晶总血条（胜负一目了然）----
        self._top_bar(img, 20, 20, 200, 12,
                      env.my_crystal.hp / env.my_crystal.max_hp, (80, 215, 240))
        self._top_bar(img, W - 220, 20, 200, 12,
                      env.enemy_crystal.hp / env.enemy_crystal.max_hp, (240, 100, 225))

        # ---- 战场 ----
        cv2.line(img, (X0, LANE_Y), (X1, LANE_Y), (66, 74, 88), 2)
        for i in range(11):
            x = X0 + i * (X1 - X0) // 10
            cv2.line(img, (x, LANE_Y - 3), (x, LANE_Y + 3), (50, 56, 66), 1)

        # 攻击/技能范围
        hx = lane2px(env.hero.x)
        r1 = int((HERO_ATTACK_RANGE / LANE_LEN) * (X1 - X0))
        r2 = int((SKILL_RANGE / LANE_LEN) * (X1 - X0))
        ov = img.copy()
        cv2.ellipse(ov, (hx, LANE_Y), (r2, r2 // 3), 0, 0, 360, (62, 42, 72), -1)
        cv2.ellipse(ov, (hx, LANE_Y), (r1, r1 // 3), 0, 0, 360, (42, 74, 52), -1)
        cv2.addWeighted(ov, 0.55, img, 0.45, 0, img)

        # 塔
        for u, col in [(env.my_tower, (74, 196, 230)), (env.enemy_tower, (230, 84, 94))]:
            px = lane2px(u.x)
            if u.alive:
                cv2.rectangle(img, (px - 8, LANE_Y - 58), (px + 8, LANE_Y - 24), col, -1)
                cv2.rectangle(img, (px - 11, LANE_Y - 26), (px + 11, LANE_Y - 20), col, -1)
            else:
                cv2.line(img, (px - 8, LANE_Y - 56), (px + 8, LANE_Y - 26), (72, 72, 72), 2)
                cv2.line(img, (px + 8, LANE_Y - 56), (px - 8, LANE_Y - 26), (72, 72, 72), 2)
            self._sbar(img, px, LANE_Y - 66, u.hp / u.max_hp, col)

        # 水晶
        for u, col in [(env.my_crystal, (120, 235, 252)), (env.enemy_crystal, (252, 126, 232))]:
            px = lane2px(u.x)
            if u.alive:
                cv2.circle(img, (px, LANE_Y - 90), 11, col, -1)
                cv2.circle(img, (px, LANE_Y - 90), 15, col, 1)
            self._sbar(img, px, LANE_Y - 110, u.hp / u.max_hp, col)

        # 小兵
        for m in env.minions:
            if not m.alive:
                continue
            px = lane2px(m.x)
            if m.team > 0:
                c, cy = (130, 225, 255), LANE_Y + 15
                pts = np.array([[px, cy - 7], [px - 6, cy + 5], [px + 6, cy + 5]])
            else:
                c, cy = (255, 155, 115), LANE_Y - 15
                pts = np.array([[px, cy + 7], [px - 6, cy - 5], [px + 6, cy - 5]])
            cv2.fillPoly(img, [pts], c)
            hr = max(0.0, m.hp / m.max_hp)
            if hr < 0.99:
                bx = px - 7
                yy = cy - 13 if m.team > 0 else cy + 9
                cv2.rectangle(img, (bx, yy), (bx + int(14 * hr), yy + 3),
                              (100, 230, 130), -1)

        # 英雄
        self._hero(img, env.hero, (115, 240, 145), False)
        self._hero(img, env.enemy_hero, (242, 115, 125), True)

        # 特效
        if self.shot:
            fx, tx, kind, hit = self.shot
            p1, p2 = lane2px(fx), lane2px(tx)
            if kind == "attack":
                col = (100, 255, 130) if hit else (95, 95, 115)
                cv2.line(img, (p1, LANE_Y - 22), (p2, LANE_Y + 22), col, 2)
                cv2.circle(img, (p2, LANE_Y), 7, col, 1)
            else:
                col = (230, 130, 255) if hit else (95, 95, 115)
                cv2.circle(img, (p2, LANE_Y), 17, col, 2)
                cv2.line(img, (p1, LANE_Y), (p2, LANE_Y), col, 2)

        # ---- 转 PIL 写中文 ----
        pil = Image.fromarray(cv2.cvtColor(img, cv2.COLOR_BGR2RGB))
        d = ImageDraw.Draw(pil)
        f_title = get_font(20)
        f_mid = get_font(15)
        f_small = get_font(13)

        def T(xy, s, size_font, fill):
            d.text(xy, s, font=size_font, fill=fill)

        # 顶部
        T((16, 10), title, f_title, (232, 236, 244))
        T((16, 38), f"时间 {env.t:5.1f}s    步数 {env.steps:3d}", f_small, (160, 170, 186))
        # 双水晶血条标签（放在各自血条上方，靠左/靠右对齐）
        T((20, 44), "我方水晶", f_small, (140, 200, 220))
        tw = d.textlength("敌方水晶", font=f_small)
        T((W - 20 - tw, 44), "敌方水晶", f_small, (220, 150, 215))

        # 底部（动作名转中文）
        ACT_CN = {"advance": "前进", "retreat": "后退", "attack": "普攻",
                  "skill": "放技能", "wait": "原地观察", "recall": "回城补给"}
        act_raw = env.ACTION_NAMES[action] if action is not None else None
        act_cn = ACT_CN.get(act_raw, "-") if act_raw else "结算中"
        T((16, H - 36), f"当前动作：{act_cn}", f_mid, (130, 245, 205))
        T((240, H - 36), f"本局累计奖励 {env.episode_reward:+.2f}", f_mid, (215, 205, 130))

        # 局势判断（让看图的人知道该干嘛）
        judge = self._judge(env)
        T((520, H - 36), f"局势：{judge}", f_mid, (200, 210, 225))

        # ---- 右侧面板 ----
        y = 12
        T((INFO_X, y), "战况", f_title, (228, 232, 240))
        y += 30
        rows = [("补兵", env.cs, (110, 250, 140)),
                ("击杀", env.kills, (90, 220, 255)),
                ("阵亡", env.deaths, (110, 110, 250)),
                ("推塔", env.towers, (230, 200, 90))]
        for name, val, col in rows:
            T((INFO_X, y), name, f_mid, (160, 170, 186))
            T((INFO_X + 60, y), str(val), f_mid, col)
            y += 24

        y += 8
        T((INFO_X, y), "技能状态", f_mid, (200, 208, 220))
        y += 24
        for name, v, mx in [("普攻", env.atk_cd, 0.6),
                            ("技能", env.skill_cd, 6.0),
                            ("回城", env.recall_cd, 15.0)]:
            ready = v <= 1e-6
            txt = f"{name}：就绪" if ready else f"{name}：{v:.1f}秒"
            T((INFO_X, y), txt, f_small, (110, 240, 140) if ready else (128, 138, 156))
            y += 20

        y += 8
        T((INFO_X, y), "事件记录", f_mid, (200, 208, 220))
        y += 22
        for text, col in list(self.events)[-5:]:
            T((INFO_X, y), text, f_small, col)
            y += 20

        return cv2.cvtColor(np.array(pil), cv2.COLOR_RGB2BGR)

    @staticmethod
    def _judge(env):
        """给看图的人一句人话：现在该做什么。"""
        h = env.hero
        hr = h.hp / h.max_hp
        en = env.enemy_hero
        d = abs(en.x - h.x)
        if hr < 0.3:
            return "血量危险，应撤退或回城"
        if env.enemy_tower.alive and abs(h.x - env.enemy_tower.x) < TOWER_RANGE + 4:
            return "在敌方塔下，注意塔伤"
        if d < HERO_ATTACK_RANGE and en.hp / en.max_hp < 0.5:
            return "敌方残血，可以上前击杀"
        if any(m.alive and m.team < 0 and abs(m.x - h.x) < HERO_ATTACK_RANGE
               for m in env.minions):
            return "敌兵在攻击范围内，补兵"
        return "向前推进，寻找机会"

    @staticmethod
    def _sbar(img, cx, y, ratio, col):
        w = 28
        cv2.rectangle(img, (cx - w // 2, y), (cx + w // 2, y + 4), (46, 50, 58), -1)
        cv2.rectangle(img, (cx - w // 2, y),
                      (cx - w // 2 + int(w * max(0, ratio)), y + 4), col, -1)

    @staticmethod
    def _top_bar(img, x, y, w, h, ratio, col):
        cv2.rectangle(img, (x, y), (x + w, y + h), (46, 50, 58), -1)
        cv2.rectangle(img, (x, y), (x + int(w * max(0, ratio)), y + h), col, -1)
        cv2.rectangle(img, (x, y), (x + w, y + h), (72, 78, 90), 1)

    def _hero(self, img, u, col, up):
        px = lane2px(u.x)
        cy = LANE_Y - 34 if up else LANE_Y + 34
        if not u.alive:
            cv2.line(img, (px - 9, cy - 9), (px + 9, cy + 9), (210, 75, 75), 3)
            cv2.line(img, (px + 9, cy - 9), (px - 9, cy + 9), (210, 75, 75), 3)
            return
        cv2.circle(img, (px, cy), 13, col, -1)
        cv2.circle(img, (px, cy), 13, (252, 252, 252), 1)
        bw = 64
        by = cy - 27 if up else cy + 17
        hr = max(0.0, u.hp / u.max_hp)
        cv2.rectangle(img, (px - bw // 2, by), (px + bw // 2, by + 7), (44, 48, 56), -1)
        hc = (75, 228, 98) if hr > 0.5 else ((65, 208, 238) if hr > 0.25 else (65, 65, 238))
        cv2.rectangle(img, (px - bw // 2, by),
                      (px - bw // 2 + int(bw * hr), by + 7), hc, -1)


def render(policy_net, out_dir="viz_v3", max_frames=500, seed=9999,
           greedy=True, tag="策略", make_gif=True, fps=12):
    import torch
    os.makedirs(out_dir, exist_ok=True)
    for f in os.listdir(out_dir):
        if f.endswith(".png"):
            os.remove(os.path.join(out_dir, f))

    env = MOBAEnvV2(seed=seed)
    env.reset()
    viz = VizV3()
    frames = []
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

        if a in (2, 3):
            rng_ = HERO_ATTACK_RANGE if a == 2 else SKILL_RANGE
            tgt = env._nearest_enemy(env.hero.x, rng_)
            kind = "attack" if a == 2 else "skill"
            viz.shot = (env.hero.x, tgt.x if tgt is not None else env.hero.x + 8,
                        kind, tgt is not None)

        before = dict(env._info())
        img = viz.draw(env, a, title=f"{tag}  （{'贪心' if greedy else '采样'}）")
        cv2.imwrite(os.path.join(out_dir, f"{n:04d}.png"), img)
        frames.append(img)
        n += 1

        _, r, done, after = env.step(a)
        if after["cs"] > before["cs"]:
            viz.add_event(f"补兵 +1（共 {after['cs']}）", "cs")
        if after["kills"] > before["kills"]:
            viz.add_event(f"击杀敌方英雄！（共 {after['kills']}）", "kill")
        if after["deaths"] > before["deaths"]:
            viz.add_event(f"我方阵亡（共 {after['deaths']}）", "death")
        if after.get("towers", 0) > before.get("towers", 0):
            viz.add_event("推掉敌方防御塔！", "tower")
        viz.shot = None

    viz.add_event("胜利！" if env.win else ("失败" if env.win is False else "时间到"),
                  "win" if env.win else "death")
    final = viz.draw(env, None, title=f"{tag}  本局结束")
    final_pil = Image.fromarray(cv2.cvtColor(final, cv2.COLOR_BGR2RGB))
    dd = ImageDraw.Draw(final_pil)
    txt = "胜  利" if env.win else ("失  败" if env.win is False else "时间到")
    col = (110, 255, 150) if env.win else (255, 110, 110)
    dd.text((X0 + 250, LANE_Y - 150), txt, font=get_font(52), fill=col)
    final = cv2.cvtColor(np.array(final_pil), cv2.COLOR_RGB2BGR)
    cv2.imwrite(os.path.join(out_dir, "final.png"), final)
    frames.append(final)

    gif_path = None
    if make_gif and frames:
        try:
            step = max(1, len(frames) // 160)   # 控制 GIF 体积
            sel = frames[::step]
            imgs = [Image.fromarray(cv2.cvtColor(f, cv2.COLOR_BGR2RGB)) for f in sel]
            gif_path = os.path.join(out_dir, "match.gif")
            imgs[0].save(gif_path, save_all=True, append_images=imgs[1:],
                         duration=int(1000 / fps), loop=0, optimize=True)
        except Exception as e:
            print(f"  GIF 失败: {e}")
    return n + 1, env._info(), gif_path


if __name__ == "__main__":
    print("=== 渲染随机策略 ===")
    n, info, gif = render(None, out_dir="viz_v3_random", tag="随机策略")
    print(f"  {n} 帧  {info}")
    print(f"  GIF: {gif}")
