"""手机电量看护：每 5 分钟采样并写日志，默认只记录、不干预。
旧门槛默认关闭（2026-12-01 号主确认 USB 充电可赶上耗电）：
  HOK_CLOSE_LOW=1 → <30% 关第三方应用；HOK_AUTOLAUNCH=1 → >=80% 拉起王者。

用法：python battery_watch.py [serial]
日志：battery_log.txt（时间/电量/状态/温度）；读不到电量会写 ERROR 并重连。
"""
from __future__ import annotations
# --- stdio utf-8 容错：管道/控制台是 GBK 时 print 中文或符号不再崩溃 ---
import sys as _sys
try:
    _sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    _sys.stderr.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass
# --- /stdio ---


import os
import subprocess
import sys
import time

from bot_base import resolve_serial

SERIAL = sys.argv[1] if len(sys.argv) > 1 else resolve_serial()
LOG = "battery_log.txt"
GAME = "com.tencent.tmgp.sgame/com.tencent.tmgp.sgame.SGameActivity"
# 电量门槛默认关闭（2026-12-01 号主确认：USB 充电已能赶上耗电）。
# 需要旧行为时：HOK_CLOSE_LOW=1（<30% 关后台）/ HOK_AUTOLAUNCH=1（>=80% 拉起游戏）。
CLOSE_LOW = os.environ.get("HOK_CLOSE_LOW", "0") == "1"
AUTOLAUNCH = os.environ.get("HOK_AUTOLAUNCH", "0") == "1"

KEEP = {
    "com.baidu.input_mi", "com.iflytek.inputmethod.miui",
    "moe.shizuku.privileged.api", "com.miui.screenrecorder",
    "com.miui.thirdappassistant", "com.miui.huanji",
}


def adb(args, t=30.0):
    try:
        return subprocess.run(["adb", "-s", SERIAL] + args,
                              capture_output=True, timeout=t)
    except Exception:
        return None


def reconnect():
    try:
        subprocess.run(["adb", "kill-server"], timeout=20)
        subprocess.run(["adb", "start-server"], timeout=30)
        subprocess.run(["adb", "connect", SERIAL], timeout=25)
        time.sleep(1.5)
    except Exception:
        pass


def ok() -> bool:
    p = subprocess.run(["adb", "devices"], capture_output=True, timeout=20)
    for line in p.stdout.decode("utf-8", "replace").splitlines():
        if line.strip().endswith("\tdevice") and SERIAL in line:
            return True
    return False


def sh(cmd: str, t: float = 30.0) -> str:
    for i in range(2):
        p = adb(["shell", cmd], t)
        if p is not None:
            out = p.stdout.decode("utf-8", "replace")
            if out.strip():
                return out
        if i == 0:
            reconnect()
    return ""


def battery():
    """返回 (level, status, temperature*10, 充电电流mA, 电量计mAh)。"""
    out = sh("dumpsys battery")
    lv, st, tp, cur, cnt = -1, -1, -1, -1, -1
    for line in out.splitlines():
        line = line.strip()
        if line.startswith("level:"):
            try:
                lv = int(line.split(":")[1])
            except Exception:
                pass
        elif line.startswith("status:"):
            try:
                st = int(line.split(":")[1])
            except Exception:
                pass
        elif line.startswith("temperature:"):
            try:
                tp = int(line.split(":")[1])
            except Exception:
                pass
        elif line.startswith("Max charging current:"):
            try:
                cur = int(line.split(":")[1]) // 1000      # uA -> mA
            except Exception:
                pass
        elif line.startswith("Charge counter:"):
            try:
                cnt = int(line.split(":")[1]) // 1000      # uAh -> mAh
            except Exception:
                pass
    return lv, st, tp, cur, cnt


def close_third():
    pk = sh("pm list packages -3", t=40)
    pkgs = [l.split(":", 1)[1].strip() for l in pk.splitlines()
            if l.startswith("package:")]
    targets = [x for x in pkgs if x not in KEEP]
    if targets:
        sh("; ".join(f"am force-stop {x}" for x in targets) + "; echo ok", t=120)
    return len(targets)


def log(line: str) -> None:
    print(line, flush=True)
    with open(LOG, "a", encoding="utf-8") as f:
        f.write(line + "\n")


def main() -> int:
    ready = False
    closed = False
    while True:
        if not ok():
            reconnect()
        lv, st, tp, cur, cnt = battery()
        ts = time.strftime("%Y-%m-%d %H:%M:%S")

        if lv < 0:
            log(f"{ts} ERROR 读不到电量（adb 不通），稍后重试")
            time.sleep(60)
            continue

        log(f"{ts} level={lv} status={st} temp={tp/10:.1f}C cur={cur}mA chg={cnt}mAh")

        if CLOSE_LOW and lv < 30 and not closed:
            n = close_third()
            closed = True
            log(f"{ts} LOW{lv}% -> closed {n} apps (keep adb/input/shizuku)")

        if AUTOLAUNCH and lv >= 80 and not ready:
            sh(f"am start -n {GAME}", t=40)
            ready = True
            log(f"{ts} READY {lv}% -> game launched, wait for scheduled run")
            # 只拉起游戏；真正的“继续训练”由 17:15 的定时任务触发，
            # 避免两个进程同时点击。

        # 每 5 分钟探测一次（用户指定）
        time.sleep(300)


if __name__ == "__main__":
    raise SystemExit(main())