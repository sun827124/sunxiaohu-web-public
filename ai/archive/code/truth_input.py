"""truth_input.py —— 地面真值：`adb input` 到底有没有改变手机画面。

不看 h264 流（它可能卡），而是：
  1. 手机本地 screencap 写文件（只要 1 秒，不走网络）
  2. 发一次 input
  3. 再 screencap 写文件
  4. 把两张图拉回来比差异

这样能彻底分清：
  · 输入没生效       → 两张图一样
  · 输入生效但流卡住 → 两张图不同，但 /api/frame 不变

注意：只拉回**缩略后的**图，避免 158KB × 2 在 10KB/s 链路上等半天。
做法是在设备上用 `screencap` 后立刻用 python 端处理——
但设备没有 PIL。所以直接拉回两张 PNG（各约 160KB），链路慢就只能等。
为省时间，只比一次。
"""
from __future__ import annotations

import hashlib
import subprocess
import sys
import time

import cv2
import numpy as np

SERIAL = "192.168.1.124:5555"
DEV_PNG = "/data/local/tmp/t.png"


def adb(*a, t=120, binary=False):
    try:
        p = subprocess.run(["adb", "-s", SERIAL, *a],
                           capture_output=True, timeout=t)
        return (p.stdout if binary else p.stdout.decode("utf-8", "replace"))
    except subprocess.TimeoutExpired:
        return b"" if binary else "<TIMEOUT>"


def shot_to_dev():
    """设备本地截图（不走网络），返回耗时。"""
    t0 = time.time()
    adb("shell", f"screencap -p {DEV_PNG}", t=60)
    return time.time() - t0


def pull_png():
    """把设备上的 png 拉回来，返回 ndarray 或 None。"""
    data = adb("exec-out", "cat", DEV_PNG, t=180, binary=True)
    if not data or len(data) < 500:
        return None, len(data)
    img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
    return img, len(data)


def main():
    print("== 1. 设备本地截图（基线）==")
    t = shot_to_dev()
    print(f"  耗时 {t:.2f}s")
    a, n1 = pull_png()
    if a is None:
        print(f"  拉取失败，收到 {n1} 字节")
        return 1
    print(f"  拉回 {n1/1024:.0f} KB, shape={a.shape}, "
          f"sha={hashlib.sha256(a.tobytes()).hexdigest()[:12]}")

    print("\n== 2. 发一次真实 input（下拉通知栏：从顶滑到底）==")
    t0 = time.time()
    out = adb("shell", "input swipe 540 30 540 1800 300", t=60)
    print(f"  input 耗时 {time.time()-t0:.2f}s  out={out!r}")
    time.sleep(1.2)

    print("\n== 3. 再截图并比较 ==")
    t = shot_to_dev()
    print(f"  耗时 {t:.2f}s")
    b, n2 = pull_png()
    if b is None:
        print(f"  拉取失败，收到 {n2} 字节")
        return 1
    print(f"  拉回 {n2/1024:.0f} KB, shape={b.shape}, "
          f"sha={hashlib.sha256(b.tobytes()).hexdigest()[:12]}")

    if a.shape != b.shape:
        print("\n  尺寸不同 → 输入确实改变了画面")
        return 0

    ga = cv2.cvtColor(a, cv2.COLOR_BGR2GRAY).astype(np.int16)
    gb = cv2.cvtColor(b, cv2.COLOR_BGR2GRAY).astype(np.int16)
    d = np.abs(ga - gb)
    ratio = float((d > 12).mean())
    print(f"\n== 4. 差异 ==")
    print(f"  变化像素比例 {ratio:.4f}   平均差 {d.mean():.2f}   最大差 {d.max()}")

    print("\n== 5. 判定 ==")
    if ratio > 0.01:
        print("  ✓ input 生效（画面确实变了）")
        print("  ⇒ 如果 /api/frame 没跟着变，问题在 h264 流，不在输入")
    else:
        print("  ✗ input 没有改变画面")
        print("  ⇒ 检查：屏幕是否息屏 / 是否有遮挡 / 前台是否是锁屏")

    # 保存下来人工看一眼
    cv2.imwrite("_truth_a.png", a)
    cv2.imwrite("_truth_b.png", b)
    print("\n  已保存 _truth_a.png / _truth_b.png")
    return 0


if __name__ == "__main__":
    sys.exit(main())
