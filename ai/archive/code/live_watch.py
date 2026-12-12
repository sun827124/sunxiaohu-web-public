"""实时对局播放器 —— 独立进程，持续跑最佳策略的对局并实时推流。

【为什么单独做一个进程】
之前"实时对局回放"是服务器每 60 秒重新跑一局存成 JSON，导致：
  · 60 秒才更新一次 → 看起来是静态的
  · 重跑一整局有延迟，用户拖进度条时数据是旧的
现在改成独立进程，每步（约 15fps）把最新状态原子写入 live_episode.json，
网页每 400ms 拉一次，就是真正的实时画面。

【不影响训练】
它只读取 live_best.pt（训练进程写的），不写训练状态，两者互不干扰。
权重更新了会自动重新加载（按 mtime 判断）。

【输出格式】live_episode.json
{
  "episode_id": 12,          # 第几局（每局 +1）
  "seq": 340,                # 本局第几步
  "done": false,             # 本局是否结束
  "ts": 1732690000.123,      # 写入时间戳
  "meta": {...},             # 常量（lane_len 等）
  "snap": {...},             # 当前状态
  "trail": [[x,hp,alive],...] # 我方hero最近轨迹（供画线）
}
"""
from __future__ import annotations

import json
import os
import random
import sys
import time

import numpy as np

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

BEST = os.path.join(HERE, "live_best.pt")
OUT = os.path.join(HERE, "live_episode.json")
STOP = os.path.join(HERE, "stop_watch.flag")

FPS = 15                 # 推流频率（步/秒）
EPISODE_PAUSE = 1.2      # 每局之间的停顿（秒）
TRAIL_LEN = 24           # 轨迹点数

_meta = None


def build_meta(env):
    from moba_env_v2 import LANE_LEN, HERO_MAX_HP
    return {
        "lane_len": LANE_LEN, "hero_max_hp": HERO_MAX_HP,
        "n_actions": env.N_ACTIONS,
        "action_names": env.ACTION_NAMES,
        "action_names_cn": ["前进", "后退", "普攻", "放技能",
                            "原地观察", "回城补给"],
    }


def snapshot(env, action: int) -> dict:
    return {
        "t": round(env.t, 2), "n": env.steps, "a": int(action),
        "hx": round(env.hero.x, 2), "hhp": round(env.hero.hp, 1),
        "halive": bool(env.hero.alive),
        "ex": round(env.enemy_hero.x, 2), "ehp": round(env.enemy_hero.hp, 1),
        "ealive": bool(env.enemy_hero.alive),
        "m": [[round(u.x, 1), u.team, round(u.hp, 0)]
              for u in env.minions if u.alive][:24],
        "mt": round(env.my_tower.hp, 0), "et": round(env.enemy_tower.hp, 0),
        "mc": round(env.my_crystal.hp, 0),
        "ec": round(env.enemy_crystal.hp, 0),
        "cs": env.cs, "k": env.kills, "d": env.deaths,
        "rsum": round(env.episode_reward, 2),
        "acd": round(env.atk_cd, 2), "scd": round(env.skill_cd, 2),
        "rcd": round(env.recall_cd, 2),
    }


def write_atomic(obj):
    tmp = OUT + ".tmp"
    try:
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump(obj, f, ensure_ascii=False, separators=(",", ":"))
        os.replace(tmp, OUT)
    except Exception as e:
        print(f"[warn] 写文件失败: {e}", flush=True)


def load_policy():
    """加载 live_best.pt（若不存在返回 None = 随机策略）。"""
    import torch
    from train_bc_ppo import Policy
    if not os.path.exists(BEST):
        return None, 0.0
    try:
        mtime = os.path.getmtime(BEST)
        ck = torch.load(BEST, map_location="cpu", weights_only=False)
        net = Policy(obs_dim=ck.get("obs_dim", 14),
                     n_actions=ck.get("n_actions", 6),
                     hidden=ck.get("hidden", 96))
        net.load_state_dict(ck["sd"])
        net.eval()
        return net, mtime
    except Exception as e:
        print(f"[warn] 加载权重失败（可能正在写入）: {e}", flush=True)
        return None, 0.0


def main():
    import torch
    from moba_env_v2 import MOBAEnvV2

    print("=" * 60, flush=True)
    print("实时对局播放器启动", flush=True)
    print(f"  权重: {BEST}", flush=True)
    print(f"  输出: {OUT}", flush=True)
    print(f"  频率: {FPS} fps", flush=True)
    print("=" * 60, flush=True)

    if os.path.exists(STOP):
        os.remove(STOP)

    net, net_mtime = load_policy()
    global _meta
    ep_id = 0
    check_counter = 0

    while True:
        if os.path.exists(STOP):
            print("[stop_watch.flag] 退出", flush=True)
            break

        env = MOBAEnvV2(seed=random.randint(1, 10**6))
        env.reset()
        if _meta is None:
            _meta = build_meta(env)

        ep_id += 1
        trail = []
        seq = 0

        while not env.done and seq < 600:
            if os.path.exists(STOP):
                break

            # 每 200 步检查一次权重是否更新
            check_counter += 1
            if check_counter % 200 == 0:
                try:
                    if os.path.exists(BEST) and os.path.getmtime(BEST) != net_mtime:
                        new_net, mt = load_policy()
                        if new_net is not None:
                            net, net_mtime = new_net, mt
                            print(f"  [权重已更新] 重新加载", flush=True)
                except Exception:
                    pass

            if net is None:
                a = int(env.rng.randint(0, env.N_ACTIONS))
            else:
                with torch.no_grad():
                    x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                    lg, _ = net(x)
                    a = int(lg.argmax(1).item())

            _, r, done, info = env.step(a)
            seq += 1
            trail.append([round(env.hero.x, 1), round(env.hero.hp, 0),
                          1 if env.hero.alive else 0])
            if len(trail) > TRAIL_LEN:
                trail.pop(0)

            write_atomic({
                "episode_id": ep_id,
                "seq": seq,
                "done": bool(done),
                "ts": time.time(),
                "policy": "best" if net is not None else "random",
                "meta": _meta,
                "snap": snapshot(env, a),
                "trail": trail,
                "result": ({"win": env.win, "cs": env.cs, "kills": env.kills,
                            "deaths": env.deaths,
                            "reward": round(env.episode_reward, 2)}
                           if done else None),
            })

            time.sleep(1.0 / FPS)

        # 一局结束，停顿后开新局
        time.sleep(EPISODE_PAUSE)


if __name__ == "__main__":
    main()
