#!/usr/bin/env python3
"""Termux-side scene probe via local adb (127.0.0.1:5555) + Pillow.

No root needed: adbd TCP gives shell UID, which can screencap/dumpsys/
force-stop.  Only three outcomes are used by the phone agent:
  result  -> settlement page (bottom-center gold "返回大厅")
  lobby   -> lobby / menu (bottom-left gold button)
  unknown -> anything else / not in game

The gold-button geometry mirrors autopilot.guess_scene() on the PC, but is
deliberately conservative: the agent only kills the game on "result".
"""
from __future__ import annotations

import io
import json
import os
import shutil
import subprocess
import sys

from PIL import Image

SERIAL = os.environ.get("HOK_ADB_SERIAL", "127.0.0.1:5555")
GAME = "com.tencent.tmgp.sgame"
ADB = shutil.which("adb") or "/data/data/com.termux/files/usr/bin/adb"


def adb(args: list[str], timeout: int = 20):
    return subprocess.run([ADB, "-s", SERIAL] + args,
                          capture_output=True, timeout=timeout)


def ready() -> bool:
    try:
        r = adb(["get-state"], timeout=8)
        return r.stdout.decode("utf-8", "replace").strip() == "device"
    except Exception:
        return False


def foreground() -> bool:
    try:
        r = adb(["shell", "dumpsys window | grep mCurrentFocus"], timeout=12)
        return GAME in r.stdout.decode("utf-8", "replace")
    except Exception:
        return False


def grab() -> Image.Image | None:
    try:
        r = adb(["exec-out", "screencap", "-p"], timeout=30)
        if not r.stdout:
            return None
        return Image.open(io.BytesIO(r.stdout)).convert("RGB")
    except Exception:
        return None


def classify(im: Image.Image) -> tuple[str, int, float, float]:
    w, h = im.size
    px = im.load()
    step = max(2, w // 360)
    pts: list[tuple[int, int]] = []
    for y in range(int(h * 0.78), h, step):
        for x in range(0, w, step):
            r, g, b = px[x, y]
            if r > 150 and g > 110 and b < 110 and r > g + 10:
                pts.append((x, y))
    n = len(pts)
    if n < 20:
        return "unknown", n, 0.0, 0.0
    cx = sum(p[0] for p in pts) / n / w
    cy = sum(p[1] for p in pts) / n / h
    if cy > 0.86 and 0.28 < cx < 0.60:
        return "result", n, cx, cy
    if cy > 0.65 and cx < 0.62:
        return "lobby", n, cx, cy
    return "unknown", n, cx, cy


def probe() -> dict:
    if not ready():
        return {"scene": "adb_off", "n": 0, "cx": 0.0, "cy": 0.0}
    if not foreground():
        return {"scene": "not_game", "n": 0, "cx": 0.0, "cy": 0.0}
    im = grab()
    if im is None:
        return {"scene": "no_frame", "n": 0, "cx": 0.0, "cy": 0.0}
    sc, n, cx, cy = classify(im)
    return {"scene": sc, "n": n, "cx": round(cx, 3), "cy": round(cy, 3)}


def force_stop() -> bool:
    try:
        adb(["shell", "am force-stop", GAME], timeout=15)
        return True
    except Exception:
        return False


def main() -> int:
    if "--force-stop" in sys.argv[1:]:
        print("force_stop", force_stop())
        return 0
    print(json.dumps(probe(), ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())