"""无线调试固化工具 —— 根治"自动关闭"和"端口每次变"。

【先说清楚：两个问题性质不同】

问题 A：端口每次都在变（42165→40749→42407→37613…）
  → 可以根治。执行 `adb tcpip 5555` 后，设备上的 adbd 会以 TCP 模式
    重启并固定在 5555，此后不用再猜端口，adb connect <ip>:5555 即可。
    有效期：直到设备重启。

问题 B：无线调试开关自动关闭（息屏/长时间无操作后）
  → 不能完全根治，但可以大幅缓解：
    · 手机端设置「永不休眠」+ 充电时保持常亮（这是关键）
    · 开发者选项里关掉"自动撤销 USB 调试授权"
    · 关掉电池优化对「开发者选项/系统界面」的限制
  一旦 adb tcpip 5555 成功，**不会再受那个 UI 开关影响**——
  因为 adbd 已经常驻在 TCP 模式，无线调试面板关掉也不影响 5555。

【所以正确顺序是】
1. 手机上打开无线调试（或 USB 插上）
2. 本脚本立刻执行 tcpip 5555 固化
3. 之后即使无线调试面板关了 / 息屏，只要网络通，5555 一直在

用法：
  python stick_wireless.py                # 自动找设备并固化
  python stick_wireless.py --ip 192.168.1.124   # 指定 IP
  python stick_wireless.py --loop         # 掉线自动重连（守护模式）
"""
from __future__ import annotations

import json
import os
import re
import socket
import subprocess
import sys
import time

STICKY_PORT = 5555
STATE_FILE = "wireless_sticky.json"
LOG = "stick_wireless.log"
CANDIDATE_IPS = ["192.168.1.124", "192.168.1.139"]


def sh(*args, timeout=30) -> str:
    try:
        p = subprocess.run(["adb", *args], capture_output=True, timeout=timeout)
        return (p.stdout.decode("utf-8", "replace")
                + p.stderr.decode("utf-8", "replace")).strip()
    except Exception as e:
        return f"ERROR {e}"


def log(msg):
    line = f"[{time.strftime('%H:%M:%S')}] {msg}"
    print(line, flush=True)
    try:
        with open(LOG, "a", encoding="utf-8") as f:
            f.write(line + "\n")
    except Exception:
        pass


def devices():
    out = sh("devices")
    r = []
    for ln in out.splitlines()[1:]:
        ln = ln.strip()
        if ln and "\t" in ln:
            s, st = ln.split("\t", 1)
            r.append((s.strip(), st.strip()))
    return r


def online_any():
    return [s for s, st in devices() if st == "device"]


def mdns_connect_targets():
    out = sh("mdns", "services")
    t = []
    for ln in out.splitlines():
        if "_adb-tls-connect" in ln:
            m = re.search(r"(\d+\.\d+\.\d+\.\d+:\d+)", ln)
            if m:
                t.append(m.group(1))
    return t


def port_open(ip, port, timeout=1.0):
    s = socket.socket()
    s.settimeout(timeout)
    try:
        s.connect((ip, port))
        return True
    except Exception:
        return False
    finally:
        try:
            s.close()
        except Exception:
            pass


def try_alive(serial) -> bool:
    out = sh("-s", serial, "shell", "echo __ok__", timeout=20)
    return "__ok__" in out


def stick(serial: str) -> tuple[bool, str]:
    """把 adbd 固定到 5555。返回 (成功, 说明)。"""
    log(f"对 {serial} 执行 adb tcpip {STICKY_PORT}")
    out = sh("-s", serial, "tcpip", str(STICKY_PORT), timeout=30)
    log(f"  返回: {out}")
    ok = any(k in out.lower() for k in
             ("restarting", "restart", "successfully", "ok"))
    if not ok:
        return False, out
    # 等待 adbd 在 5555 起来
    ip = serial.split(":")[0] if ":" in serial else None
    time.sleep(2.5)
    if ip:
        log(f"  验证 {ip}:{STICKY_PORT}")
        if port_open(ip, STICKY_PORT, timeout=3):
            r = sh("connect", f"{ip}:{STICKY_PORT}", timeout=20)
            log(f"  connect -> {r}")
            time.sleep(1.0)
            if f"{ip}:{STICKY_PORT}" in online_any():
                return True, f"已固化，以后直接 adb connect {ip}:{STICKY_PORT}"
    return True, "已执行 tcpip，但 5555 暂未确认（可能网络慢）"


