"""无线调试看门狗 —— 解决"无线调试自动关闭"和"端口每次都在变"。

【问题本质】
Android 的「无线调试」有三个不稳定点：
  1. 息屏 / 长时间无操作 → 系统自动关闭无线调试
  2. 每次开关，监听端口都随机变（实测见过 42165/40749/42407/37613/45973...）
  3. mDNS 广播可能滞后或干脆不广播

【根本解法：adb tcpip 5555】
`adb tcpip 5555` 让设备上的 adbd 以 TCP 模式固定在 5555 端口重启。
这个改动：
  · 不依赖「无线调试」那个 UI 开关
  · 端口固定，不需要每次重新发现
  · 一直有效，**直到设备重启**
所以只要成功执行一次，后续连 192.168.1.x:5555 就行，不用再猜端口。

【本脚本做三件事】
1. 多通道找设备：mDNS → 已知端口 → 全端口扫描
2. 找到就连接，并立刻执行 adb tcpip 5555 固化
3. 常驻循环，掉线自动重连（可后台跑）

用法：
  python wireless_watchdog.py            # 单次探测并固化
  python wireless_watchdog.py --loop     # 常驻守护（掉线自动重连）
"""
from __future__ import annotations

import json
import os
import re
import socket
import subprocess
import sys
import time

KNOWN_IPS = ["192.168.1.124", "192.168.1.139"]
COMMON_PORTS = [5555, 5037, 16448, 7555]
STICKY_PORT = 5555
STATE_FILE = "wireless_state.json"
LOG_FILE = "wireless_watchdog.log"


def sh(*args, timeout=30) -> str:
    try:
        p = subprocess.run(["adb", *args], capture_output=True, timeout=timeout)
        return (p.stdout.decode("utf-8", "replace")
                + p.stderr.decode("utf-8", "replace")).strip()
    except Exception as e:
        return f"ERROR: {e}"


def log(msg: str):
    line = f"[{time.strftime('%H:%M:%S')}] {msg}"
    print(line, flush=True)
    try:
        with open(LOG_FILE, "a", encoding="utf-8") as f:
            f.write(line + "\n")
    except Exception:
        pass


def devices() -> list[tuple[str, str]]:
    out = sh("devices")
    out_list = []
    for ln in out.splitlines()[1:]:
        ln = ln.strip()
        if not ln or "\t" not in ln:
            continue
        s, st = ln.split("\t", 1)
        out_list.append((s.strip(), st.strip()))
    return out_list


def mdns_targets() -> list[str]:
    out = sh("mdns", "services")
    found = []
    for ln in out.splitlines():
        if "_adb-tls-connect" in ln or "_adb." in ln:
            m = re.search(r"(\d+\.\d+\.\d+\.\d+:\d+)", ln)
            if m:
                found.append(m.group(1))
    return found


def port_open(ip: str, port: int, timeout=1.2) -> bool:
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


def scan_ports(ip: str, ports: list[int]) -> list[int]:
    return [p for p in ports if port_open(ip, p)]


def try_connect(target: str) -> bool:
    out = sh("connect", target, timeout=20)
    log(f"  connect {target} -> {out}")
    time.sleep(1.0)
    return any(s == target and st == "device" for s, st in devices())


def sticky_tcpip(serial: str) -> bool:
    """把 adbd 固定到 5555 端口（重启前一直有效）。"""
    log(f"  执行 adb -s {serial} tcpip {STICKY_PORT}")
    out = sh("-s", serial, "tcpip", str(STICKY_PORT), timeout=30)
    log(f"  结果: {out}")
    ok = "restarting" in out.lower() or "successfully" in out.lower() \
        or "restart" in out.lower()
    if ok:
        log(f"  ✓ 已固化到 {STICKY_PORT}，之后不用再找端口")
    return ok


def find_and_connect() -> str | None:
    """依次尝试 mDNS / 固定端口 / 扫描，返回成功的 serial。"""
    # 1) 已经在线的
    for s, st in devices():
        if st == "device":
            log(f"已在线: {s}")
            return s

    # 2) 先试固定端口 5555（固化过的设备会在这）
    for ip in KNOWN_IPS:
        tgt = f"{ip}:{STICKY_PORT}"
        if port_open(ip, STICKY_PORT):
            log(f"固定端口开放: {tgt}")
            if try_connect(tgt):
                return tgt

    # 3) mDNS
    for tgt in mdns_targets():
        log(f"mDNS 发现: {tgt}")
        if try_connect(tgt):
            return tgt

    # 4) 已知 IP 的常见端口
    for ip in KNOWN_IPS:
        opens = scan_ports(ip, COMMON_PORTS)
        for p in opens:
            tgt = f"{ip}:{p}"
            log(f"端口扫描命中: {tgt}")
            if try_connect(tgt):
                return tgt

    # 5) 大范围扫描（无线调试端口通常是 3xxxx-4xxxx 随机）
    for ip in KNOWN_IPS:
        log(f"大范围扫描 {ip} 的 30000-45000（可能需要 1-2 分钟）…")
        hit = []
        for p in range(30000, 45000, 1):
            if port_open(ip, p, timeout=0.15):
                hit.append(p)
                break          # 找到一个就够
        if hit:
            tgt = f"{ip}:{hit[0]}"
            log(f"扫描命中: {tgt}")
            if try_connect(tgt):
                return tgt

    return None


def save_state(serial: str | None, sticky: bool):
    data = {
        "serial": serial,
        "sticky_port": STICKY_PORT if sticky else None,
        "updated": time.strftime("%Y-%m-%d %H:%M:%S"),
        "note": "sticky_port 有值时，直接用 adb connect <ip>:5555 即可，"
                "不需要再找端口；仅设备重启会失效",
    }
    with open(STATE_FILE, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=1)


def once() -> int:
    log("=" * 60)
    log("探测设备…")
    devs = devices()
    log(f"当前 adb devices: {devs}")

    serial = find_and_connect()
    if not serial:
        log("✗ 未找到设备。")
        log("  说明：无线调试已完全关闭，需要在手机上重新开启一次：")
        log("    设置 → 系统 → 开发者选项 → 无线调试 → 打开")
        log("  开启后立即运行本脚本，会自动固化到 5555 端口。")
        save_state(None, False)
        return 1

    log(f"✓ 已连接: {serial}")
    st = sticky_tcpip(serial)
    save_state(serial, st)

    if st:
        ip = serial.split(":")[0]
        log(f"  以后直接: adb connect {ip}:{STICKY_PORT}")
    log("=" * 60)
    return 0


def loop(interval=20):
    log("看门狗启动（常驻模式，Ctrl+C 退出）")
    was_online = False
    while True:
        try:
            online = any(st == "device" for _, st in devices())
            if not online:
                if was_online:
                    log("⚠ 检测到掉线，开始重连…")
                if once() == 0:
                    was_online = True
            else:
                if not was_online:
                    log("在线")
                    was_online = True
                    # 在线时也确保已固化
                    for s, st in devices():
                        if st == "device":
                            sticky_tcpip(s)
                            break
            time.sleep(interval)
        except KeyboardInterrupt:
            log("收到中断，退出")
            return 0
        except Exception as e:
            log(f"异常: {e}")
            time.sleep(interval)


if __name__ == "__main__":
    if "--loop" in sys.argv:
        sys.exit(loop())
    sys.exit(once())
