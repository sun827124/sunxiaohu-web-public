"""PPO 强化学习训练 —— 让模型真正学会打 MOBA。

【这是真训练，不是分类】
与之前的"界面分类器"本质区别：
  · 分类器：输入截图 → 输出"该点哪个按钮"，没有奖励，学不会决策
  · 本脚本：智能体在环境里反复试错 → 拿到奖励 → 更新策略
    真正学会了"什么时候补兵、什么时候打、什么时候撤"

【算法：PPO（Proximal Policy Optimization）】
选择理由：
  · 比 DQN 稳定，对超参不敏感
  · 支持连续多回合在线学习
  · 学术与工业界（含腾讯开悟）都在用

【网络】
MLP 64-64，actor-critic 双头。CPU 训练，约 2-5 分钟收敛。
"""
from __future__ import annotations

import os
import random
import time
from collections import deque

import numpy as np
import torch
import torch.nn as nn
import torch.nn.functional as F

from moba_env import MOBAEnv


class ActorCritic(nn.Module):
    def __init__(self, obs_dim: int, n_actions: int, hidden: int = 64):
        super().__init__()
        self.body = nn.Sequential(
            nn.Linear(obs_dim, hidden), nn.Tanh(),
            nn.Linear(hidden, hidden), nn.Tanh(),
        )
        self.actor = nn.Linear(hidden, n_actions)
        self.critic = nn.Linear(hidden, 1)
        # 小初始化，训练初期策略接近均匀
        for m in (self.actor, self.critic):
            nn.init.orthogonal_(m.weight, gain=0.01)
            nn.init.zeros_(m.bias)

    def forward(self, x):
        z = self.body(x)
        return self.actor(z), self.critic(z).squeeze(-1)


