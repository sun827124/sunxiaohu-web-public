"""诊断：为什么训练回报高、评估回报低？

用一个手写"专家策略"作为参照上限，看清问题出在哪：
  1. 专家策略能拿多少分？—— 知道这个环境的天花板
  2. RL 策略的贪心动作序列长什么样？—— 看它到底在干什么
  3. 采样 vs 贪心差多少？—— 判断价值函数是否可靠
"""
from __future__ import annotations

import numpy as np
import torch

from moba_env_v2 import (MOBAEnvV2, HERO_ATTACK_RANGE, SKILL_RANGE,
                         TOWER_RANGE, LANE_LEN)


def expert_action(env: MOBAEnvV2) -> int:
    """手写专家：优先补兵，血低撤退，能打就打，残血敌英雄就上。"""
    h, e = env.hero, env.enemy_hero
    hr = h.hp / h.max_hp
    er = e.hp / e.max_hp
    d_hero = abs(e.x - h.x)

    # 1) 血太少 → 回城（若无冷却）
    if hr < 0.28 and env.recall_cd <= 0:
        return 5

    # 2) 在敌塔范围内且没把握 → 退
    if env.enemy_tower.alive and abs(h.x - env.enemy_tower.x) < TOWER_RANGE + 2:
        if er > 0.45:
            return 1

    # 3) 敌方英雄残血且在技能射程 → 技能/普攻
    if er < 0.45 and d_hero <= SKILL_RANGE:
        return 3 if env.skill_cd <= 0 else 2

    # 4) 有敌兵在攻击范围内 → 普攻（补兵）
    targets = [m for m in env.minions
               if m.alive and m.team < 0 and abs(m.x - h.x) <= HERO_ATTACK_RANGE]
    if targets:
        if env.atk_cd <= 0:
            return 2
        return 4   # 等 CD

    # 5) 敌兵在技能范围且技能就绪 → 技能清兵
    sk = [m for m in env.minions
          if m.alive and m.team < 0 and abs(m.x - h.x) <= SKILL_RANGE]
    if sk and env.skill_cd <= 0:
        return 3

    # 6) 有血有蓝 → 上前找兵
    if hr > 0.45:
        return 0
    # 7) 血中等 → 后退等回血位置
    return 1


def run_policy(env, policy_fn, episodes=20, seed=9999):
    rs, cs, ds, wins, ks = [], [], [], 0, []
    for ep in range(episodes):
        env.reset()
        done = False
        tot = 0.0
        info = {"cs": 0, "deaths": 0, "win": None, "kills": 0}
        while not done:
            a = policy_fn(env)
            _, r, done, info = env.step(a)
            tot += r
        rs.append(tot)
        cs.append(info["cs"])
        ds.append(info["deaths"])
        ks.append(info["kills"])
        if info["win"]:
            wins += 1
    return (float(np.mean(rs)), wins / episodes, float(np.mean(cs)),
            float(np.mean(ds)), float(np.mean(ks)))


if __name__ == "__main__":
    env = MOBAEnvV2(seed=9999)

    print("=" * 66)
    print("环境天花板对照")
    print("=" * 66)

    r_rand = run_policy(env, lambda e: e.rng.randint(0, e.N_ACTIONS))
    print(f"随机策略 : R={r_rand[0]:7.2f} 胜率={r_rand[1]*100:4.0f}% "
          f"补兵={r_rand[2]:5.1f} 阵亡={r_rand[3]:4.1f} 击杀={r_rand[4]:4.1f}")

    r_exp = run_policy(env, expert_action)
    print(f"专家策略 : R={r_exp[0]:7.2f} 胜率={r_exp[1]*100:4.0f}% "
          f"补兵={r_exp[2]:5.1f} 阵亡={r_exp[3]:4.1f} 击杀={r_exp[4]:4.1f}")
    print(f"  → 这就是环境的天花板参考，RL 应当逼近 {r_exp[0]:.1f}")

    # 加载 RL 策略对比
    print("\n" + "=" * 66)
    print("RL 策略诊断")
    print("=" * 66)
    try:
        from train_moba import PPO
        ck = torch.load("moba_policy.pt", map_location="cpu", weights_only=False)
        ppo = PPO(obs_dim=14, n_actions=6)
        ppo.net.load_state_dict(ck["sd"])

        def rl_greedy(e):
            with torch.no_grad():
                x = torch.from_numpy(e.obs()).float().unsqueeze(0)
                lo, _ = ppo.net(x)
                return int(lo.argmax(1).item())

        def rl_sample(e):
            with torch.no_grad():
                x = torch.from_numpy(e.obs()).float().unsqueeze(0)
                lo, _ = ppo.net(x)
                return int(torch.distributions.Categorical(logits=lo).sample())

        g = run_policy(env, rl_greedy)
        s = run_policy(env, rl_sample)
        print(f"RL 贪心  : R={g[0]:7.2f} 胜率={g[1]*100:4.0f}% "
              f"补兵={g[2]:5.1f} 阵亡={g[3]:4.1f} 击杀={g[4]:4.1f}")
        print(f"RL 采样  : R={s[0]:7.2f} 胜率={s[1]*100:4.0f}% "
              f"补兵={s[2]:5.1f} 阵亡={s[3]:4.1f} 击杀={s[4]:4.1f}")

        # 动作分布
        from collections import Counter
        cnt = Counter()
        e = MOBAEnvV2(seed=7); e.reset()
        for _ in range(300):
            a = rl_greedy(e)
            cnt[e.ACTION_NAMES[a]] += 1
            _, _, d, _ = e.step(a)
            if d:
                e.reset()
        print(f"\nRL 贪心的动作分布(300 步): {dict(cnt)}")

        # 关键时刻：有兵可打时它做什么？
        print("\n关键测试：有敌兵在普攻范围内时，它会攻击吗？")
        e = MOBAEnvV2(seed=3); e.reset()
        e.hero.x = 50.0
        from moba_env_v2 import Unit, MINION_HP
        e.minions.append(Unit(50.5, MINION_HP, MINION_HP, -1, "minion"))
        a = rl_greedy(e)
        print(f"  敌兵就在 0.5 距离处，RL 选了: {e.ACTION_NAMES[a]}   "
              f"{'✓ 正确' if a == 2 else '✗ 应该选 attack'}")
        a2 = expert_action(e)
        print(f"  专家策略选: {e.ACTION_NAMES[a2]}")
    except Exception as ex:
        print(f"加载 RL 模型失败: {ex}")
