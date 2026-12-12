#!/usr/bin/env python3
"""HOK battery guard: phone writes state, PC stops/resumes training.

Phone side writes /sdcard/hok/battery_state.json:
  {"level":21,"status":2,"state":"ok","ts":...}
state: low (<20), high (>=80), ok otherwise.

PC side:
  - low  -> wait for burst_pilot to finish (max --max-match-wait),
            then POST /api/stop and kill burst_pilot.
            Keep phone_server / bridge / push_agent / game.
  - high -> if --resume, start burst_pilot.py again.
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
sys.path.insert(0, HERE)
from scene_probe import last_scene, probe_scene
PHONE_SH = os.path.join(HERE, "battery_guard_phone.sh")
REMOTE_SH = "/data/local/tmp/hok_battery_guard.sh"
REMOTE_STATE = "/sdcard/hok/battery_state.json"
LOG = os.path.join(HERE, "logs", "battery_guard.log")
PAUSE = os.path.join(HERE, "logs", "ai_pause.flag")
BURST_LOG = os.path.join(HERE, "logs", "battery_guard_burst.log")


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


def ensure_phone_guard(serial: str) -> bool:
    if not os.path.isfile(PHONE_SH):
        log(f"phone script missing: {PHONE_SH}")
        return False

    # 状态文件每 30s 更新；mtime 新鲜就直接认为守护活着，避免重复拉起。
    r = adb(serial, ["shell", f"stat -c %Y {REMOTE_STATE}"], timeout=10)
    try:
        mtime = int(r.stdout.strip())
    except Exception:
        mtime = 0
    if mtime and abs(time.time() - mtime) < 120:
        log("phone guard alive (state fresh)")
        return True

    # 状态过期但进程还在：不重复启动，等它恢复写状态。
    ps = adb(serial, ["shell",
                      "ps -A -o PID,ARGS | grep '[h]ok_battery_guard'"],
             timeout=10)
    if ps.stdout.strip():
        log("phone guard process exists (state stale)")
        return True

    adb(serial, ["push", PHONE_SH, REMOTE_SH], timeout=60)
    cmd = f'su -c "setsid sh {REMOTE_SH} >/dev/null 2>&1 &"'
    r = adb(serial, ["shell", cmd], timeout=15)
    time.sleep(2)
    r2 = adb(serial, ["shell", f"stat -c %Y {REMOTE_STATE}"], timeout=10)
    fresh = False
    try:
        fresh = abs(time.time() - int(r2.stdout.strip())) < 120
    except Exception:
        pass
    log(f"phone guard start fresh={fresh} rc={r.returncode} "
        f"err={r.stderr.strip()[:120]}")
    return fresh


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


def burst_running() -> bool:
    ps = subprocess.run(
        ["powershell", "-NoProfile", "-Command",
         "Get-CimInstance Win32_Process | Where-Object { "
         "$_.Name -eq 'python.exe' -and "
         "$_.CommandLine -match 'burst_pilot.py' } | "
         "Select-Object -ExpandProperty ProcessId"],
        capture_output=True, text=True, errors="replace", timeout=20)
    return bool(ps.stdout.strip())


def kill_burst() -> bool:
    ps = subprocess.run(
        ["powershell", "-NoProfile", "-Command",
         "Get-CimInstance Win32_Process | Where-Object { "
         "$_.Name -eq 'python.exe' -and "
         "$_.CommandLine -match 'burst_pilot.py' } | "
         "ForEach-Object { Stop-Process -Id $_.ProcessId -Force "
         "-ErrorAction SilentlyContinue }"],
        capture_output=True, text=True, errors="replace", timeout=30)
    return ps.returncode == 0


def api_stop():
    try:
        import urllib.request
        req = urllib.request.Request("http://127.0.0.1:8771/api/stop",
                                     method="POST")
        with urllib.request.urlopen(req, timeout=3) as r:
            return r.status
    except Exception as e:
        return str(e)


def stop_training(serial: str, dry: bool, at_settlement: bool = False) -> None:
    log("LOW: set ai_pause.flag")
    if dry:
        log("dry-run: skip pause flag and /api/stop")
        return
    os.makedirs(os.path.dirname(PAUSE), exist_ok=True)
    with open(PAUSE, "w", encoding="utf-8") as f:
        f.write("low battery; ai_worker must not start new burst\n")
    log(f"api_stop -> {api_stop()}")
    if at_settlement and burst_running():
        kill_burst()
        log("killed burst_pilot at settlement page")
    elif burst_running():
        log("current burst_pilot will finish; no new run will start")
    else:
        log("burst_pilot not running")
    log("kept: phone_server / bridge / push_agent / ai_worker / game")


def resume_training(serial: str, dry: bool) -> None:
    log("HIGH: clear ai_pause.flag")
    if dry:
        log("dry-run: skip clearing pause flag")
        return
    try:
        os.remove(PAUSE)
        log("ai_pause.flag removed; ai_worker will resume")
    except FileNotFoundError:
        log("ai_pause.flag not present")


def game_foreground(serial: str) -> bool:
    r = adb(serial, ["shell", "dumpsys window | grep mCurrentFocus"], timeout=10)
    return "com.tencent.tmgp.sgame" in r.stdout


def in_lobby(serial: str) -> bool:
    """80% resume gate: only clear the pause flag when the game is in lobby."""
    if not game_foreground(serial):
        log("HIGH gate: game not foreground")
        return False
    sc, conf = probe_scene(serial)
    log(f"HIGH gate: scene={sc} conf={conf:.2f}")
    return sc == "lobby" and conf >= 0.5


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("serial")
    ap.add_argument("--interval", type=int, default=15)
    ap.add_argument("--low", type=int, default=20)
    ap.add_argument("--high", type=int, default=80)
    ap.add_argument("--max-match-wait", type=int, default=900)
    ap.add_argument("--resume-probe-interval", type=int, default=30)
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--once", action="store_true")
    ap.add_argument("--state-file-local", default=None)
    ap.add_argument("--no-phone-start", action="store_true")
    ap.add_argument("--resume", action="store_true")
    ap.add_argument("--initial-stopped", action="store_true",
                    help=argparse.SUPPRESS)
    args = ap.parse_args()

    if not args.no_phone_start and not args.state_file_local:
        ensure_phone_guard(args.serial)

    stopped = args.initial_stopped
    pending_since = 0.0
    last_probe = 0.0
    last_beat = 0.0
    log(f"guard start serial={args.serial} low={args.low} high={args.high} "
        f"resume={args.resume} dry={args.dry_run}")

    while True:
        st = read_state(args.serial, args.state_file_local) or {}
        state = st.get("state")
        level = st.get("level")
        ts = st.get("ts", 0)

        if state and ts and time.time() - float(ts) > 180:
            log(f"state stale: level={level} state={state} age={int(time.time()-float(ts))}s")
            state = None

        if state == "low" and not stopped:
            if burst_running():
                sc = last_scene()
                if sc == "result":
                    log(f"LOW level={level}: settlement page reached, stop now")
                    stop_training(args.serial, args.dry_run, at_settlement=True)
                    stopped = True
                    pending_since = 0.0
                elif pending_since == 0.0:
                    pending_since = time.time()
                    log(f"LOW level={level}: burst running scene={sc}, wait for settlement")
                elif time.time() - pending_since > args.max_match_wait:
                    log("LOW: max wait exceeded; stop now")
                    stop_training(args.serial, args.dry_run)
                    stopped = True
                    pending_since = 0.0
            else:
                stop_training(args.serial, args.dry_run)
                stopped = True
                pending_since = 0.0
        elif state == "high" and stopped:
            if args.resume:
                now = time.time()
                if now - last_probe >= args.resume_probe_interval:
                    last_probe = now
                    if in_lobby(args.serial):
                        resume_training(args.serial, args.dry_run)
                        stopped = False
                    else:
                        log(f"HIGH level={level}: not in lobby, keep paused")
            else:
                log(f"HIGH level={level}: manual resume required")
                stopped = False
        elif state == "ok":
            pending_since = 0.0

        now = time.time()
        if now - last_beat >= 60:
            log(f"heartbeat level={level} state={state} "
                f"paused={os.path.exists(PAUSE)}")
            last_beat = now

        if args.once:
            break
        # 结算页只停留一个 burst 步（约 4s），低电量时必须密查。
        if state == "low" and not stopped:
            time.sleep(2)
        else:
            time.sleep(args.interval)

    return 0


if __name__ == "__main__":
    raise SystemExit(main())