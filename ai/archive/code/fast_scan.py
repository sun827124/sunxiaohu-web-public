"""并发端口扫描 —— 找出手机当前的 adb 监听端口。

【为什么需要这个】
实测情况：手机 ping 通（网络正常），无线调试也开着，
但 `adb mdns services` 返回空 → mDNS 发现失效。
此时唯一的办法是直接扫端口。

【为什么之前扫得慢】
单线程 + 每个端口等 1.2 秒超时 → 扫 15000 个端口要几小时。
改用并发（200 线程）+ 0.08 秒超时 → 15000 个端口约 15-30 秒。

【adb 无线调试端口范围】
Android 11+ 的无线调试端口通常是随机高位端口（3xxxx-4xxxx），
但 adbd 也可能监听 5555（adb tcpip 过）或 5037。
"""
from __future__ import annotations

import socket
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed

TARGET_IP = sys.argv[1] if len(sys.argv) > 1 else "192.168.1.124"
PORTS = list(range(30000, 50000)) + [5555, 5037, 7555, 16448, 5554]
TIMEOUT = 0.08
WORKERS = 240


def probe(port: int) -> int | None:
    s = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    s.settimeout(TIMEOUT)
    try:
        if s.connect_ex((TARGET_IP, port)) == 0:
            return port
    except Exception:
        pass
    finally:
        try:
            s.close()
        except Exception:
            pass
    return None


def main():
    print(f"扫描 {TARGET_IP}  端口 {PORTS[0]}-{PORTS[-1]}  "
          f"共 {len(PORTS)} 个  并发 {WORKERS}", flush=True)
    t0 = time.time()
    found = []
    done = 0
    with ThreadPoolExecutor(max_workers=WORKERS) as ex:
        futs = {ex.submit(probe, p): p for p in PORTS}
        for f in as_completed(futs):
            done += 1
            r = f.result()
            if r is not None:
                found.append(r)
                print(f"  ★ 开放端口: {r}", flush=True)
            if done % 4000 == 0:
                el = time.time() - t0
                print(f"  进度 {done}/{len(PORTS)}  {el:.0f}s  "
                      f"已找到 {found}", flush=True)
    el = time.time() - t0
    print(f"\n扫描完成 {el:.0f}s", flush=True)
    if found:
        print(f"开放端口: {sorted(found)}", flush=True)
        print("\n尝试连接…", flush=True)
        import subprocess
        for p in sorted(found):
            tgt = f"{TARGET_IP}:{p}"
            out = subprocess.run(["adb", "connect", tgt],
                                 capture_output=True, timeout=20)
            print(f"  {tgt} -> "
                  f"{out.stdout.decode('utf-8','replace').strip()}", flush=True)
    else:
        print("未找到开放端口。可能原因：", flush=True)
        print("  1. 无线调试实际已关闭（请再确认手机开发者选项）", flush=True)
        print("  2. 手机与电脑不在同一网段", flush=True)
        print("  3. 手机防火墙/路由器 AP 隔离阻止了入站连接", flush=True)


if __name__ == "__main__":
    main()
