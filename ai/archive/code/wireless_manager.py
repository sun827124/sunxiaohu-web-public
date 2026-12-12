"""无线连接管理 —— 端口固定 + 自动重连 + 延迟监测。

【已实测的事实】
1. `adb tcpip 5555` 已生效：service.adb.tcp.port=5555
   → 端口不再随机变化，这是 Android 的持久化属性，重启设备才会重置。
2. 无线延迟实测：最小 149ms / 平均 393ms / 最大 1042ms
   （手机自己 ping 路由器只要 42ms，说明瓶颈在 WiFi 上行与 adb 协议开销）
3. mDNS 发现不稳定（经常返回空），所以不能依赖它找设备。

【本工具的作用】
· 优先用 5555 固定端口（不再依赖 mDNS 或随机端口）
· 掉线自动重连（每 10 秒探活一次）
· 持续记录延迟，延迟过高时告警
· 可选：把 5555 写进配置，其它脚本直接复用

用法：
  python wireless_manager.py                # 单次连接 + 固化
  python wireless_manager.py --loop         # 常驻守护
  python wireless_manager.py --ping 20      # 测 20 次延迟
"""
from __future__ import annotations

import json
import os
import socket
import subprocess
import sys
import time

PREFERRED_IP = "192.168.1.124"
STICKY_PORT = 5555
CONFIG = "device_conn.json"
LOG = "wireless_manager.log"

# 已知可以尝试的地址（按优先级）
CANDIDATES = [
    f"{PREFERRED_IP}:{STICKY_PORT}",      # 固化端口（首选）
    "192.168.1.124:37169",                 # 用户提供的、曾经可用的
    "192.168.1.139:5555",
]


def sh(*args, timeout=40):
    try:
        p = subprocess.run(["adb", *args], capture_output=True, timeout=timeout)
        return (p.stdout.decode("utf-8", "replace")
                + p.stderr.decode("utf-8", "replace")).strip()
    except subprocess.TimeoutExpired:
        return "TIMEOUT"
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


def online_devices():
    out = sh("devices")
    r = []
    for ln in out.splitlines()[1:]:
        ln = ln.strip()
        if ln and "\t" in ln:
            s, st = ln.split("\t", 1)
            if st.strip() == "device":
                r.append(s.strip())
    return r


def alive(serial, timeout=15) -> tuple[bool, int]:
    """探活并返回耗时(ms)。"""
    t0 = time.time()
    out = sh("-s", serial, "shell", "echo __pong__", timeout=timeout)
    ms = int((time.time() - t0) * 1000)
    return ("__pong__" in out), ms


def port_open(ip, port, timeout=1.5) -> bool:
    s = socket.socket()
    s.settimeout(timeout)
    try:
        return s.connect_ex((ip, port)) == 0
    except Exception:
        return False
    finally:
        try:
            s.close()
        except Exception:
            pass


def rdns():
    """清掉 offline 残留，避免 adb 内部混乱。"""
    out = sh("devices")
    for ln in out.splitlines()[1:]:
        ln = ln.strip()
        if ln and "\t" in ln and "offline" in ln:
            serial = ln.split("\t")[0].strip()
            sh("disconnect", serial)
            log(f"  清理 offline: {serial}")


def connect_best() -> str | None:
    """按优先级尝试连接，返回可用的 serial。"""
    rdns()

    # 1) 已在线的，直接验证
    for s in online_devices():
        ok, ms = alive(s)
        if ok:
            log(f"  已在线可用: {s}  ({ms}ms)")
            return s

    # 2) 依次尝试候选地址
    for tgt in CANDIDATES:
        ip = tgt.split(":")[0]
        port = int(tgt.split(":")[1])
        if not port_open(ip, port, timeout=2.0):
            continue
        log(f"  端口开放，尝试连接 {tgt}")
        sh("connect", tgt)
        time.sleep(1.0)
        if tgt in online_devices():
            ok, ms = alive(tgt)
            if ok:
                log(f"  ✓ 连接成功 {tgt} ({ms}ms)")
                return tgt
            log(f"  ✗ 连上但 shell 不通 {tgt}")
    return None


def stick_port(serial) -> bool:
    """确保 adbd 固定 5555。"""
    cur = sh("-s", serial, "shell", "getprop service.adb.tcp.port")
    if cur.strip() == str(STICKY_PORT):
        log(f"  端口已固定: {cur.strip()}")
        return True
    log(f"  当前端口属性: {cur.strip()!r}，执行 tcpip {STICKY_PORT}")
    out = sh("-s", serial, "tcpip", str(STICKY_PORT), timeout=30)
    log(f"  tcpip 返回: {out}")
    time.sleep(2.5)
    return True


def measure_ping(n=10) -> dict:
    """测 n 次探活延迟。"""
    devs = online_devices()
    if not devs:
        return {"error": "无在线设备"}
    s = devs[0]
    samples = []
    for i in range(n):
        ok, ms = alive(s, timeout=20)
        if not ok:
            samples.append(None)
        else:
            samples.append(ms)
    good = [x for x in samples if x]
    return {
        "serial": s,
        "samples": samples,
        "min": min(good) if good else None,
        "max": max(good) if good else None,
        "avg": round(sum(good) / len(good)) if good else None,
        "fail": sum(1 for x in samples if not x),
    }


def save_config(serial):
    data = {
        "serial": serial,
        "ip": serial.split(":")[0] if ":" in serial else None,
        "port": int(serial.split(":")[1]) if ":" in serial else None,
        "sticky_port": STICKY_PORT,
        "connect_cmd": f"adb connect {serial}",
        "updated": time.strftime("%Y-%m-%d %H:%M:%S"),
        "notes": [
            "端口已用 adb tcpip 5555 固定，不会随机变化（设备重启才重置）",
            "mDNS 不可靠，请直接用上方的 connect_cmd",
            "无线延迟实测 150-1000ms，波动大；USB 更稳",
        ],
    }
    with open(CONFIG, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=1)
    return data


def once():
    log("=" * 60)
    s = connect_best()
    if not s:
        log("✗ 无法建立连接")
        log("  已尝试: " + ", ".join(CANDIDATES))
        log("  请确认手机无线调试开着，并告知当前端口（或插 USB）")
        return 1
    stick_port(s)
    cfg = save_config(s)
    log(f"✓ 已就绪: {cfg['connect_cmd']}")
    p = measure_ping(5)
    log(f"  延迟: {p.get('samples')}  (avg {p.get('avg')}ms)")
    log("=" * 60)
    return 0


def loop(interval=10):
    log("守护模式（Ctrl+C 退出），掉线自动重连")
    while True:
        try:
            devs = online_devices()
            ok_dev = None
            for s in devs:
                ok, ms = alive(s)
                if ok:
                    ok_dev = (s, ms)
                    break
            if not ok_dev:
                log("⚠ 掉线/无响应，尝试重连")
                if once() != 0:
                    time.sleep(interval)
                    continue
            else:
                s, ms = ok_dev
                if ms > 800:
                    log(f"⚠ 延迟偏高: {s} {ms}ms")
            time.sleep(interval)
        except KeyboardInterrupt:
            log("退出")
            return 0
        except Exception as e:
            log(f"异常: {e}")
            time.sleep(interval)


if __name__ == "__main__":
    if "--loop" in sys.argv:
        sys.exit(loop())
    if "--ping" in sys.argv:
        i = sys.argv.index("--ping")
        n = int(sys.argv[i + 1]) if len(sys.argv) > i + 1 else 10
        print(json.dumps(measure_ping(n), ensure_ascii=False, indent=1))
        sys.exit(0)
    sys.exit(once())