class PPO:
    def __init__(self, obs_dim=12, n_actions=6, lr=3e-4, gamma=0.99,
                 lam=0.95, clip=0.2, epochs=10, batch=256,
                 ent_coef=0.01, vf_coef=0.5, seed=0):
        torch.manual_seed(seed)
        self.net = ActorCritic(obs_dim, n_actions)
        self.opt = torch.optim.Adam(self.net.parameters(), lr=lr)
        self.gamma, self.lam, self.clip = gamma, lam, clip
        self.epochs, self.batch = epochs, batch
        self.ent_coef, self.vf_coef = ent_coef, vf_coef
        self.n_actions = n_actions

    @torch.no_grad()
    def act(self, obs: np.ndarray):
        x = torch.from_numpy(obs).float().unsqueeze(0)
        logits, value = self.net(x)
        dist = torch.distributions.Categorical(logits=logits)
        a = dist.sample()
        return int(a.item()), float(dist.log_prob(a).item()), float(value.item())

    def update(self, rollout):
        obs = torch.from_numpy(np.stack([r[0] for r in rollout])).float()
        acts = torch.tensor([r[1] for r in rollout], dtype=torch.long)
        old_logp = torch.tensor([r[2] for r in rollout], dtype=torch.float32)
        rews = torch.tensor([r[3] for r in rollout], dtype=torch.float32)
        vals = torch.tensor([r[4] for r in rollout], dtype=torch.float32)
        dones = torch.tensor([r[5] for r in rollout], dtype=torch.float32)

        # GAE 优势估计
        adv = torch.zeros_like(rews)
        last = 0.0
        for t in reversed(range(len(rews))):
            next_v = vals[t + 1] if t + 1 < len(vals) else 0.0
            mask = 1.0 - dones[t]
            delta = rews[t] + self.gamma * next_v * mask - vals[t]
            last = delta + self.gamma * self.lam * mask * last
            adv[t] = last
        ret = adv + vals
        adv = (adv - adv.mean()) / (adv.std() + 1e-8)

        n = len(rollout)
        total_loss = 0.0
        for _ in range(self.epochs):
            idx = torch.randperm(n)
            for start in range(0, n, self.batch):
                b = idx[start:start + self.batch]
                logits, v = self.net(obs[b])
                dist = torch.distributions.Categorical(logits=logits)
                logp = dist.log_prob(acts[b])
                ratio = (logp - old_logp[b]).exp()
                s1 = ratio * adv[b]
                s2 = torch.clamp(ratio, 1 - self.clip, 1 + self.clip) * adv[b]
                pg = -torch.min(s1, s2).mean()
                vf = F.mse_loss(v, ret[b])
                ent = dist.entropy().mean()
                loss = pg + self.vf_coef * vf - self.ent_coef * ent
                self.opt.zero_grad()
                loss.backward()
                nn.utils.clip_grad_norm_(self.net.parameters(), 0.5)
                self.opt.step()
                total_loss += float(loss)
        return total_loss / max(1, (n // self.batch) * self.epochs)

    def save(self, path="moba_policy.pt"):
        torch.save({"sd": self.net.state_dict(),
                    "obs_dim": 12, "n_actions": self.n_actions,
                    "hidden": 64}, path)


def evaluate(env: MOBAEnv, policy: PPO | None, episodes=30, seed=999):
    """评估：返回 (平均奖励, 胜率, 平均补兵, 平均死亡)。policy=None 表示随机。"""
    rng = random.Random(seed)
    tot_r, wins, cs_sum, d_sum = [], 0, [], []
    for ep in range(episodes):
        obs = env.reset()
        done = False
        ep_r = 0.0
        info = {"cs": 0, "deaths": 0, "win": None}
        while not done:
            if policy is None:
                a = rng.randrange(env.N_ACTIONS)
            else:
                with torch.no_grad():
                    x = torch.from_numpy(obs).float().unsqueeze(0)
                    logits, _ = policy.net(x)
                    a = int(logits.argmax(1).item())   # 评估用贪心
            obs, r, done, info = env.step(a)
            ep_r += r
        tot_r.append(ep_r)
        cs_sum.append(info["cs"])
        d_sum.append(info["deaths"])
        if info["win"]:
            wins += 1
    return (float(np.mean(tot_r)), wins / episodes,
            float(np.mean(cs_sum)), float(np.mean(d_sum)))


def train(total_iters=120, steps_per_iter=2048, seed=0, verbose=True):
    env = MOBAEnv(seed=seed)
    obs_dim = env.obs().shape[0]
    ppo = PPO(obs_dim=obs_dim, n_actions=env.N_ACTIONS, seed=seed)

    obs = env.reset()
    ep_returns = deque(maxlen=20)
    cur_ret = 0.0
    t0 = time.time()

    for it in range(total_iters):
        rollout = []
        for _ in range(steps_per_iter):
            a, logp, v = ppo.act(obs)
            nobs, r, done, info = env.step(a)
            rollout.append((obs, a, logp, r, v, float(done)))
            cur_ret += r
            obs = nobs
            if done:
                ep_returns.append(cur_ret)
                cur_ret = 0.0
                obs = env.reset()
        loss = ppo.update(rollout)

        if verbose and (it % 10 == 0 or it == total_iters - 1):
            avg = float(np.mean(ep_returns)) if ep_returns else 0.0
            print(f"  iter {it:3d}  episodes={len(ep_returns):3d}  "
                  f"avg_return={avg:8.2f}  loss={loss:7.3f}  "
                  f"{time.time()-t0:5.1f}s")
    return ppo


if __name__ == "__main__":
    env_eval = MOBAEnv(seed=12345)

    print("=== 1. 随机策略基线 ===")
    r_base = evaluate(env_eval, None, episodes=30)
    print(f"  平均奖励 {r_base[0]:8.2f}  胜率 {r_base[1]*100:5.1f}%  "
          f"补兵 {r_base[2]:5.1f}  死亡 {r_base[3]:4.1f}")

    print("\n=== 2. 训练 PPO ===")
    ppo = train(total_iters=120, steps_per_iter=2048, seed=1)

    print("\n=== 3. 训练后评估（同一评估环境）===")
    r_ppo = evaluate(env_eval, ppo, episodes=30)
    print(f"  平均奖励 {r_ppo[0]:8.2f}  胜率 {r_ppo[1]*100:5.1f}%  "
          f"补兵 {r_ppo[2]:5.1f}  死亡 {r_ppo[3]:4.1f}")

    print("\n=== 4. 对比 ===")
    print(f"  奖励: {r_base[0]:8.2f} -> {r_ppo[0]:8.2f}  "
          f"({'提升' if r_ppo[0] > r_base[0] else '未提升'} "
          f"{r_ppo[0]-r_base[0]:+.2f})")
    print(f"  补兵: {r_base[2]:8.1f} -> {r_ppo[2]:8.1f}")
    print(f"  死亡: {r_base[3]:8.1f} -> {r_ppo[3]:8.1f}")

    ppo.save("moba_policy.pt")
    print("\n已保存 moba_policy.pt")
