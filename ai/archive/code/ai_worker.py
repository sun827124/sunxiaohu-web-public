#!/usr/bin/env python3
"""HOK AI worker: the ONLY process that starts burst_pilot.

Started by the HokBotSuite supervisor together with all other PCs services.
It does NOT run on its own.

Pause rules:
  - logs/ai_pause.flag exists  -> do not start a new burst_pilot
  - phone state == low         -> do not start a new burst_pilot
  - a running burst_pilot is allowed to finish; no new one is started
  - when the flag is removed (battery >= 80%), a new burst_pilot starts
"""
from __future__ import annotations

import argparse
import json
import os
import subprocess
import sys
import time
from datetime import datetime
from types import SimpleNamespace

try:
    sys.stdout.reconfigure(errors="replace")
    sys.stderr.reconfigure(errors="replace")
except Exception:
    pass

HERE = os.path.dirname(os.path.abspath(__file__))
LOG = os.path.join(HERE, "logs", "ai_worker.log")
BURST_LOG = os.path.join(HERE, "logs", "ai_worker_burst.log")
PAUSE = os.path.join(HERE, "logs", "ai_pause.flag")
REMOTE_STATE = "/sdcard/hok/battery_state.json"


def log(msg: str) -> None:
    os.makedirs(os.path.dirname(LOG), exist_ok=True)
    line = f"[{datetime.now():%Y-%m-%d %H:%M:%S}] {msg}"
    print(line, flush=True)
    with open(LOG, "a", encoding="utf-8") as f:
        f.write(line + "\n")


def adb(serial: str, args: list[str], timeout: int = 20):
    p = subprocess.run(["adb", "-s", serial] + args,
                       capture_output=True, timeout=timeout)
    return SimpleNamespace(
        returncode=p.returncode,
        stdout=(p.stdout or b"").decode("utf-8", "replace"),
        stderr=(p.stderr or b"").decode("utf-8", "replace"),
    )


def read_state(serial: str, local_file: str | None):
    if local_file:
        with open(local_file, encoding="utf-8") as f:
            return json.load(f)
    r = adb(serial, ["shell", f"cat {REMOTE_STATE}"], timeout=10)
    txt = r.stdout.strip()
    if not txt:
        return None
    try:
        return json.loads(txt)
    except Exception:
        return None


def phone_low(serial: str, local_file: str | None) -> bool:
    st = read_state(serial, local_file)
    if not st:
        return True
    return st.get("state") == "low"


def game_foreground(serial: str) -> bool:
    r = adb(serial, ["shell", "dumpsys window | grep mCurrentFocus"], timeout=10)
    return "com.tencent.tmgp.sgame" in r.stdout


def stray_burst() -> bool:
    ps = subprocess.run(
        ["powershell", "-NoProfile", "-Command",
         "Get-CimInstance Win32_Process | Where-Object { "
         "$_.Name -eq 'python.exe' -and "
         "$_.CommandLine -match 'burst_pilot.py' } | "
         "Select-Object -ExpandProperty ProcessId"],
        capture_output=True, text=True, errors="replace", timeout=20)
    return bool(ps.stdout.strip())


def start_burst(serial: str, steps: int, dry: bool):
    if dry:
        log("dry-run: would start burst_pilot")
        return None
    env = os.environ.copy()
    env["HOK_UNSAFE"] = "1"
    env["HOK_BURST_TL"] = "3"
    os.makedirs(os.path.dirname(BURST_LOG), exist_ok=True)
    out = open(BURST_LOG, "a", encoding="utf-8")
    p = subprocess.Popen([sys.executable, "-u", "burst_pilot.py",
                          serial, str(steps)],
                         cwd=HERE, env=env, stdout=out,
                         stderr=subprocess.STDOUT)
    log(f"started burst_pilot pid={p.pid} steps={steps}")
    return p


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("serial")
    ap.add_argument("--steps", type=int, default=60)
    ap.add_argument("--interval", type=int, default=3)
    ap.add_argument("--once", action="store_true")
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--state-file-local", default=None)
    args = ap.parse_args()

    child = None
    log(f"ai_worker start serial={args.serial} steps={args.steps} "
        f"dry={args.dry_run}")

    while True:
        paused = os.path.exists(PAUSE)
        low = phone_low(args.serial, args.state_file_local)
        fg = game_foreground(args.serial)

        if paused or low:
            why = "ai_pause.flag" if paused else "battery low"
            if child is not None and child.poll() is None:
                log(f"paused ({why}); current burst_pilot will finish")
            else:
                log(f"paused ({why}); no new burst_pilot")
            if child is not None and child.poll() is not None:
                log(f"burst_pilot exited code={child.returncode}")
                child = None
            if args.once:
                break
            time.sleep(args.interval)
            continue

        if not fg:
            log("waiting: game not foreground")
            if args.once:
                break
            time.sleep(args.interval)
            continue

        if child is None:
            if stray_burst():
                log("waiting: stray burst_pilot already running")
                if args.once:
                    break
                time.sleep(args.interval)
                continue
            child = start_burst(args.serial, args.steps, args.dry_run)
            if args.once:
                break
            time.sleep(args.interval)
            continue

        rc = child.poll()
        if rc is not None:
            log(f"burst_pilot exited code={rc}; restart after 5s")
            child = None
            if args.once:
                break
            time.sleep(5)
            continue

        if args.once:
            break
        time.sleep(args.interval)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())