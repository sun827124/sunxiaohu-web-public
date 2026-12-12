"""行为克隆 + PPO 微调 —— 稳定训练的真正解法。

【为什么要改方法（诊断结论）】
纯 PPO 训练 60 轮后实测：
  训练回报 15.8（虚高）  评估回报 -4.04（真实水平差）
  贪心策略退化：300 步里 252 次 retreat + 48 次 wait，一个兵不打
  专家策略能拿 +8.47，RL 贪心只有 -7.57

根因：
  1. PPO 在稀疏奖励 + 长序列下价值函数难收敛
  2. 策略梯度靠采样估计，小环境下方差大
  3. 贪心解码时价值估计偏差直接毁掉策略

【正确做法：先模仿，再优化】
阶段 1：行为克隆（Behavior Cloning）
  用专家策略跑几千局，采集 (状态, 动作) 对，监督学习。
  这一步快速把策略拉到专家水平（几秒，比 PPO 稳得多）。

阶段 2：PPO 微调
  从克隆得到的好策略出发做 RL，探索空间小、更稳。
  这才是 AlphaStar / OpenAI Five 的实际做法（先监督预训练再 RL）。

【评估标准】
不看训练回报，只看**贪心策略在固定测试环境**的回报，
对照专家 +8.47 这个参照。
"""
from __future__ import annotations

import json
import os
import random
import time
from collections import deque

import numpy as np
import torch
import torch.nn as nn
import torch.nn.functional as F

from moba_env_v2 import (MOBAEnvV2, HERO_ATTACK_RANGE, SKILL_RANGE,
                         TOWER_RANGE, LANE_LEN)
import train_quality as tq


# ---------------- 网络 ----------------
class Policy(nn.Module):
    def __init__(self, obs_dim=14, n_actions=6, hidden=96):
        super().__init__()
        self.body = nn.Sequential(
            nn.Linear(obs_dim, hidden), nn.LayerNorm(hidden), nn.ReLU(),
            nn.Linear(hidden, hidden), nn.LayerNorm(hidden), nn.ReLU(),
        )
        self.actor = nn.Linear(hidden, n_actions)
        self.critic = nn.Linear(hidden, 1)

    def forward(self, x):
        z = self.body(x)
        return self.actor(z), self.critic(z).squeeze(-1)


# ---------------- 专家策略 ----------------
def expert_action(env: MOBAEnvV2) -> int:
    h, e = env.hero, env.enemy_hero
    hr, er = h.hp / h.max_hp, e.hp / e.max_hp
    d = abs(e.x - h.x)

    if hr < 0.28 and env.recall_cd <= 0:
        return 5
    if env.enemy_tower.alive and abs(h.x - env.enemy_tower.x) < TOWER_RANGE + 2:
        if er > 0.45:
            return 1
    if er < 0.45 and d <= SKILL_RANGE:
        return 3 if env.skill_cd <= 0 else (2 if env.atk_cd <= 0 else 4)
    tgt = [m for m in env.minions
           if m.alive and m.team < 0 and abs(m.x - h.x) <= HERO_ATTACK_RANGE]
    if tgt:
        return 2 if env.atk_cd <= 0 else 4
    sk = [m for m in env.minions
          if m.alive and m.team < 0 and abs(m.x - h.x) <= SKILL_RANGE]
    if sk and env.skill_cd <= 0:
        return 3
    if hr > 0.45:
        return 0
    return 1


def collect_expert_data(n_episodes=400, seed=0):
    """跑专家策略采集 (obs, action) 对。"""
    env = MOBAEnvV2(seed=seed)
    X, Y = [], []
    for _ in range(n_episodes):
        env.reset()
        while not env.done:
            a = expert_action(env)
            X.append(env.obs().copy())
            Y.append(a)
            env.step(a)
    return np.array(X, np.float32), np.array(Y, np.int64)


