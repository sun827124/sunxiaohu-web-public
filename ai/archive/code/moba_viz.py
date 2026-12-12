"""对局可视化渲染 —— 把环境状态画成图片，让训练过程看得见。

每帧画出：
  · 兵线（一维战场）
  · 双方英雄（血条 + 位置）
  · 双方小兵
  · 防御塔 / 水晶
  · 当前动作、累计奖励、比分

输出 PNG 序列，可拼成 GIF/MP4，也可直接看单帧。
"""
from __future__ import annotations

import os

import cv2
import numpy as np

from moba_env_v2 import (MOBAEnvV2, LANE_LEN, HERO_MAX_HP, TOWER_RANGE,
                         HERO_ATTACK_RANGE, SKILL_RANGE)

W, H = 900, 320
LANE_Y = 190          # 兵线 y 坐标
X0, X1 = 70, 830      # 兵线在画布上的左右边界


def lane2px(x: float) -> int:
    return int(X0 + (x / LANE_LEN) * (X1 - X0))


def draw(env: MOBAEnvV2, action: int | None = None,
         title: str = "", extra: str = "") -> np.ndarray:
    """把环境画成一帧图。"""
    img = np.full((H, W, 3), 24, np.uint8)

    # 背景渐变
    for y in range(H):
        img[y, :] = (24 + y // 12, 26 + y // 14, 34 + y // 10)

    # ---- 兵线 ----
    cv2.line(img, (X0, LANE_Y), (X1, LANE_Y), (70, 80, 95), 3)
    for i in range(0, 11):
        x = X0 + i * (X1 - X0) // 10
        cv2.line(img, (x, LANE_Y - 4), (x, LANE_Y + 4), (50, 58, 70), 1)

    # ---- 防御塔 ----
    for u, color in [(env.my_tower, (200, 160, 60)), (env.enemy_tower, (60, 60, 200))]:
        if u.alive:
            px = lane2px(u.x)
            cv2.rectangle(img, (px - 7, LANE_Y - 46), (px + 7, LANE_Y - 18),
                          color, -1)
            cv2.rectangle(img, (px - 9, LANE_Y - 20), (px + 9, LANE_Y - 16),
                          color, -1)
            # 塔血条
            hr = u.hp / u.max_hp
            cv2.rectangle(img, (px - 12, LANE_Y - 54), (px + 12, LANE_Y - 49),
                          (45, 45, 50), -1)
            cv2.rectangle(img, (px - 12, LANE_Y - 54),
                          (px - 12 + int(24 * hr), LANE_Y - 49), color, -1)

    # ---- 水晶 ----
    for u, color in [(env.my_crystal, (80, 210, 240)), (env.enemy_crystal, (240, 90, 220))]:
        if u.alive:
            px = lane2px(u.x)
            cv2.circle(img, (px, LANE_Y - 70), 10, color, -1)
            hr = u.hp / u.max_hp
            cv2.rectangle(img, (px - 12, LANE_Y - 84), (px + 12, LANE_Y - 80),
                          (45, 45, 50), -1)
            cv2.rectangle(img, (px - 12, LANE_Y - 84),
                          (px - 12 + int(24 * hr), LANE_Y - 80), color, -1)

    # ---- 小兵 ----
    for m in env.minions:
        if not m.alive:
            continue
        px = lane2px(m.x)
        c = (100, 200, 255) if m.team > 0 else (255, 130, 100)
        y = LANE_Y + 8 if m.team > 0 else LANE_Y - 14
        cv2.circle(img, (px, y), 4, c, -1)

    # ---- 英雄 ----
    def hero(u, color, name, up):
        px = lane2px(u.x)
        if not u.alive:
            cv2.putText(img, "X", (px - 6, LANE_Y - 30 if up else LANE_Y + 40),
                        cv2.FONT_HERSHEY_SIMPLEX, 0.8, (60, 60, 200), 2)
            return
        # 身体
        cy = LANE_Y - 34 if up else LANE_Y + 34
        cv2.circle(img, (px, cy), 11, color, -1)
        cv2.circle(img, (px, cy), 11, (255, 255, 255), 1)
        # 血条
        hr = max(0.0, u.hp / u.max_hp)
        bw = 56
        by = cy - 22 if up else cy + 14
        cv2.rectangle(img, (px - bw // 2, by), (px + bw // 2, by + 6), (40, 40, 45), -1)
        col = (70, 220, 90) if hr > 0.5 else ((60, 200, 230) if hr > 0.25 else (60, 60, 230))
        cv2.rectangle(img, (px - bw // 2, by),
                      (px - bw // 2 + int(bw * hr), by + 6), col, -1)
        cv2.putText(img, f"{name} {int(u.hp)}", (px - 30, by - 4 if up else by + 20),
                    cv2.FONT_HERSHEY_SIMPLEX, 0.36, (210, 215, 225), 1)

    hero(env.enemy_hero, (90, 90, 235), "ENEMY", True)
    hero(env.hero, (90, 220, 120), "ME", False)

    # ---- 范围指示 ----
    px = lane2px(env.hero.x)
    cv2.line(img, (lane2px(env.hero.x - HERO_ATTACK_RANGE / 2), LANE_Y + 60),
             (lane2px(env.hero.x + HERO_ATTACK_RANGE / 2), LANE_Y + 60), (90, 220, 120), 2)

    # ---- 顶部信息 ----
    cv2.putText(img, title or "MOBA Env", (14, 26),
                cv2.FONT_HERSHEY_SIMPLEX, 0.6, (230, 235, 240), 1)
    info = (f"t={env.t:5.1f}s  step={env.steps:3d}  "
            f"CS={env.cs:3d}  K={env.kills}  D={env.deaths}  "
            f"R={env.episode_reward:7.2f}")
    cv2.putText(img, info, (14, 50), cv2.FONT_HERSHEY_SIMPLEX, 0.46,
                (170, 200, 220), 1)

    if action is not None:
        an = env.ACTION_NAMES[action]
        cv2.putText(img, f"ACTION: {action} {an}", (14, 74),
                    cv2.FONT_HERSHEY_SIMPLEX, 0.52, (120, 240, 200), 1)

    # 距离
    d = abs(env.enemy_hero.x - env.hero.x)
    cv2.putText(img, f"dist={d:.1f}  atkCD={env.atk_cd:.1f} "
                     f"skillCD={env.skill_cd:.1f} recallCD={env.recall_cd:.1f}",
                (W - 330, 26), cv2.FONT_HERSHEY_SIMPLEX, 0.42, (150, 165, 185), 1)

    if extra:
        cv2.putText(img, extra, (14, H - 14), cv2.FONT_HERSHEY_SIMPLEX,
                    0.45, (200, 200, 120), 1)
    return img


def render_episode(policy_net, out_dir="viz_frames", max_frames=400,
                   seed=9999, greedy=True, tag="trained"):
    """渲染一整局，保存 PNG 序列。返回 (帧数, 结果字典)。"""
    import torch
    os.makedirs(out_dir, exist_ok=True)
    env = MOBAEnvV2(seed=seed)
    env.reset()
    n = 0
    while not env.done and n < max_frames:
        if policy_net is None:
            a = env.rng.randint(0, env.N_ACTIONS)
        else:
            with torch.no_grad():
                x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                logits, _ = policy_net(x)
                if greedy:
                    a = int(logits.argmax(1).item())
                else:
                    a = int(torch.distributions.Categorical(logits=logits).sample())
        frame = draw(env, a, title=f"{tag} (greedy)" if greedy else tag)
        cv2.imwrite(os.path.join(out_dir, f"{n:04d}.png"), frame)
        n += 1
        env.step(a)
    # 终局帧
    final = draw(env, None, title=f"{tag} FINAL")
    cv2.putText(final, f"WIN={env.win}", (W // 2 - 60, H // 2),
                cv2.FONT_HERSHEY_SIMPLEX, 1.2,
                (80, 240, 120) if env.win else (80, 80, 240), 3)
    cv2.imwrite(os.path.join(out_dir, f"{n:04d}_final.png"), final)
    return n + 1, env._info()


if __name__ == "__main__":
    print("=== 渲染随机策略一局 ===")
    n, info = render_episode(None, out_dir="viz_random", tag="RANDOM")
    print(f"  {n} 帧, 结果: {info}")
    print("\n=== 渲染当前训练策略一局 ===")
    import torch
    from train_moba import PPO
    try:
        ck = torch.load("moba_policy.pt", map_location="cpu", weights_only=False)
        ppo = PPO(obs_dim=14, n_actions=6)
        ppo.net.load_state_dict(ck["sd"])
        n2, info2 = render_episode(ppo.net, out_dir="viz_trained", tag="TRAINED")
        print(f"  {n2} 帧, 结果: {info2}")
    except Exception as e:
        print(f"  跳过（无已训练模型）: {e}")
