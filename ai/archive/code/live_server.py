"""实时训练看板服务 —— 网页实时显示训练进度，可一键停止。

【接口】
  GET  /                 看板页面
  GET  /api/metrics      全部指标（JSON 数组）
  GET  /api/status       当前状态（阶段/最佳回报/速度）
  GET  /api/replay?w=best|random   某一权重打一局的回放
  POST /api/stop         停止训练（写 stop.flag）
  POST /api/start        重新开始训练

【为什么只用一个文件】
不依赖 flask，纯标准库 http.server，拷到哪里都能跑。
"""
from __future__ import annotations

import json
import os
import subprocess
import sys
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs

HERE = os.path.dirname(os.path.abspath(__file__))
METRICS = os.path.join(HERE, "live_metrics.jsonl")
STATUS = os.path.join(HERE, "live_status.json")
STOP_FLAG = os.path.join(HERE, "stop.flag")
BEST_CKPT = os.path.join(HERE, "live_best.pt")
TRAIN_SCRIPT = os.path.join(HERE, "live_train.py")

_train_proc: subprocess.Popen | None = None
_train_lock = threading.Lock()
_last_metric_mtime = [0.0]       # 用列表可变性保存上次检查结果

# 复用训练脚本里的复现逻辑
sys.path.insert(0, HERE)


def trainer_is_alive() -> bool:
    """判断训练是否在跑。

    【为什么不能只看 _train_proc】
    服务重启后 _train_proc 是 None，但训练进程可能仍在后台跑
    （实测：重启服务后 status 误报 trainer_alive=false，其实训练正常）。
    所以用「指标文件最近是否被写过」判断，50 秒内有更新即认为活着。
    """
    # 1) 本服务启动的训练进程
    if _train_proc is not None and _train_proc.poll() is None:
        return True
    # 2) 指标文件是否近期更新（覆盖训练先于服务启动的情况）
    try:
        if os.path.exists(METRICS):
            age = time.time() - os.path.getmtime(METRICS)
            if age < 50:
                return True
    except Exception:
        pass
    # 3) 状态文件是否近期更新
    try:
        if os.path.exists(STATUS):
            age = time.time() - os.path.getmtime(STATUS)
            if age < 50:
                return True
    except Exception:
        pass
    return False


def start_train():
    """后台启动训练进程（若未运行）。"""
    global _train_proc
    with _train_lock:
        if _train_proc is not None and _train_proc.poll() is None:
            return False, "训练已在运行"
        if os.path.exists(STOP_FLAG):
            os.remove(STOP_FLAG)
        py = sys.executable
        _train_proc = subprocess.Popen(
            [py, "-u", TRAIN_SCRIPT],
            cwd=HERE,
            stdout=open(os.path.join(HERE, "train_log.txt"), "a",
                        encoding="utf-8"),
            stderr=subprocess.STDOUT,
        )
        return True, f"已启动训练 (pid={_train_proc.pid})"


def stop_train():
    """请求停止训练。"""
    with open(STOP_FLAG, "w", encoding="utf-8") as f:
        f.write("stop")
    return True, "已发出停止请求"


def read_metrics(limit: int = 4000, max_points: int = 240) -> list:
    """读指标。超过 max_points 时做等距降采样，避免前端曲线越画越密。"""
    if not os.path.exists(METRICS):
        return []
    out = []
    try:
        with open(METRICS, encoding="utf-8") as f:
            lines = f.readlines()
        for ln in lines[-limit:]:
            ln = ln.strip()
            if not ln:
                continue
            try:
                out.append(json.loads(ln))
            except Exception:
                continue
    except Exception:
        pass

    # 等距降采样：保留首尾与趋势，点数固定
    n = len(out)
    if n > max_points:
        keep = [0]
        step = (n - 1) / (max_points - 1)
        for i in range(1, max_points - 1):
            keep.append(int(round(i * step)))
        keep.append(n - 1)
        # 去重保序
        seen = set()
        out = [out[i] for i in keep if not (i in seen or seen.add(i))]
    return out



LIVE_EP = os.path.join(HERE, "live_episode.json")


def read_live_episode() -> dict:
    """读实时对局播放器写的最新状态。"""
    if not os.path.exists(LIVE_EP):
        return {"ready": False, "reason": "播放器未启动（python live_watch.py）"}
    try:
        with open(LIVE_EP, encoding="utf-8") as f:
            d = json.load(f)
        d["ready"] = True
        # 数据新鲜度
        d["age_ms"] = int((time.time() - d.get("ts", 0)) * 1000)
        return d
    except Exception as e:
        return {"ready": False, "reason": f"读取失败: {e}"}