def find_device(prefer_ip: str | None = None) -> str | None:
    # 1) 已在线
    on = online_any()
    if on:
        log(f"已在线: {on[0]}")
        return on[0]

    # 2) 已固化过的 5555
    ips = [prefer_ip] if prefer_ip else CANDIDATE_IPS
    for ip in ips:
        if not ip:
            continue
        if port_open(ip, STICKY_PORT):
            tgt = f"{ip}:{STICKY_PORT}"
            log(f"5555 开放: {tgt}")
            sh("connect", tgt)
            time.sleep(1.0)
            if tgt in online_any():
                return tgt

    # 3) mDNS
    for tgt in mdns_connect_targets():
        log(f"mDNS: {tgt}")
        sh("connect", tgt)
        time.sleep(1.0)
        if tgt in online_any():
            return tgt

    # 4) 常见端口
    for ip in ips:
        if not ip:
            continue
        for p in (5037, 16448, 7555, 5554):
            if port_open(ip, p):
                tgt = f"{ip}:{p}"
                sh("connect", tgt)
                time.sleep(1.0)
                if tgt in online_any():
                    return tgt
    return None


def save(serial, stuck):
    data = {
        "serial": serial,
        "sticky": stuck,
        "connect_hint": (f"adb connect {serial.split(':')[0]}:{STICKY_PORT}"
                         if stuck and ":" in serial else None),
        "updated": time.strftime("%Y-%m-%d %H:%M:%S"),
        "notes": [
            "adbd 已固定 5555，端口不会再随机变化，直到设备重启",
            "无线调试面板关掉也不影响 5555（adbd 已常驻 TCP 模式）",
            "但息屏/断 WiFi 仍会断连，建议手机：设置→永不休眠",
        ],
    }
    with open(STATE_FILE, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=1)


def once(prefer_ip=None) -> int:
    log("=" * 62)
    serial = find_device(prefer_ip)
    if not serial:
        log("✗ 找不到设备")
        log("  请在手机上打开「无线调试」，然后重跑本脚本")
        log("  （或用 USB 插上，脚本会直接固化）")
        return 1
    log(f"✓ 设备: {serial}")
    if not try_alive(serial):
        log("⚠ shell 不通，可能授权失效，需要手机上重新确认")
        return 2
    ok, msg = stick(serial)
    log(("✓ " if ok else "✗ ") + msg)
    save(serial, ok)
    if ok:
        ip = serial.split(":")[0]
        log(f"  以后固定用: adb connect {ip}:{STICKY_PORT}")
    log("=" * 62)
    return 0 if ok else 3


def loop(prefer_ip=None, interval=15):
    log("守护模式启动（Ctrl+C 退出）")
    last_ok = False
    while True:
        try:
            on = online_any()
            if not on:
                if last_ok:
                    log("⚠ 掉线，尝试重连")
                rc = once(prefer_ip)
                last_ok = (rc == 0)
            else:
                if not last_ok:
                    log(f"在线: {on[0]}")
                    stick(on[0])
                    last_ok = True
            time.sleep(interval)
        except KeyboardInterrupt:
            log("退出")
            return 0
        except Exception as e:
            log(f"异常: {e}")
            time.sleep(interval)


if __name__ == "__main__":
    ip = None
    if "--ip" in sys.argv:
        ip = sys.argv[sys.argv.index("--ip") + 1]
    if "--loop" in sys.argv:
        sys.exit(loop(ip))
    sys.exit(once(ip))
