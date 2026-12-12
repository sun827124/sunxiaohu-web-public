#!/usr/bin/env python3
"""Scene helpers shared by battery_guard / ai_worker.

Two sources, cheapest first:
  1. last_scene(): last scene printed by burst_pilot into ai_worker_burst.log.
     No adb call, no capture; used for settlement detection.
  2. probe_scene(): one screencap + autopilot.guess_scene; used for the
     ">=80% resume only when in lobby" gate.
"""
from __future__ import annotations

import os
import re
import subprocess

HERE = os.path.dirname(os.path.abspath(__file__))
BURST_LOG = os.path.join(HERE, "logs", "ai_worker_burst.log")
_LINE = re.compile(r"^\s*\[\s*\d+\]\s+(\S+)")


def last_scene(path: str = BURST_LOG) -> str | None:
    """Return the last scene token written by burst_pilot, or None."""
    try:
        with open(path, "rb") as f:
            f.seek(0, os.SEEK_END)
            size = f.tell()
            f.seek(max(0, size - 8192))
            text = f.read().decode("utf-8", "replace")
    except Exception:
        return None
    for line in reversed(text.splitlines()):
        m = _LINE.match(line)
        if m:
            return m.group(1)
    return None


def probe_scene(serial: str) -> tuple[str | None, float]:
    """Capture one frame and classify it. Returns (scene, confidence)."""
    try:
        import cv2
        import numpy as np
    except Exception:
        return None, 0.0
    try:
        p = subprocess.run(
            ["adb", "-s", serial, "exec-out", "screencap", "-p"],
            capture_output=True, timeout=30)
        frame = cv2.imdecode(np.frombuffer(p.stdout or b"", np.uint8),
                             cv2.IMREAD_COLOR)
        if frame is None:
            return None, 0.0
        big = cv2.resize(frame, (2800, 1260))
        import autopilot
        return autopilot.guess_scene(big)
    except Exception:
        return None, 0.0