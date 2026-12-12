"""test_contention.py —— 验证「常驻 screenrecord 抢占 adb 带宽」这个假设。

现在的现象：32KB 传输只要 4KB/s，screencap 要 20 秒 —— 比对接文档记的 0.14MB/s
差 30 倍。唯一的大变量是：phone_server 一直在跑 screenrecord 常驻流。

做法：
  A. 流在跑时，测 32KB 传输
  B. 停掉 phone_server（含 screenrecord），同样测 32KB
  C. 恢复 phone_server
对比 A 与 B。若 B 快得多，假设成立。
"""
from __future__ import annotations

import statistics
import subprocess
import time

SERIAL = "192.168.1.124:5555"


def adb(*a, t=60, binary=False):
    try:
        p = subprocess.run(["adb", "-s", SERIAL, *a], capture_output=True, timeout=t)
        return (p.stdout if binary else p.stdout.decode("utf-8", "replace"))
    except subprocess.TimeoutExpired:
        return b"" if binary else "<TIMEOUT>"


def tx(kb=32, n=3):
    path = f"/data/local/tmp/b{kb}"
    adb("shell", f"dd if=/dev/urandom of={path} bs=1024 count={kb}", t=60)
    out = []
    for i in range(n):
        t0 = time.time()
        data = adb("exec-out", "cat", path, t=200, binary=True)
        dt = time.time() - t0
        if not data:
            out.append(0.0)
            continue
        out.append(len(data) / 1024 / dt)
        time.sleep(0.8)
    return out


def screencap_ms():
    t0 = time.time()
    d = adb("exec-out", "screencap", "-p", t=200, binary=True)
    return (time.time() - t0) * 1000, len(d)


def ps_cmd():
    p = subprocess.run(
        ["powershell", "-NoProfile", "-Command",
         "Get-CimInstance Win32_Process -Filter \"Name='python.exe'\" | "
         "Where-Object { $_.CommandLine -like '*phone_server.py*' } | "
         "ForEach-Object { $_.ProcessId }"],
        capture_output=True, text=True, timeout=60)
    return [int(x) for x in p.stdout.split() if x.strip().isdigit()]


def kill_phone():
    ids = ps_cmd()
    for i in ids:
        subprocess.run(["powershell", "-NoProfile", "-Command",
                        f"Stop-Process -Id {i} -Force"], capture_output=True,
                       timeout=30)
    return ids


def start_phone():
    subprocess.run(
        ["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass", "-File",
         r"D:\王者荣耀AI训练\hok-bot\start_all.ps1"],
        capture_output=True, text=True, timeout=180)


def main():
    print("== A. phone_server（含 screenrecord 常驻流）在跑 ==")
    pids = ps_cmd()
    print("  phone_server pids:", pids)
    a = tx(32)
    print(f"  32KB: {[round(x,1) for x in a]} KB/s  中位 {statistics.median(a):.1f}")
    ms, n = screencap_ms()
    print(f"  screencap: {ms/1000:.1f}s  {n/1024:.0f} KB")

    print("\n== B. 停掉 phone_server 后 ==")
    killed = kill_phone()
    print("  killed:", killed)
    time.sleep(4)
    b = tx(32)
    print(f"  32KB: {[round(x,1) for x in b]} KB/s  中位 {statistics.median(b):.1f}")
    ms2, n2 = screencap_ms()
    print(f"  screencap: {ms2/1000:.1f}s  {n2/1024:.0f} KB")
    ms3, n3 = screencap_ms()
    print(f"  screencap(2): {ms3/1000:.1f}s  {n3/1024:.0f} KB")

    print("\n== C. 恢复 phone_server ==")
    start_phone()
    time.sleep(25)
    print("  pids now:", ps_cmd())

    ma = statistics.median(a) if a else 0
    mb = statistics.median(b) if b else 0
    print("\n== 结论 ==")
    print(f"  有流 {ma:.1f} KB/s  →  无流 {mb:.1f} KB/s  "
          f"（{mb/max(ma,0.01):.1f}×）")
    if mb > ma * 3:
        print("  ✓ 假设成立：常驻 screenrecord 占满了 adb 带宽，")
        print("     其它命令被饿死。远程操控必须与常驻流二选一，")
        print("     或改成'按需取流'（有操作才开）。")
    else:
        print("  ✗ 不是流抢占；瓶颈在无线链路本身。")


if __name__ == "__main__":
    main()
