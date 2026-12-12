"""训练 + 导出网页可视化数据。

输出两个文件给 dashboard 用：
  metrics.json   训练曲线（每轮的回报/胜率/补兵/死亡/损失）
  replay.json    对局回放（随机策略 vs 训练后策略，逐步状态，供网页 Canvas 播放）

导出格式要紧凑：回放每步只存变化量大的字段，减少文件体积。
"""
from __future__ import annotations

import json
import os
import time
from collections import deque

import numpy as np
import torch

from moba_env_v2 import MOBAEnvV2, LANE_LEN, HERO_MAX_HP
from train_moba import PPO, evaluate


def snapshot(env: MOBAEnvV2, action: int, reward: float) -> dict:
    """导出一步状态（网页 Canvas 渲染所需的最小字段）。"""
    return {
        "t": round(env.t, 2),
        "n": env.steps,
        "a": int(action),
        "r": round(reward, 3),
        # 英雄
        "hx": round(env.hero.x, 2),
        "hhp": round(env.hero.hp, 1),
        "halive": bool(env.hero.alive),
        "ex": round(env.enemy_hero.x, 2),
        "ehp": round(env.enemy_hero.hp, 1),
        "ealive": bool(env.enemy_hero.alive),
        # 小兵（x, team, hp）
        "m": [[round(u.x, 1), u.team, round(u.hp, 0)]
              for u in env.minions if u.alive][:24],
        # 塔与水晶体
        "mt": round(env.my_tower.hp, 0),
        "et": round(env.enemy_tower.hp, 0),
        "mc": round(env.my_crystal.hp, 0),
        "ec": round(env.enemy_crystal.hp, 0),
        # 统计
        "cs": env.cs,
        "k": env.kills,
        "d": env.deaths,
        "rsum": round(env.episode_reward, 2),
        # 冷却
        "acd": round(env.atk_cd, 2),
        "scd": round(env.skill_cd, 2),
        "rcd": round(env.recall_cd, 2),
    }


def record_episode(net, seed=9999, greedy=True, max_steps=500) -> dict:
    """跑一局并记录全过程。"""
    env = MOBAEnvV2(seed=seed)
    env.reset()
    steps = []
    while not env.done and env.steps < max_steps:
        if net is None:
            a = int(env.rng.randint(0, env.N_ACTIONS))
        else:
            with torch.no_grad():
                x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                logits, _ = net(x)
                a = int(logits.argmax(1).item() if greedy
                        else torch.distributions.Categorical(logits=logits).sample())
        _, r, done, info = env.step(a)
        steps.append(snapshot(env, a, r))
    return {
        "steps": steps,
        "result": {
            "win": env.win,
            "cs": env.cs, "kills": env.kills, "deaths": env.deaths,
            "towers": env.towers, "reward": round(env.episode_reward, 2),
            "steps": env.steps,
        },
    }


def train_and_export(iters=80, steps=2048, seed=0,
                     out_dir="viz_web", eval_every=5):
    os.makedirs(out_dir, exist_ok=True)
    env = MOBAEnvV2(seed=seed)
    eval_env = MOBAEnvV2(seed=9999)
    ppo = PPO(obs_dim=env.obs().shape[0], n_actions=env.N_ACTIONS, seed=seed)

    metrics = []
    obs = env.reset()
    cur_ret = 0.0
    ep_returns = deque(maxlen=30)
    t0 = time.time()

    # 基线
    base = evaluate(eval_env, None, episodes=20)
    metrics.append({
        "iter": -1, "phase": "随机策略基线",
        "train_return": None, "eval_return": round(base[0], 3),
        "win_rate": round(base[1], 3), "cs": round(base[2], 2),
        "deaths": round(base[3], 2), "loss": None,
        "elapsed": 0.0,
    })
    print(f"[基线] 随机策略 R={base[0]:.2f} 补兵={base[2]:.1f}", flush=True)

    for it in range(iters):
        roll = []
        for _ in range(steps):
            a, logp, v = ppo.act(obs)
            nobs, r, done, info = env.step(a)
            roll.append((obs, a, logp, r, v, float(done)))
            cur_ret += r
            obs = nobs
            if done:
                ep_returns.append(cur_ret)
                cur_ret = 0.0
                obs = env.reset()
        loss = ppo.update(roll)
        avg_ret = float(np.mean(ep_returns)) if ep_returns else 0.0

        rec = {"iter": it, "phase": "训练",
               "train_return": round(avg_ret, 3),
               "eval_return": None, "win_rate": None,
               "cs": None, "deaths": None,
               "loss": round(loss, 4),
               "elapsed": round(time.time() - t0, 2)}

        if it % eval_every == 0 or it == iters - 1:
            ev = evaluate(eval_env, ppo, episodes=20)
            rec.update({"eval_return": round(ev[0], 3),
                        "win_rate": round(ev[1], 3),
                        "cs": round(ev[2], 2),
                        "deaths": round(ev[3], 2)})
            print(f"[{it:3d}] 训练={avg_ret:7.2f} 评估={ev[0]:7.2f} "
                  f"胜率={ev[1]*100:4.0f}% 补兵={ev[2]:5.1f} "
                  f"死={ev[3]:3.1f} loss={loss:5.3f} {time.time()-t0:4.0f}s",
                  flush=True)
        else:
            print(f"[{it:3d}] 训练={avg_ret:7.2f} loss={loss:5.3f} "
                  f"{time.time()-t0:4.0f}s", flush=True)

        metrics.append(rec)

    # 导出回放：随机 vs 训练后
    print("\n导出回放...", flush=True)
    replay_random = record_episode(None, seed=9999)
    replay_trained = record_episode(ppo.net, seed=9999, greedy=True)
    replay_sample = record_episode(ppo.net, seed=9999, greedy=False)

    meta = {
        "lane_len": LANE_LEN, "hero_max_hp": HERO_MAX_HP,
        "n_actions": env.N_ACTIONS,
        "action_names": env.ACTION_NAMES,
        "action_names_cn": ["前进", "后退", "普攻", "放技能", "原地观察", "回城补给"],
        "generated": time.strftime("%Y-%m-%d %H:%M:%S"),
        "train_seconds": round(time.time() - t0, 1),
    }

    data = {"meta": meta, "metrics": metrics,
            "replay_random": replay_random,
            "replay_trained": replay_trained,
            "replay_sample": replay_sample}

    with open(os.path.join(out_dir, "data.json"), "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False)

    ppo.save("moba_policy.pt")
    sz = os.path.getsize(os.path.join(out_dir, "data.json")) / 1024
    print(f"\n导出完成: {out_dir}/data.json  ({sz:.0f} KB)")
    print(f"  随机策略: {replay_random['result']}")
    print(f"  训练策略: {replay_trained['result']}")
    return data


if __name__ == "__main__":
    import sys
    iters = int(sys.argv[1]) if len(sys.argv) > 1 else 80
    train_and_export(iters=iters)