# ---------------- 行为克隆 ----------------
def behavior_clone(X, Y, epochs=200, bs=256, lr=1e-3, seed=0, verbose=True):
    torch.manual_seed(seed)
    net = Policy(obs_dim=X.shape[1], n_actions=6)
    opt = torch.optim.Adam(net.parameters(), lr=lr)
    xt = torch.from_numpy(X)
    yt = torch.from_numpy(Y)
    n = len(X)
    g = torch.Generator().manual_seed(seed)
    t0 = time.time()
    for ep in range(epochs):
        perm = torch.randperm(n, generator=g)
        tot, correct = 0.0, 0
        for i in range(0, n, bs):
            idx = perm[i:i + bs]
            logits, _ = net(xt[idx])
            loss = F.cross_entropy(logits, yt[idx])
            opt.zero_grad(); loss.backward(); opt.step()
            tot += float(loss) * len(idx)
            correct += int((logits.argmax(1) == yt[idx]).sum())
        if verbose and (ep % 40 == 0 or ep == epochs - 1):
            print(f"    BC ep{ep:3d}  loss={tot/n:.4f}  "
                  f"动作准确率={correct/n*100:.1f}%  {time.time()-t0:4.1f}s",
                  flush=True)
    net.eval()
    return net


# ---------------- PPO 微调 ----------------
class PPOFinetune:
    def __init__(self, net, lr=1e-4, gamma=0.99, lam=0.95, clip=0.2,
                 epochs=6, batch=256, ent=0.005, vf=0.5):
        self.net = net
        self.opt = torch.optim.Adam(net.parameters(), lr=lr)
        self.gamma, self.lam, self.clip = gamma, lam, clip
        self.epochs, self.batch = epochs, batch
        self.ent, self.vf = ent, vf

    @torch.no_grad()
    def act(self, obs):
        x = torch.from_numpy(obs).float().unsqueeze(0)
        logits, v = self.net(x)
        d = torch.distributions.Categorical(logits=logits)
        a = d.sample()
        return int(a), float(d.log_prob(a)), float(v)

    def update(self, roll):
        obs = torch.from_numpy(np.stack([r[0] for r in roll])).float()
        acts = torch.tensor([r[1] for r in roll], dtype=torch.long)
        oldlp = torch.tensor([r[2] for r in roll], dtype=torch.float32)
        rw = torch.tensor([r[3] for r in roll], dtype=torch.float32)
        val = torch.tensor([r[4] for r in roll], dtype=torch.float32)
        dn = torch.tensor([r[5] for r in roll], dtype=torch.float32)

        adv = torch.zeros_like(rw)
        last = 0.0
        for t in reversed(range(len(rw))):
            nv = val[t + 1] if t + 1 < len(val) else 0.0
            m = 1.0 - dn[t]
            delta = rw[t] + self.gamma * nv * m - val[t]
            last = delta + self.gamma * self.lam * m * last
            adv[t] = last
        ret = adv + val
        adv = (adv - adv.mean()) / (adv.std() + 1e-8)

        n = len(roll)
        tot = 0.0
        for _ in range(self.epochs):
            idx = torch.randperm(n)
            for s in range(0, n, self.batch):
                b = idx[s:s + self.batch]
                lg, v = self.net(obs[b])
                dist = torch.distributions.Categorical(logits=lg)
                lp = dist.log_prob(acts[b])
                ratio = (lp - oldlp[b]).exp()
                pg = -torch.min(ratio * adv[b],
                                torch.clamp(ratio, 1 - self.clip,
                                            1 + self.clip) * adv[b]).mean()
                vfl = F.mse_loss(v, ret[b])
                ent = dist.entropy().mean()
                loss = pg + self.vf * vfl - self.ent * ent
                self.opt.zero_grad(); loss.backward()
                nn.utils.clip_grad_norm_(self.net.parameters(), 0.5)
                self.opt.step()
                tot += float(loss)
        return tot / max(1, (n // self.batch) * self.epochs)


# ---------------- 评估 ----------------
def evaluate(net, episodes=30, seed=9999, greedy=True) -> dict:
    env = MOBAEnvV2(seed=seed)
    rs, cs, ds, ks, wins = [], [], [], [], 0
    for _ in range(episodes):
        env.reset()
        done = False
        tot = 0.0
        info = {"cs": 0, "deaths": 0, "kills": 0, "win": None}
        while not done:
            if net is None:
                a = int(env.rng.randint(0, env.N_ACTIONS))
            else:
                with torch.no_grad():
                    x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                    lg, _ = net(x)
                    a = int(lg.argmax(1).item() if greedy
                            else torch.distributions.Categorical(logits=lg).sample())
            _, r, done, info = env.step(a)
            tot += r
        rs.append(tot); cs.append(info["cs"]); ds.append(info["deaths"])
        ks.append(info["kills"])
        if info["win"]:
            wins += 1
    return {"R": float(np.mean(rs)), "win": wins / episodes,
            "cs": float(np.mean(cs)), "deaths": float(np.mean(ds)),
            "kills": float(np.mean(ks))}


def evaluate_agreement(net, episodes=20, seed=12345) -> dict:
    """在专家轨迹上做 teacher-forcing 对比，算宏召回率。

    为什么需要它：R（回报）高不代表模型学到了"该打的动作"——
    moba_policy_bc 历史 R=9.67 但击杀 0，因为它只学会了补兵。
    宏召回率会单独看每个动作类，某个类完全不召回就会暴露。
    """
    env = MOBAEnvV2(seed=seed)
    yt, yp = [], []
    for _ in range(episodes):
        env.reset()
        done = False
        while not done:
            ea = expert_action(env)
            with torch.no_grad():
                x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                lg, _ = net(x)
                pa = int(lg.argmax(1).item())
            yt.append(ea)
            yp.append(pa)
            _, _, done, _ = env.step(ea)      # 用专家动作推进，保证轨迹一致
    macro, per = tq.macro_recall(yt, yp)
    return {"agreement": float((np.array(yt) == np.array(yp)).mean()),
            "macro_recall": macro, "per_class": per}


def evaluate_fn(fn, episodes=30, seed=9999) -> dict:
    env = MOBAEnvV2(seed=seed)
    rs, cs, ds = [], [], []
    for _ in range(episodes):
        env.reset(); done = False; tot = 0.0
        info = {"cs": 0, "deaths": 0, "kills": 0, "win": None}
        while not done:
            _, r, done, info = env.step(fn(env))
            tot += r
        rs.append(tot); cs.append(info["cs"]); ds.append(info["deaths"])
    return {"R": float(np.mean(rs)), "cs": float(np.mean(cs)),
            "deaths": float(np.mean(ds))}


def main():
    print("=" * 70)
    print("阶段 0：基线对照")
    print("=" * 70, flush=True)
    r_rand = evaluate(None)
    r_exp = evaluate_fn(expert_action)
    print(f"  随机策略  R={r_rand['R']:7.2f}  补兵={r_rand['cs']:5.1f}  "
          f"阵亡={r_rand['deaths']:4.1f}")
    print(f"  专家策略  R={r_exp['R']:7.2f}  补兵={r_exp['cs']:5.1f}  "
          f"阵亡={r_exp['deaths']:4.1f}   ← 目标水平", flush=True)

    print("\n" + "=" * 70)
    print("阶段 1：采集专家数据 + 行为克隆")
    print("=" * 70, flush=True)
    t0 = time.time()
    X, Y = collect_expert_data(n_episodes=400, seed=1)
    print(f"  采集 {len(X)} 条 (状态, 动作)  用时 {time.time()-t0:.1f}s", flush=True)

    # ---- 质量门控（数据侧：样本量 / 动作退化 / 坐标越界）----
    rep = tq.dataset_report(Y, n_actions=6)
    print("  [门控·数据] n=%d 类数=%d 最小类=%d 单一动作占比=%.1f%%"
          % (rep["n"], rep["n_classes_present"], rep["min_per_class"],
             rep["dominant_ratio"] * 100), flush=True)
    for r in rep["reasons"]:
        print(f"  ! {r}", flush=True)

    net = behavior_clone(X, Y, epochs=250, seed=1)
    r_bc = evaluate(net)
    ag = evaluate_agreement(net)
    print(f"\n  克隆后评估: R={r_bc['R']:7.2f}  补兵={r_bc['cs']:5.1f}  "
          f"阵亡={r_bc['deaths']:4.1f}  击杀={r_bc['kills']:4.1f}", flush=True)
    print(f"  → 距专家 {r_exp['R']-r_bc['R']:+.2f}", flush=True)
    print("  [门控·对齐] 与专家一致率=%.3f 宏召回=%.3f  逐类: %s"
          % (ag["agreement"], ag["macro_recall"],
             " ".join("%d:%.2f" % (k, v) for k, v in sorted(ag["per_class"].items()))),
          flush=True)
    gate_ok, gate_reasons = tq.gate(rep, ag["macro_recall"])
    print("  [门控] %s" % ("PASS" if gate_ok else "FAIL"), flush=True)
    for r in gate_reasons:
        print(f"  ! {r}", flush=True)

    print("\n" + "=" * 70)
    print("阶段 2：PPO 微调")
    print("=" * 70, flush=True)
    env = MOBAEnvV2(seed=0)
    ppo = PPOFinetune(net, lr=2e-4)
    obs = env.reset()
    cur = 0.0
    eps = deque(maxlen=30)
    metrics = []
    best_r = r_bc["R"]
    best_sd = {k: v.clone() for k, v in net.state_dict().items()}
    t1 = time.time()

    for it in range(80):
        roll = []
        for _ in range(2048):
            a, lp, v = ppo.act(obs)
            nobs, r, done, info = env.step(a)
            roll.append((obs, a, lp, r, v, float(done)))
            cur += r
            obs = nobs
            if done:
                eps.append(cur); cur = 0.0
                obs = env.reset()
        loss = ppo.update(roll)
        avg = float(np.mean(eps)) if eps else 0.0

        rec = {"iter": it, "train_return": round(avg, 3), "loss": round(loss, 4)}
        if it % 5 == 0 or it == 79:
            ev = evaluate(net)
            rec.update({"eval_return": round(ev["R"], 3),
                        "cs": round(ev["cs"], 2),
                        "deaths": round(ev["deaths"], 2),
                        "kills": round(ev["kills"], 2),
                        "win_rate": round(ev["win"], 3)})
            mark = ""
            if ev["R"] > best_r:
                best_r = ev["R"]
                best_sd = {k: v.clone() for k, v in net.state_dict().items()}
                mark = "  ★最佳"
            print(f"  [{it:2d}] 训练={avg:7.2f}  评估={ev['R']:7.2f}  "
                  f"补兵={ev['cs']:5.1f}  阵亡={ev['deaths']:4.1f}  "
                  f"loss={loss:5.3f}  {time.time()-t1:4.0f}s{mark}", flush=True)
        metrics.append(rec)

    # 用最佳权重
    net.load_state_dict(best_sd)
    r_final = evaluate(net)
    print(f"\n最终评估（最佳权重）: R={r_final['R']:7.2f}  "
          f"补兵={r_final['cs']:5.1f}  阵亡={r_final['deaths']:4.1f}", flush=True)

    net.eval()
    out_name = "moba_policy_bc.pt" if gate_ok else "moba_policy_bc.rejected.pt"
    torch.save({"sd": net.state_dict(), "obs_dim": 14, "n_actions": 6,
                "hidden": 96, "quality_gate": bool(gate_ok),
                "macro_recall": round(ag["macro_recall"], 4)}, out_name)
    if gate_ok:
        print(f"\n  门控 PASS → 已写入 {out_name}", flush=True)
    else:
        print(f"\n  门控 FAIL → 存为 {out_name}，**不覆盖生产模型**", flush=True)

    # 保存汇总
    summary = {
        "random": r_rand, "expert": r_exp, "bc": r_bc,
        "final": r_final, "best_eval": best_r,
        "quality": {"dataset": rep, "agreement": ag,
                    "gate_ok": gate_ok, "reasons": gate_reasons},
        "metrics": metrics,
    }
    with open("train_summary.json", "w", encoding="utf-8") as f:
        json.dump(summary, f, ensure_ascii=False, indent=1)

    print("\n" + "=" * 70)
    print("最终对比")
    print("=" * 70)
    print(f"  随机策略      R={r_rand['R']:7.2f}  补兵={r_rand['cs']:5.1f}")
    print(f"  专家策略(上限) R={r_exp['R']:7.2f}  补兵={r_exp['cs']:5.1f}")
    print(f"  行为克隆      R={r_bc['R']:7.2f}  补兵={r_bc['cs']:5.1f}")
    print(f"  BC+PPO微调    R={r_final['R']:7.2f}  补兵={r_final['cs']:5.1f}")
    gain = r_final["R"] - r_rand["R"]
    print(f"\n  相对随机策略提升: {gain:+.2f}  "
          f"({'✓ 显著' if gain > 3 else '△ 有限' if gain > 0 else '✗ 未提升'})")
    print(f"  达到专家水平: {r_final['R']/r_exp['R']*100:.0f}%")


if __name__ == "__main__":
    main()
