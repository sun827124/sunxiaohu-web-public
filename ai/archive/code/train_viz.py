"""带日志的 PPO 训练 —— 每轮指标落盘，供可视化使用。

输出 metrics.jsonl（每行一个 JSON）：
  {"iter":0,"avg_return":-12.3,"win_rate":0.0,"cs":25.1,"deaths":1.2,
   "loss":0.42,"entropy":1.78,"elapsed":1.2,"episodes":20}

以及 checkpoint（每 20 轮存一次，供动画渲染用）。
"""
from __future__ import annotations

import json
import os
import time
from collections import deque

import numpy as np
import torch

from moba_env import MOBAEnv
from train_moba import PPO, evaluate


def rollout_batch(env, ppo, steps, obs, cur_ret, ep_returns):
    """采一批经验。返回 rollout / 新 obs / 新 cur_ret。"""
    roll = []
    ent_acc, ent_n = 0.0, 0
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
    return roll, obs, cur_ret


def main(iters=150, steps=2048, seed=0, log="metrics.jsonl",
         ckpt_dir="ckpt", eval_every=10):
    os.makedirs(ckpt_dir, exist_ok=True)
    env = MOBAEnv(seed=seed)
    eval_env = MOBAEnv(seed=9999)     # 固定评估环境，指标可比
    ppo = PPO(obs_dim=env.obs().shape[0], n_actions=env.N_ACTIONS, seed=seed)

    obs = env.reset()
    cur_ret = 0.0
    ep_returns = deque(maxlen=30)
    t0 = time.time()

    # 基线（随机策略）
    base = evaluate(eval_env, None, episodes=30)
    with open(log, "w", encoding="utf-8") as f:
        f.write(json.dumps({
            "iter": -1, "phase": "baseline_random",
            "avg_return": base[0], "win_rate": base[1],
            "cs": base[2], "deaths": base[3],
            "loss": None, "elapsed": 0.0, "episodes": 0,
        }, ensure_ascii=False) + "\n")
    print(f"[baseline] 随机策略: R={base[0]:.2f} 胜率={base[1]*100:.0f}% "
          f"补兵={base[2]:.1f} 死亡={base[3]:.1f}", flush=True)

    for it in range(iters):
        roll, obs, cur_ret = rollout_batch(
            env, ppo, steps, obs, cur_ret, ep_returns)
        loss = ppo.update(roll)

        # 熵（策略随机程度），判断是否过早收敛
        with torch.no_grad():
            x = torch.from_numpy(obs).float().unsqueeze(0)
            logits, _ = ppo.net(x)
            ent = float(torch.distributions.Categorical(
                logits=logits).entropy().item())

        avg_ret = float(np.mean(ep_returns)) if ep_returns else 0.0
        rec = {"iter": it, "phase": "train",
               "avg_return": round(avg_ret, 3),
               "win_rate": None, "cs": None, "deaths": None,
               "loss": round(loss, 4), "entropy": round(ent, 4),
               "elapsed": round(time.time() - t0, 2),
               "episodes": len(ep_returns)}

        # 定期做贪心评估（这才是真实水平，训练时带探索会偏低）
        if it % eval_every == 0 or it == iters - 1:
            ev = evaluate(eval_env, ppo, episodes=20)
            rec.update({"win_rate": round(ev[1], 4),
                        "cs": round(ev[2], 2), "deaths": round(ev[3], 2),
                        "eval_return": round(ev[0], 3)})
            print(f"[iter {it:3d}] 训练回报={avg_ret:8.2f}  "
                  f"评估回报={ev[0]:8.2f}  胜率={ev[1]*100:5.1f}%  "
                  f"补兵={ev[2]:5.1f}  死亡={ev[3]:4.1f}  "
                  f"loss={loss:6.3f}  {time.time()-t0:5.1f}s", flush=True)
            torch.save({"sd": ppo.net.state_dict()},
                       os.path.join(ckpt_dir, f"it{it:04d}.pt"))
        elif it % 5 == 0:
            print(f"[iter {it:3d}] 训练回报={avg_ret:8.2f}  "
                  f"loss={loss:6.3f}  {time.time()-t0:5.1f}s", flush=True)

        with open(log, "a", encoding="utf-8") as f:
            f.write(json.dumps(rec, ensure_ascii=False) + "\n")

    ppo.save("moba_policy.pt")
    torch.save({"sd": ppo.net.state_dict()}, os.path.join(ckpt_dir, "final.pt"))
    print(f"\n完成。日志={log}  checkpoints={ckpt_dir}/  用时={time.time()-t0:.0f}s",
          flush=True)


if __name__ == "__main__":
    import sys
    iters = int(sys.argv[1]) if len(sys.argv) > 1 else 150
    main(iters=iters)
