#!/usr/bin/env python3
"""Phone-side battery agent for Termux (NO root required).

What it does (reliable):
  - read /sys/class/power_supply/battery/{capacity,status}
  - write /sdcard/hok/battery_state.json for the PC battery_guard:
        {"level":18,"status":2,"state":"low","ts":...}
    state = low (<20) / high (>=80) / ok
  - keep the file fresh even when the PC is offline, so the PC knows the
    real level when it comes back.

What it cannot do without root:
  - screencap another app / read dumpsys  -> no exact scene recognition
  - force-stop the game                   -> no guaranteed close
  Best-effort fallback (enabled by default):
  - after HOK_LOW_HOME_DELAY seconds at low, send the HOME intent so the
    phone returns to the desktop and can charge.  This is a timer, NOT a
    settlement-page detector.  Set HOK_PHONE_HOME_ON_LOW=0 to disable.

Env:
  HOK_LOW=20  HOK_HIGH=80  HOK_PHONE_INTERVAL=30
  HOK_PHONE_HOME_ON_LOW=1  HOK_LOW_HOME_DELAY=1500
  HOK_PHONE_STATE_DIR=/sdcard/hok
"""
from __future__ import annotations

import json
import os
import subprocess
import sys
import time
from datetime import datetime

CAP = "/sys/class/power_supply/battery/capacity"
STAT = "/sys/class/power_supply/battery/status"
# The root shell guard already writes this every 30s and Termux can read it.
SRC = os.environ.get("HOK_PHONE_SOURCE", "/sdcard/hok/battery_state.json")
STATE_DIR = os.environ.get("HOK_PHONE_STATE_DIR") or os.path.expanduser("~/hok")
STATE = os.path.join(STATE_DIR, "battery_state.json")
LOG = os.path.join(STATE_DIR, "phone_agent.log")

LOW = int(os.environ.get("HOK_LOW", "20"))
HIGH = int(os.environ.get("HOK_HIGH", "80"))
INTERVAL = int(os.environ.get("HOK_PHONE_INTERVAL", "30"))
HOME_ON_LOW = os.environ.get("HOK_PHONE_HOME_ON_LOW", "1") == "1"
HOME_DELAY = int(os.environ.get("HOK_LOW_HOME_DELAY", "1500"))
AM = "/system/bin/am"

try:
    import termux_scene as ts
except Exception:
    ts = None


def log(msg: str) -> None:
    line = f"[{datetime.now():%Y-%m-%d %H:%M:%S}] {msg}"
    print(line, flush=True)
    try:
        if os.path.exists(LOG) and os.path.getsize(LOG) > 512 * 1024:
            os.replace(LOG, LOG + ".1")
        with open(LOG, "a", encoding="utf-8") as f:
            f.write(line + "\n")
    except Exception:
        pass


def read_int(path: str, default: int = -1) -> int:
    try:
        with open(path, encoding="ascii", errors="replace") as f:
            return int(f.read().strip())
    except Exception:
        return default


def read_text(path: str) -> str:
    try:
        with open(path, encoding="ascii", errors="replace") as f:
            return f.read().strip()
    except Exception:
        return ""


def status_code(text: str) -> int:
    t = text.lower()
    if "full" in t:
        return 5
    if "charging" in t:
        return 2
    if "discharging" in t:
        return 3
    if "not charging" in t:
        return 4
    return 1


def state_for(level: int) -> str:
    if level < 0:
        return "ok"
    if level < LOW:
        return "low"
    if level >= HIGH:
        return "high"
    return "ok"


def read_battery() -> tuple[int, int, str]:
    """Prefer the root guard's /sdcard state; fall back to sysfs."""
    try:
        with open(SRC, encoding="utf-8") as f:
            o = json.load(f)
        level = int(o.get("level", -1))
        st = int(o.get("status", 1))
        if level >= 0:
            return level, st, "src"
    except Exception:
        pass
    return read_int(CAP, -1), status_code(read_text(STAT)), "sysfs"


def write_state(level: int, status: int, state: str) -> None:
    os.makedirs(STATE_DIR, exist_ok=True)
    obj = {"level": level, "status": status, "state": state,
           "ts": int(time.time())}
    data = json.dumps(obj, separators=(",", ":"))
    tmp = STATE + ".tmp"
    try:
        with open(tmp, "w", encoding="utf-8") as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.replace(tmp, STATE)
    except Exception:
        with open(STATE, "w", encoding="utf-8") as f:
            f.write(data)
    try:
        os.chmod(STATE, 0o666)
    except Exception:
        pass


def go_home() -> None:
    try:
        p = subprocess.run(
            [AM, "start", "-a", "android.intent.action.MAIN",
             "-c", "android.intent.category.HOME"],
            capture_output=True, timeout=15)
        out = (p.stdout or b"").decode("utf-8", "replace").strip()
        err = (p.stderr or b"").decode("utf-8", "replace").strip()
        log(f"HOME intent rc={p.returncode} out={out[:80]} err={err[:80]}")
    except Exception as e:
        log(f"HOME intent failed: {e}")


def main() -> int:
    once = "--once" in sys.argv[1:]
    os.makedirs(STATE_DIR, exist_ok=True)
    last_state = None
    last_write = 0.0
    low_since = 0.0
    log(f"agent start low={LOW} high={HIGH} interval={INTERVAL} "
        f"home_on_low={HOME_ON_LOW} home_delay={HOME_DELAY}")

    while True:
        level, st, src = read_battery()
        st_text = f"{st} src={src}"
        state = state_for(level)

        changed = state != last_state
        if changed:
            log(f"battery {level}% status={st_text or '?'} -> {state}")
        if changed or time.time() - last_write >= 60:
            write_state(level, st, state)
            last_write = time.time()
            last_state = state

        if state == "low" and HOME_ON_LOW:
            if ts is not None and low_since != float("inf"):
                try:
                    info = ts.probe()
                    sc = info.get("scene")
                    if sc not in (None, "adb_off", "not_game", "no_frame"):
                        log(f"low: adb scene={sc} n={info.get('n')} "
                            f"c=({info.get('cx')},{info.get('cy')})")
                    if sc == "result":
                        log("low: settlement page -> force-stop game + HOME")
                        ts.force_stop()
                        go_home()
                        low_since = float("inf")
                except Exception as e:
                    log(f"low: adb scene failed: {e}")
            if low_since == 0.0:
                low_since = time.time()
                log(f"low: arm HOME timer ({HOME_DELAY}s)")
            elif low_since != float("inf") and time.time() - low_since >= HOME_DELAY:
                log("low: timer expired, go HOME")
                go_home()
                low_since = float("inf")
        else:
            low_since = 0.0

        if once:
            break
        time.sleep(max(5, INTERVAL))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())