"""短录帧驱动 —— 2.4G/热点下避免 screenrecord 常驻阻塞 adb 命令。

【做法】每步只录 3-4 秒 → 解最后一帧 → 决策/点击 → 再录；
       录屏与控制命令不重叠，链路只承载一件事。
【新增】每步前 ensure_adb()：掉线自动 kill/start server + connect。
"""
from __future__ import annotations

import os
import subprocess
import sys
import time

import av
import cv2
import numpy as np

sys.path.insert(0, ".")
import autopilot
from real_stream import StableTouch

SERIAL = sys.argv[1] if len(sys.argv) > 1 else "192.168.137.210:38331"
STEPS = int(sys.argv[2]) if len(sys.argv) > 2 else 30
BITRATE = "1M"


def ensure_adb() -> None:
    try:
        p = subprocess.run(["adb", "-s", SERIAL, "shell", "echo ok"],
                           capture_output=True, timeout=8)
        if b"ok" in p.stdout:
            return
    except Exception:
        pass
    try:
        subprocess.run(["adb", "kill-server"], timeout=20)
        subprocess.run(["adb", "start-server"], timeout=30)
        subprocess.run(["adb", "connect", SERIAL], timeout=20)
        time.sleep(1.5)
    except Exception:
        pass


def grab(timeout=60):
    ensure_adb()
    try:
        subprocess.run(["adb", "-s", SERIAL, "shell",
                        "input keyevent KEYCODE_WAKEUP"],
                       capture_output=True, timeout=15)
    except Exception:
        pass
    p = subprocess.run(
        ["adb", "-s", SERIAL, "exec-out", "screenrecord",
         "--output-format=h264", f"--bit-rate={BITRATE}",
         f"--time-limit={os.environ.get('HOK_BURST_TL', '4')}",
         "--size=480x216", "-"],
        capture_output=True, timeout=timeout)
    data = p.stdout
    if len(data) < 100:
        return None
    codec = av.CodecContext.create("h264", "r")
    last = None
    try:
        for pkt in codec.parse(data):
            for fr in codec.decode(pkt):
                last = fr.to_ndarray(format="bgr24")
    except Exception:
        pass
    return last


def main() -> int:
    touch = StableTouch(SERIAL)
    pilot = autopilot.AutoPilot(touch, 2340, 1080)
    print(f"driver serial={SERIAL} click={pilot.allow_click} "
          f"pvp={pilot.allow_pvp} steps={STEPS}", flush=True)
    for i in range(STEPS):
        f = grab()
        if f is None:
            print(f"[{i:2d}] 无帧，等待", flush=True)
            time.sleep(1.0)
            continue
        r = pilot.step(f, in_game_pkg=True)
        print(f"[{i:2d}] {r['scene']:12s} {r['action'][:28]:28s} "
              f"tap={r['tap']} note={r.get('note','')}", flush=True)
        time.sleep(0.6)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())