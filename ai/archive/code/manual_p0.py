"""P0 实测辅助：从「5v5 组队房间」开始匹配 → 自动点确认 → 直到进入对局。

为什么单独写：phone_server 的包名守卫在无线抖包时会超时返回 unknown，
导致 autopilot 误以为不在游戏而停住；本脚本直接以"画面是否对局 UI"为准，
并把手动确认窗口（20-25 秒）压到 0.7 秒轮询。

只做一件事：点画面里最大的金色按钮，直到检测到对局 UI 或超时。
"""
from __future__ import annotations

import subprocess
import sys
import time
import urllib.request

import cv2
import numpy as np

sys.path.insert(0, ".")
from oneclick import find_gold_anywhere

SERIAL = "192.168.1.124:5555"
BASE = (2800, 1260)
DEV = (2340, 1080)


def grab():
    try:
        d = urllib.request.urlopen("http://127.0.0.1:8771/api/frame",
                                   timeout=8).read()
        f = cv2.imdecode(np.frombuffer(d, np.uint8), cv2.IMREAD_COLOR)
        if f is not None:
            return f
    except Exception:
        pass
    p = subprocess.run(["adb", "-s", SERIAL, "exec-out", "screencap", "-p"],
                       capture_output=True, timeout=40)
    return cv2.imdecode(np.frombuffer(p.stdout, np.uint8), cv2.IMREAD_COLOR)


def tap_base(x, y):
    nx, ny = int(x / BASE[0] * DEV[0]), int(y / BASE[1] * DEV[1])
    subprocess.run(["adb", "-s", SERIAL, "shell", f"input tap {nx} {ny}"],
                   timeout=20)
    print(f"    -> tap ({nx},{ny})", flush=True)


def edge(roi):
    if roi.size == 0:
        return 0.0
    g = cv2.cvtColor(roi, cv2.COLOR_BGR2GRAY)
    return float((cv2.Canny(g, 50, 150) > 0).mean())


def in_game(big):
    h, w = big.shape[:2]
    joy = big[int(h * .72):int(h * .98), int(w * .03):int(w * .20)]
    sk = big[int(h * .70):int(h * .98), int(w * .78):int(w * .97)]
    return edge(joy) > 0.045 and edge(sk) > 0.045


def main(seconds=70):
    t0 = time.time()
    last_tap = 0.0
    rounds = 0
    while time.time() - t0 < seconds:
        f = grab()
        if f is None:
            time.sleep(1.0)
            continue
        big = cv2.resize(f, BASE, interpolation=cv2.INTER_LINEAR)
        if in_game(big):
            print(f"[{time.time()-t0:5.1f}s] ✓ 已进入对局", flush=True)
            return 0
        golds = find_gold_anywhere(big, min_area=8000)
        rounds += 1
        if golds and time.time() - last_tap > 2.5:
            a, gx, gy, w, hh = golds[0]
            print(f"[{time.time()-t0:5.1f}s] mean={float(big.mean()):.1f} "
                  f"gold=({gx/BASE[0]:.2f},{gy/BASE[1]:.2f}) area={a}",
                  flush=True)
            tap_base(gx, gy)
            last_tap = time.time()
        else:
            print(f"[{time.time()-t0:5.1f}s] mean={float(big.mean()):.1f} "
                  f"gold={len(golds)} 等待", flush=True)
        time.sleep(0.7)
    print("超时未确认进局", flush=True)
    return 1


if __name__ == "__main__":
    secs = float(sys.argv[1]) if len(sys.argv) > 1 else 70.0
    sys.exit(main(secs))