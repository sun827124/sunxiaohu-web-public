"""probe_stream_freshness.py —— 画面到底是"真的在更新"还是"卡在旧帧"。

远程操控能不能用，取决于点完之后画面能否尽快反映结果。
如果 h264 流在静止时停止产帧、点完之后也不恢复，那这个页面就没法用。

测法：连续 20 次抓 /api/frame（间隔 0.5s），打印每次的字节数和哈希，
看画面是否变化；中途插入一次 HOME 键，观察变化发生在第几帧之后。
"""
from __future__ import annotations

import hashlib
import json
import time
import urllib.request

BASE = "http://127.0.0.1:8771"


def frame():
    t0 = time.time()
    with urllib.request.urlopen(BASE + "/api/frame?t=" + str(time.time()),
                                timeout=15) as r:
        if r.status == 204:
            return None, time.time() - t0
        b = r.read()
    return b, time.time() - t0


def post(payload):
    req = urllib.request.Request(BASE + "/api/input",
                                data=json.dumps(payload).encode(),
                                headers={"Content-Type": "application/json"},
                                method="POST")
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read())


def main():
    last = None
    seen_hashes = set()
    changes = []
    print("index  bytes   fetch_ms  changed")
    for i in range(20):
        if i == 6:
            print("  >>> 发 HOME 键")
            post({"kind": "key", "code": 3})
        if i == 13:
            print("  >>> 发 下拉滑动")
            post({"kind": "swipe", "x1": 240, "y1": 4, "x2": 240, "y2": 170,
                  "ms": 300})
        b, dt = frame()
        if b is None:
            print(f"{i:5d}  <204>   {dt * 1000:7.0f}")
            time.sleep(0.5)
            continue
        h = hashlib.sha256(b).hexdigest()[:12]
        changed = "-" if last is None else ("YES" if h != last else "no")
        if last is not None and h != last:
            changes.append(i)
        seen_hashes.add(h)
        last = h
        print(f"{i:5d}  {len(b):6d}   {dt * 1000:7.0f}   {changed}")
        time.sleep(0.5)

    print(f"\n不同帧数量: {len(seen_hashes)} / 20")
    print(f"变化发生在第 {changes} 次取样")
    print("\n判定:")
    if len(seen_hashes) >= 3:
        print("  ✓ 画面会随操作更新 —— 远程操控可用")
    else:
        print("  ✗ 画面几乎不变 —— h264 流在静止时停帧，需重启流或改用按需截图")


if __name__ == "__main__":
    main()
