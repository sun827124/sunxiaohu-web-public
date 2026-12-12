"""clean_and_verify.py —— 清掉残留 screenrecord，重启看板，再验画面是否随操作更新。

背景：我这一轮为了测链路，手动跑了好几次
      `adb exec-out screenrecord ...`，设备端编码器很可能被占着
      （已知报错：another screenrecord is running）。
      这会让 phone_server 的常驻流拿不到帧 —— 表现出来就是"画面卡死不更新"，
      很容易被误判成"设计有问题"。

流程：
  1. 杀掉所有 adb screenrecord 客户端 + 设备端 screenrecord 进程
  2. 重启 phone_server
  3. 等首帧
  4. 发一次 HOME，连续采样，看画面是否跟着变
"""
from __future__ import annotations

import hashlib
import json
import subprocess
import time
import urllib.request

SERIAL = "192.168.1.124:5555"
BASE = "http://127.0.0.1:8771"


def ps(cmd):
    p = subprocess.run(["powershell", "-NoProfile", "-Command", cmd],
                       capture_output=True, text=True, timeout=90)
    return (p.stdout or "") + (p.stderr or "")


def adb(*a, t=30):
    try:
        p = subprocess.run(["adb", "-s", SERIAL, *a], capture_output=True, timeout=t)
        return p.stdout.decode("utf-8", "replace").strip()
    except subprocess.TimeoutExpired:
        return "<TIMEOUT>"


def frame():
    try:
        with urllib.request.urlopen(BASE + "/api/frame?t=" + str(time.time()),
                                    timeout=12) as r:
            if r.status == 204:
                return None
            b = r.read()
        return b if len(b) > 100 else None
    except Exception:
        return None


def post(payload):
    req = urllib.request.Request(BASE + "/api/input",
                                data=json.dumps(payload).encode(),
                                headers={"Content-Type": "application/json"},
                                method="POST")
    try:
        with urllib.request.urlopen(req, timeout=30) as r:
            return json.loads(r.read())
    except Exception as e:
        return {"ok": False, "err": str(e)}


def main():
    print("== 1. 清理残留 screenrecord ==")
    print(ps("Get-CimInstance Win32_Process -Filter \"Name='adb.exe'\" | "
             "Where-Object { $_.CommandLine -like '*screenrecord*' } | "
             "ForEach-Object { Stop-Process -Id $_.ProcessId -Force; "
             "'killed adb ' + $_.ProcessId }"))
    print("  设备端:", adb("shell", "pkill -f screenrecord; sleep 1; "
                            "ps -A | grep -c screenrecord || true"))
    time.sleep(2)

    print("\n== 2. 重启 phone_server ==")
    print(ps("Get-CimInstance Win32_Process -Filter \"Name='python.exe'\" | "
             "Where-Object { $_.CommandLine -like '*phone_server.py*' } | "
             "ForEach-Object { Stop-Process -Id $_.ProcessId -Force }"))
    time.sleep(3)
    subprocess.run(["powershell", "-NoProfile", "-ExecutionPolicy", "Bypass",
                    "-File", r"D:\王者荣耀AI训练\hok-bot\start_all.ps1"],
                   capture_output=True, timeout=180)

    print("\n== 3. 等首帧（最多 90 秒）==")
    t0 = time.time()
    f = None
    while time.time() - t0 < 90:
        f = frame()
        if f:
            break
        time.sleep(3)
    print(f"  首帧 {'拿到 ' + str(len(f)) + ' 字节' if f else '超时'}"
          f"  用时 {time.time()-t0:.0f}s")
    if not f:
        print("  首帧拿不到，后面无法测")
        return 1

    print("\n== 4. 静止时画面是否更新（5 次）==")
    hashes = []
    for i in range(5):
        b = frame()
        h = hashlib.sha256(b).hexdigest()[:10] if b else "none"
        hashes.append(h)
        print(f"  #{i} {len(b) if b else 0:6d} B  {h}")
        time.sleep(1.2)
    static_unique = len(set(hashes))

    print("\n== 5. 发 HOME 后画面是否更新（10 次）==")
    r = post({"kind": "key", "code": 3})
    print("  HOME:", r)
    hashes2 = []
    for i in range(10):
        b = frame()
        h = hashlib.sha256(b).hexdigest()[:10] if b else "none"
        hashes2.append(h)
        print(f"  #{i} {len(b) if b else 0:6d} B  {h}")
        time.sleep(0.9)
    after_unique = len(set(hashes2))

    print("\n== 6. 判定 ==")
    print(f"  静止时不同帧 {static_unique}/5   操作后不同帧 {after_unique}/10")
    if after_unique >= 3:
        print("  ✓ 操作后画面会更新 —— 远程操控页面可用")
    elif static_unique >= 3 and after_unique >= 3:
        print("  ✓ 画面持续更新（流正常）")
    else:
        print("  ✗ 画面不随操作更新。需要在页面上做「操作后强刷」兜底：")
        print("     操作 → 等 1.5s → 重新取流（重启 screenrecord）")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
