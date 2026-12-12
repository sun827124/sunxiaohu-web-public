"""持续训练服务 —— 一直训练直到手动停止，实时写指标给网页读。

【工作方式】
1. 启动后进入无限训练循环（while True），不设迭代上限
2. 每轮把指标追加写入 live_metrics.jsonl（网页轮询这个文件）
3. 定期存最优权重到 live_best.pt
4. 监听 stop 文件：一旦出现 stop.flag 就优雅退出

【为什么用文件而不是 WebSocket】
· 零依赖（不用装 flask/websocket）
· 训练进程与 Web 进程完全解耦，训练崩了网页照样能看
· 网页端用 fetch 轮询，1 秒一次，开销极小

【训练流程】
阶段 1（只跑一次）：行为克隆把策略拉到专家水平
阶段 2（无限循环）：PPO 微调，持续提升，每 N 轮评估一次
"""
from __future__ import annotations

import json
import os
import signal
import sys
import time
from collections import deque

import numpy as np
import torch

from moba_env_v2 import MOBAEnvV2, HERO_ATTACK_RANGE, SKILL_RANGE, TOWER_RANGE
from train_bc_ppo import (Policy, behavior_clone, collect_expert_data,
                          expert_action, evaluate, evaluate_fn,
                          PPOFinetune)

OUT_JSONL = "live_metrics.jsonl"
STATUS_JSON = "live_status.json"
BEST_CKPT = "live_best.pt"
STOP_FLAG = "stop.flag"

_running = True


def _on_sigint(sig, frame):
    global _running
    print("\n[收到中止信号] 正在保存并退出…", flush=True)
    _running = False


signal.signal(signal.SIGINT, _on_sigint)


def write_status(status: dict):
    tmp = STATUS_JSON + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(status, f, ensure_ascii=False)
    os.replace(tmp, STATUS_JSON)


def append_metric(rec: dict):
    with open(OUT_JSONL, "a", encoding="utf-8") as f:
        f.write(json.dumps(rec, ensure_ascii=False) + "\n")


