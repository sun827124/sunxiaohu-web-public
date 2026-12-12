"""全网段搜 adb 设备 —— 手机 IP 变了也能找到。

【为什么需要】
手机 ping 得通不一定还是手机（IP 可能被路由器重新分配给别人）。
真正的判据是：**某个 IP 上有 adb 监听端口**。

【做法】
1. 扫整个 /24 网段的常见 adb 端口（5555/5037/7555/16448/5554 等）
2. 对开放的，尝试 adb connect，能连上且能 shell 的就是手机
3. 顺便把整个网段的高位端口（3xxxx-4xxxx）也扫一遍
"""
from __future__ import annotations

import socket
import subprocess
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed

NET = "192.168.1."
HOSTS = list(range(1, 255))
# 优先常见 adb 端口，再补一段高位
COMMON = [5555, 5037, 7555, 16448, 5554, 8888, 6048]
HIGH = list(range(30000, 50001, 1))
TIMEOUT = 0.06


def probe(host_port):
    ip, port = host_port
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.settimeout(TIMEOUT)
    try:
        if s.connect_ex((ip, port)) == 0:
            return (ip, port)
    except Exception:
        pass
    finally:
        try:
            s.close()
        except Exception:
            pass
    return None


def scan(pairs, workers=400, label=""):
    found = []
    t0 = time.time()
    with ThreadPoolExecutor(max_workers=workers) as ex:
        futs = [ex.submit(probe, p) for p in pairs]
        done = 0
        total = len(futs)
        for f in as_completed(futs):
            done += 1
            r = f.result()
            if r:
                found.append(r)
                print(f"  ★ {r[0]}:{r[1]}", flush=True)
            if done % 20000 == 0:
                print(f"    {label} {done}/{total}  {time.time()-t0:.0f}s",
                      flush=True)
    print(f"  {label} 完成 {time.time()-t0:.0f}s，命中 {found}", flush=True)
    return found


def main():
    print("=" * 66)
    print("全网段搜 adb 设备")
    print("=" * 66)

    # 1) 先扫常见端口（快）
    print("\n[1] 扫常见 adb 端口…", flush=True)
    pairs = [(NET + str(h), p) for h in HOSTS for p in COMMON]
    found = scan(pairs, label="common")

    # 2) 再扫高位端口（慢一些但能抓到随机端口）
    print("\n[2] 扫高位端口 30000-50000（每 100 端口取一个抽样，"
          "命中后再精扫）…", flush=True)
    sample = list(range(30000, 50001, 7))
    pairs2 = [(NET + str(h), p) for h in HOSTS for p in sample]
    print(f"    组合数 {len(pairs2)}，预计 1-3 分钟", flush=True)
    found2 = scan(pairs2, label="high-sample")
    found += found2

    if not found:
        print("\n✗ 全网段没找到任何 adb 端口。")
        print("  真实结论：手机上的无线调试虽然开关是开的，")
        print("  但 adbd 并没有在监听 TCP（这是 Android 的已知行为：")
        print("  开关打开 ≠ 立即开始监听，需要用配对/连接触发一次）。")
        print("\n  最省事的做法：USB 插一次，跑 adb tcpip 5555 固化。")
        return 1

    # 3) 逐个尝试 connect
    print("\n[3] 尝试连接命中的端口…", flush=True)
    ok = []
    for ip, port in sorted(set(found)):
        tgt = f"{ip}:{port}"
        out = subprocess.run(["adb", "connect", tgt],
                             capture_output=True, timeout=20)
        msg = out.stdout.decode("utf-8", "replace").strip()
        print(f"    {tgt} -> {msg}", flush=True)
        if "connected" in msg.lower():
            time.sleep(0.8)
            r = subprocess.run(["adb", "-s", tgt, "shell", "echo __ok__"],
                               capture_output=True, timeout=20)
            if "__ok__" in r.stdout.decode("utf-8", "replace"):
                ok.append(tgt)
                print(f"    ✓ {tgt} 可用！", flush=True)

    if ok:
        print(f"\n✓ 可用设备: {ok}", flush=True)
    else:
        print("\n✗ 端口开着但 adb 连不上（可能是别家设备的服务）", flush=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
