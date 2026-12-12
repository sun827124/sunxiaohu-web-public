"""无线调试连接工具 —— 不用插线也能操控手机（含 Android 11+ 配对）。

【无线调试能解决什么、不能解决什么 —— 先说清楚，避免误解】

能解决：
  · 不用插 USB 线，远距离操控
  · USB 口被占用/线材接触不良时仍可工作
  · 连接方式：adb tcpip 5555（旧方式）或 adb pair（Android 11+ 无线调试）

不能解决：
  · 触控注入的权限瓶颈。无线调试只是把链路从 USB 换成 TCP，
    执行身份仍是 shell(uid 2000)，SELinux 仍是 enforcing，
    /dev/input/eventN 照旧被 MAC 拦截。
  · 所以「无线调试后能不能直写 evdev」的答案是：不能。

真正的突破不在这里，而在 `input swipe` 的插值特性：
  实测 1000ms→1124ms、2000ms→2112ms、3000ms→3127ms，近似线性。
  说明 input 内部按 duration 全程发送 ABS_MT_MOVE，频率约 60Hz（AOSP 实现）。
  → 摇杆持续拖动**不需要高 tap 速率**，一条 swipe 就能按住走 3 秒。
  → 配合无线调试，边远距离控制边做摇杆走位，完全可行。

用法：
  python wifi_adb.py info                      # 显示手机 IP 与连接状态
  python wifi_adb.py tcpip                     # USB 在线时切成 TCP 5555
  python wifi_adb.py connect 192.168.1.139:5555
  python wifi_adb.py pair 192.168.1.139:37123 123456   # Android 11+ 配对
  python wifi_adb.py auto                      # 自动探测并连接
"""
from __future__ import annotations

import re
import socket
import subprocess
import sys
import time

SERIAL_USB = "10CF6604XN002ZR"


def sh(*args, timeout=30) -> str:
    p = subprocess.run(["adb", *args], capture_output=True, timeout=timeout)
    return (p.stdout.decode("utf-8", "replace")
            + p.stderr.decode("utf-8", "replace")).strip()


def devices() -> list[str]:
    out = sh("devices")
    out_list = []
    for line in out.splitlines()[1:]:
        line = line.strip()
        if not line or "\t" not in line:
            continue
        serial, state = line.split("\t", 1)
        out_list.append(f"{serial.strip()} ({state.strip()})")
    return out_list


def phone_ip(serial=SERIAL_USB) -> str | None:
    """读手机 WiFi IP。多种途径，兼容 vivo/Android 17。"""
    probes = [
        "ip -f inet addr show wlan0",
        "ip -f inet addr show wlan1",
        "getprop dhcp.wlan0.ipaddress",
        "getprop dhcp.wlan1.ipaddress",
    ]
    for cmd in probes:
        out = sh("-s", serial, "shell", cmd)
        m = re.search(r"inet\s+(\d+\.\d+\.\d+\.\d+)", out)
        if m:
            return m.group(1)
        m = re.search(r"^\s*(\d+\.\d+\.\d+\.\d+)\s*$", out)
        if m:
            return m.group(1)
    return None


def port_open(ip: str, port: int, timeout=1.5) -> bool:
    s = socket.socket()
    s.settimeout(timeout)
    try:
        s.connect((ip, port))
        return True
    except Exception:
        return False
    finally:
        s.close()


def cmd_info():
    print("=== 当前 adb 设备 ===")
    devs = devices()
    if not devs:
        print("  （无）")
    for d in devs:
        print(f"  {d}")
    print("\n=== 手机 WiFi IP ===")
    ip = phone_ip()
    print(f"  {ip}" if ip else "  （读不到；USB 不在线时无法查询）")
    if ip:
        print("\n=== 常见无线调试端口探测 ===")
        for port in (5555, 5037, 16448):
            print(f"  {ip}:{port} -> {'开放' if port_open(ip, port) else '关闭'}")


def cmd_tcpip(port=5555):
    """USB 在线时切换为 TCP 监听。手机会重启 adbd，需等几秒。"""
    ip = phone_ip()
    if not ip:
        print("✗ 读不到手机 IP，请确认 USB 在线且已连 WiFi")
        return 1
    print(f"手机 IP: {ip}")
    print(f"执行 adb tcpip {port} ...")
    print("  " + sh("-s", SERIAL_USB, "tcpip", str(port)))
    print("等待 adbd 重启 ...")
    time.sleep(4)
    target = f"{ip}:{port}"
    print(f"连接 {target} ...")
    print("  " + sh("connect", target))
    time.sleep(1.5)
    print("\n设备列表:")
    for d in devices():
        print(f"  {d}")
    return 0


def cmd_connect(target: str):
    if ":" not in target:
        target = f"{target}:5555"
    print(f"连接 {target} ...")
    print("  " + sh("connect", target))
    time.sleep(1.5)
    for d in devices():
        print(f"  {d}")
    return 0


def cmd_pair(target: str, code: str):
    """Android 11+ 无线调试配对。target 形如 192.168.1.139:37123（配对端口与连接端口不同）。"""
    print(f"配对 {target} 代码 {code} ...")
    p = subprocess.run(["adb", "pair", target, code],
                       capture_output=True, timeout=60)
    print("  " + p.stdout.decode("utf-8", "replace").strip())
    err = p.stderr.decode("utf-8", "replace").strip()
    if err:
        print("  " + err)
    print("\n提示：配对成功后，用「无线调试」页显示的**连接端口**（不是配对端口）执行：")
    print("  python wifi_adb.py connect <ip>:<连接端口>")
    return 0


def cmd_auto():
    """自动探测：先看 USB，再试常见 IP/端口。"""
    print("=== 1. USB 直连 ===")
    devs = devices()
    for d in devs:
        print(f"  {d}")
    usb_online = any(SERIAL_USB in d for d in devs)

    print("\n=== 2. 尝试无线 ===")
    candidates = []
    if usb_online:
        ip = phone_ip()
        if ip:
            candidates = [f"{ip}:{p}" for p in (5555, 16448)]
    if not candidates:
        print("  USB 不在线，无法自动读 IP。")
        print("  请手动提供手机 IP（设置 → WLAN → 当前网络 → IP 地址），然后：")
        print("    python wifi_adb.py connect <IP>:5555")
        return 1

    ok = False
    for target in candidates:
        ip, port = target.rsplit(":", 1)
        if port_open(ip, int(port)):
            print(f"  {target} 端口开放，尝试连接 ...")
            print("  " + sh("connect", target))
            time.sleep(1.5)
            if any(target in d for d in devices()):
                print(f"  ✓ 已连接 {target}")
                ok = True
                break
        else:
            print(f"  {target} 端口关闭")
    if not ok:
        print("  未能建立无线连接")
    return 0 if ok else 1


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        return 0
    sub = sys.argv[1]
    if sub == "info":
        cmd_info()
    elif sub == "tcpip":
        port = int(sys.argv[2]) if len(sys.argv) > 2 else 5555
        return cmd_tcpip(port)
    elif sub == "connect":
        if len(sys.argv) < 3:
            print("用法: connect <ip[:port]>")
            return 1
        return cmd_connect(sys.argv[2])
    elif sub == "pair":
        if len(sys.argv) < 4:
            print("用法: pair <ip:pairPort> <6位配对码>")
            return 1
        return cmd_pair(sys.argv[2], sys.argv[3])
    elif sub == "auto":
        return cmd_auto()
    else:
        print(__doc__)
    return 0


if __name__ == "__main__":
    sys.exit(main())