def main():
    global _running

    # 清理上次运行
    for p in (OUT_JSONL, STOP_FLAG):
        if os.path.exists(p):
            os.remove(p)

    print("=" * 72)
    print("持续训练模式 —— 一直训练，直到你手动停止")
    print("停止方式：网页上点『停止训练』，或创建 stop.flag 文件，或 Ctrl+C")
    print("=" * 72, flush=True)

    t_start = time.time()
    write_status({"state": "starting", "phase": "初始化", "iter": 0,
                  "elapsed": 0})

    # ---------- 阶段 0：基线 ----------
    print("\n[阶段 0] 基线评估", flush=True)
    r_rand = evaluate(None)
    r_exp = evaluate_fn(expert_action)
    write_status({"state": "running", "phase": "基线评估", "iter": 0,
                  "random_R": r_rand["R"], "expert_R": r_exp["R"],
                  "elapsed": round(time.time() - t_start, 1)})
    append_metric({"iter": -3, "phase": "随机策略基线",
                   "eval_return": round(r_rand["R"], 3),
                   "cs": round(r_rand["cs"], 2),
                   "deaths": round(r_rand["deaths"], 2),
                   "train_return": None, "loss": None,
                   "elapsed": round(time.time() - t_start, 1)})
    append_metric({"iter": -1, "phase": "专家策略(上限)",
                   "eval_return": round(r_exp["R"], 3),
                   "cs": round(r_exp["cs"], 2),
                   "deaths": round(r_exp["deaths"], 2),
                   "train_return": None, "loss": None,
                   "elapsed": round(time.time() - t_start, 1)})
    print(f"  随机 R={r_rand['R']:.2f}   专家(上限) R={r_exp['R']:.2f}", flush=True)

    # ---------- 阶段 1：行为克隆（只做一次） ----------
    print("\n[阶段 1] 采集专家数据 + 行为克隆", flush=True)
    write_status({"state": "running", "phase": "行为克隆", "iter": 0,
                  "random_R": r_rand["R"], "expert_R": r_exp["R"],
                  "elapsed": round(time.time() - t_start, 1)})
    X, Y = collect_expert_data(n_episodes=400, seed=1)
    print(f"  采集 {len(X)} 条样本", flush=True)
    net = behavior_clone(X, Y, epochs=250, seed=1)
    r_bc = evaluate(net)
    append_metric({"iter": 0, "phase": "行为克隆完成",
                   "eval_return": round(r_bc["R"], 3),
                   "cs": round(r_bc["cs"], 2),
                   "deaths": round(r_bc["deaths"], 2),
                   "train_return": None, "loss": None,
                   "elapsed": round(time.time() - t_start, 1)})
    print(f"  克隆后 R={r_bc['R']:.2f} 补兵={r_bc['cs']:.1f}", flush=True)

    torch.save({"sd": net.state_dict(), "obs_dim": 14, "n_actions": 6,
                "hidden": 96}, BEST_CKPT)
    best_r = r_bc["R"]
    best_sd = {k: v.clone() for k, v in net.state_dict().items()}

    # ---------- 阶段 2：无限 PPO 微调 ----------
    print("\n[阶段 2] PPO 持续微调（无迭代上限）", flush=True)
    env = MOBAEnvV2(seed=0)
    ppo = PPOFinetune(net, lr=2e-4, ent=0.003)
    obs = env.reset()
    cur = 0.0
    eps = deque(maxlen=30)
    it = 0
    t1 = time.time()

    while _running:
        # 检查停止标志
        if os.path.exists(STOP_FLAG):
            print("\n[检测到 stop.flag] 停止训练", flush=True)
            break

        roll = []
        for _ in range(2048):
            a, lp, v = ppo.act(obs)
            nobs, r, done, info = env.step(a)
            roll.append((obs, a, lp, r, v, float(done)))
            cur += r
            obs = nobs
            if done:
                eps.append(cur)
                cur = 0.0
                obs = env.reset()
        loss = ppo.update(roll)
        avg = float(np.mean(eps)) if eps else 0.0
        it += 1

        rec = {"iter": it, "phase": "PPO微调",
               "train_return": round(avg, 3),
               "loss": round(loss, 4),
               "elapsed": round(time.time() - t_start, 1)}

        # 每 3 轮评估一次并写盘（保证网页刷新足够快）
        if it % 3 == 0:
            ev = evaluate(net, episodes=20)
            rec.update({"eval_return": round(ev["R"], 3),
                        "cs": round(ev["cs"], 2),
                        "deaths": round(ev["deaths"], 2),
                        "kills": round(ev["kills"], 2),
                        "win_rate": round(ev["win"], 3)})
            improved = ev["R"] > best_r
            if improved:
                best_r = ev["R"]
                best_sd = {k: v.clone() for k, v in net.state_dict().items()}
                torch.save({"sd": net.state_dict(), "obs_dim": 14,
                            "n_actions": 6, "hidden": 96}, BEST_CKPT)

            print(f"  [{it:3d}] 训练={avg:7.2f}  评估={ev['R']:7.2f}  "
                  f"补兵={ev['cs']:5.1f}  阵亡={ev['deaths']:4.1f}  "
                  f"最佳={best_r:7.2f}  loss={loss:5.3f}  "
                  f"{time.time()-t1:5.0f}s"
                  + ("  ★" if improved else ""), flush=True)

            write_status({
                "state": "running", "phase": "PPO微调",
                "iter": it, "best_return": round(best_r, 3),
                "eval_return": round(ev["R"], 3),
                "cs": round(ev["cs"], 2),
                "deaths": round(ev["deaths"], 2),
                "expert_R": round(r_exp["R"], 3),
                "random_R": round(r_rand["R"], 3),
                "elapsed": round(time.time() - t_start, 1),
                "speed": round(it / max(1, time.time() - t1), 2),
            })
        else:
            write_status({
                "state": "running", "phase": "PPO微调",
                "iter": it, "best_return": round(best_r, 3),
                "expert_R": round(r_exp["R"], 3),
                "random_R": round(r_rand["R"], 3),
                "elapsed": round(time.time() - t_start, 1),
                "speed": round(it / max(1, time.time() - t1), 2),
            })

        append_metric(rec)

    # ---------- 收尾 ----------
    net.load_state_dict(best_sd)
    net.eval()
    torch.save({"sd": net.state_dict(), "obs_dim": 14, "n_actions": 6,
                "hidden": 96}, "moba_policy_bc.pt")
    final = evaluate(net, episodes=30)
    write_status({
        "state": "stopped", "phase": "已停止", "iter": it,
        "best_return": round(best_r, 3),
        "final_return": round(final["R"], 3),
        "cs": round(final["cs"], 2),
        "deaths": round(final["deaths"], 2),
        "expert_R": round(r_exp["R"], 3),
        "random_R": round(r_rand["R"], 3),
        "elapsed": round(time.time() - t_start, 1),
    })
    append_metric({"iter": it + 1, "phase": "训练结束",
                   "eval_return": round(final["R"], 3),
                   "cs": round(final["cs"], 2),
                   "deaths": round(final["deaths"], 2),
                   "train_return": None, "loss": None,
                   "elapsed": round(time.time() - t_start, 1)})

    print("\n" + "=" * 72)
    print(f"训练结束：{it} 轮  用时 {time.time()-t_start:.0f}s")
    print(f"  最佳评估 R={best_r:.2f}   最终 R={final['R']:.2f}")
    print(f"  对照：随机 {r_rand['R']:.2f}   专家(上限) {r_exp['R']:.2f}")
    print("=" * 72, flush=True)


if __name__ == "__main__":
    main()
