"""真机摇杆控制 —— 用 input swipe 实现持续拖动（无需 root）。

【关键发现（推翻之前结论）】
之前认为真机只能 8-15 tap/s，做不了摇杆。实测发现：
  `input swipe x1 y1 x2 y2 DURATION` 内部会**按 duration 全程插值发送 ABS_MT_MOVE 事件**，
  且总耗时 ≈ duration + 固定开销（1000ms→1124ms, 2000ms→2112ms, 3000ms→3127ms）。
这意味着：
  · 一条 swipe 就能产生持续 3 秒的拖动 → 摇杆按住走位完全可行
  · 起点=终点时是「原地按住」→ 可用于蓄力/长按技能
  · 一条 shell 里链式多条 swipe → 连续变向走位

【能力对比（真机，无 root，SELinux enforcing）】
  点击        1 次 ~136ms           → 8 tap/s
  连续拖动    单条 swipe 可达 3s+   → 摇杆可用
  原地长按    起点=终点 + duration  → 蓄力可用
  技能瞄准    短 swipe 180-300ms    → 可做方向施法

【坐标系（已实测确认，勿再搞错）】
截图帧缓冲 = 横屏 2800x1260。
`input tap/swipe` 用的**就是这套横屏坐标**，不需要转置。
证据：`input tap 1176 914` 精确点中大厅「对战」按钮（该按钮在截图里就在
x=1176/2800、y=914/1260 处）。
`wm size` 报的 1260x2800 是竖屏原生声明值，与实际注入坐标系无关。
（早期版本误加了转置映射，导致所有触控点空，已修。）
"""
from __future__ import annotations

import os
import subprocess
import time

# 统一连接策略：HOK_SERIAL 显式指定 > 默认无线（当前 Redmi）
SERIAL = os.environ.get("HOK_SERIAL", "192.168.1.124:5555")

SCR_W, SCR_H = 2800, 1260     # 横屏画面 = input 坐标系


def landscape_to_native(lx: int, ly: int) -> tuple[int, int]:
    """横屏坐标 → input 坐标。二者同一套，原样返回。"""
    return int(lx), int(ly)


def sh(cmd: str, timeout: float = 60.0) -> str:
    p = subprocess.run(["adb", "-s", SERIAL, "shell", cmd],
                       capture_output=True, timeout=timeout)
    return p.stdout.decode("utf-8", "replace").strip()


class PhoneTouch:
    """真机触控：用 swipe 实现拖动/长按，用 tap 实现点按。"""

    def __init__(self, serial=SERIAL):
        self.serial = serial

    def _run(self, cmd: str, timeout=60.0):
        t0 = time.perf_counter()
        subprocess.run(["adb", "-s", self.serial, "shell", cmd],
                       capture_output=True, timeout=timeout)
        return (time.perf_counter() - t0) * 1000

    def tap(self, lx: int, ly: int) -> float:
        """横屏坐标点按。"""
        nx, ny = landscape_to_native(lx, ly)
        return self._run(f"input tap {nx} {ny}")

    def drag(self, lx1: int, ly1: int, lx2: int, ly2: int, ms: int = 300) -> float:
        """横屏坐标拖动（持续按住并移动）。"""
        n1 = landscape_to_native(lx1, ly1)
        n2 = landscape_to_native(lx2, ly2)
        return self._run(f"input swipe {n1[0]} {n1[1]} {n2[0]} {n2[1]} {ms}")

    def hold(self, lx: int, ly: int, ms: int = 800) -> float:
        """横屏坐标原地长按。"""
        nx, ny = landscape_to_native(lx, ly)
        return self._run(f"input swipe {nx} {ny} {nx} {ny} {ms}")

    def drag_chain(self, pts: list[tuple[int, int]], ms_each: int = 250) -> float:
        """链式拖动：依次经过多个点，模拟连续变向走位。"""
        cmds = []
        for i in range(len(pts) - 1):
            a = landscape_to_native(*pts[i])
            b = landscape_to_native(*pts[i + 1])
            cmds.append(f"input swipe {a[0]} {a[1]} {b[0]} {b[1]} {ms_each}")
        return self._run("; ".join(cmds), timeout=60 + len(cmds) * 5)


if __name__ == "__main__":
    import sys
    t = PhoneTouch()
    print(f"input 坐标 = 横屏画面坐标 = {SCR_W}x{SCR_H}（同一套，无转置）\n")

    # 摇杆：左下角中心大约在横屏 (330, 1090)
    JOY = (330, 1090)
    tests = [
        ("原地长按 800ms（蓄力）", lambda: t.hold(*JOY, ms=800)),
        ("向右拖 300ms（走位）", lambda: t.drag(JOY[0], JOY[1], JOY[0] + 250, JOY[1], 300)),
        ("向上拖 500ms", lambda: t.drag(JOY[0], JOY[1], JOY[0], JOY[1] - 250, 500)),
        ("长拖 1500ms（持续移动）", lambda: t.drag(JOY[0], JOY[1], JOY[0] + 300, JOY[1], 1500)),
    ]
    for label, fn in tests:
        ms = fn()
        print(f"  {label:32s} {ms:7.0f} ms")

    print("\n链式变向（3 段）:")
    ms = t.drag_chain([JOY, (JOY[0] + 200, JOY[1]), (JOY[0] + 200, JOY[1] - 200),
                       (JOY[0], JOY[1] - 200)], ms_each=250)
    print(f"  连续变向 3 段: {ms:.0f} ms")