def read_status() -> dict:
    if os.path.exists(STATUS):
        try:
            with open(STATUS, encoding="utf-8") as f:
                return json.load(f)
        except Exception:
            pass
    return {"state": "unknown", "phase": "未知"}


def build_replay(which: str = "best") -> dict:
    """跑一局并返回回放数据。"""
    import torch
    from moba_env_v2 import MOBAEnvV2, LANE_LEN, HERO_MAX_HP
    from train_bc_ppo import Policy

    def snap(env, a, r):
        return {
            "t": round(env.t, 2), "n": env.steps, "a": int(a),
            "hx": round(env.hero.x, 2), "hhp": round(env.hero.hp, 1),
            "halive": bool(env.hero.alive),
            "ex": round(env.enemy_hero.x, 2),
            "ehp": round(env.enemy_hero.hp, 1),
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

    net = None
    if which == "best" and os.path.exists(BEST_CKPT):
        ck = torch.load(BEST_CKPT, map_location="cpu", weights_only=False)
        net = Policy(obs_dim=ck.get("obs_dim", 14),
                     n_actions=ck.get("n_actions", 6),
                     hidden=ck.get("hidden", 96))
        net.load_state_dict(ck["sd"])
        net.eval()

    env = MOBAEnvV2(seed=9999)
    env.reset()
    steps = []
    while not env.done and env.steps < 500:
        if net is None:
            a = int(env.rng.randint(0, env.N_ACTIONS))
        else:
            with torch.no_grad():
                x = torch.from_numpy(env.obs()).float().unsqueeze(0)
                lg, _ = net(x)
                a = int(lg.argmax(1).item())
        _, r, done, info = env.step(a)
        steps.append(snap(env, a, r))

    return {
        "meta": {"lane_len": LANE_LEN, "hero_max_hp": HERO_MAX_HP,
                 "n_actions": env.N_ACTIONS,
                 "action_names": env.ACTION_NAMES,
                 "action_names_cn": ["前进", "后退", "普攻", "放技能",
                                    "原地观察", "回城补给"]},
        "steps": steps,
        "result": {"win": env.win, "cs": env.cs, "kills": env.kills,
                   "deaths": env.deaths, "towers": env.towers,
                   "reward": round(env.episode_reward, 2),
                   "steps": env.steps},
    }


class Handler(BaseHTTPRequestHandler):
    def log_message(self, fmt, *args):
        pass  # 静音

    def _send(self, code, body: bytes, ctype="application/json"):
        self.send_response(code)
        self.send_header("Content-Type", ctype + "; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def _json(self, obj, code=200):
        self._send(code, json.dumps(obj, ensure_ascii=False).encode("utf-8"))

    def do_GET(self):
        u = urlparse(self.path)
        p = u.path
        if p in ("/", "/index.html"):
            fp = os.path.join(HERE, "live.html")
            if os.path.exists(fp):
                with open(fp, "rb") as f:
                    self._send(200, f.read(), "text/html")
            else:
                self._send(404, b"live.html not found", "text/plain")
        elif p == "/api/metrics":
            self._json(read_metrics())
        elif p == "/api/status":
            st = read_status()
            st["trainer_alive"] = trainer_is_alive()
            self._json(st)
        elif p == "/api/live":
            self._json(read_live_episode())
        elif p == "/api/replay":
            q = parse_qs(u.query)
            which = (q.get("w", ["best"])[0])
            try:
                self._json(build_replay(which))
            except Exception as e:
                self._json({"error": str(e)}, 500)
        elif p == "/favicon.ico":
            self._send(204, b"")
        else:
            self._send(404, b"not found", "text/plain")

    def do_POST(self):
        u = urlparse(self.path)
        if u.path == "/api/stop":
            ok, msg = stop_train()
            self._json({"ok": ok, "msg": msg})
        elif u.path == "/api/start":
            ok, msg = start_train()
            self._json({"ok": ok, "msg": msg})
        else:
            self._json({"error": "unknown"}, 404)


def main():
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8770
    print("=" * 66)
    print("MOBA 强化学习 · 实时训练看板")
    print("=" * 66)
    print(f"  看板地址: http://127.0.0.1:{port}")
    print(f"  训练脚本: {TRAIN_SCRIPT}")
    print(f"  停止方式: 网页点『停止训练』")
    print("=" * 66, flush=True)

    srv = ThreadingHTTPServer(("127.0.0.1", port), Handler)
    srv.serve_forever()


if __name__ == "__main__":
    main()
