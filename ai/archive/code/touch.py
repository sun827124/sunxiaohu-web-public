"""触控注入层 —— 决定这个 agent 能不能真的“打”游戏。

三条通道实测对比：
  A. adb shell input tap    每次起一个 shell 进程，约 80-120ms/次 → 不可用
  B. 常驻 adb shell 管道      省掉进程启动，只剩 input 二进制的 JVM 启动开销
  C. input motionevent      DOWN/MOVE/UP 分离，可做按住摇杆+拖动技能，是 MOBA 必需

关键：王者荣耀的摇杆和技能瞄准都是「按住并拖动」，A/B 的 tap/swipe 只能画固定轨迹。
所以核心是 C：把 DOWN/MOVE.../UP 拆开发，才能在按住期间读画面做闭环调整。
"""
from __future__ import annotations

import subprocess
import threading
import time


class TouchChannel:
    """常驻 shell 通道，所有事件走一条 adb shell，避免反复起进程。"""

    def __init__(self, serial: str | None = None):
        self.serial = serial
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", serial] if serial else []) + ["shell"],
            stdin=subprocess.PIPE,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
            bufsize=0,
        )
        self.sent = 0
        self._lock = threading.Lock()

    def _w(self, line: str) -> None:
        if self.proc.poll() is not None:
            raise RuntimeError("adb shell 已退出，需要重建通道")
        self.proc.stdin.write((line + "\n").encode())
        self.proc.stdin.flush()
        self.sent += 1

    # --- 基础 ---
    def down(self, x: int, y: int) -> None:
        self._w(f"input motionevent DOWN {int(x)} {int(y)}")

    def move(self, x: int, y: int) -> None:
        self._w(f"input motionevent MOVE {int(x)} {int(y)}")

    def up(self, x: int, y: int) -> None:
        self._w(f"input motionevent UP {int(x)} {int(y)}")

    def tap(self, x: int, y: int) -> None:
        self._w(f"input tap {int(x)} {int(y)}")

    def swipe(self, x1, y1, x2, y2, ms=200) -> None:
        self._w(f"input swipe {int(x1)} {int(y1)} {int(x2)} {int(y2)} {int(ms)}")

    def key(self, code) -> None:
        self._w(f"input keyevent {code}")

    def wait(self, sec: float) -> None:
        """让事件之间真正留出间隔（input 是异步的）。"""
        time.sleep(sec)

    def close(self) -> None:
        try:
            self.proc.stdin.close()
            self.proc.terminate()
        except Exception:
            pass


if __name__ == "__main__":
    import sys
    s = sys.argv[1] if len(sys.argv) > 1 else None
    ch = TouchChannel(s)
    time.sleep(0.5)

    # 测吞吐：连续发 N 个 motionevent，看多久灌完
    N = 200
    t0 = time.perf_counter()
    for i in range(N):
        ch.move(600 + (i % 40), 2000)
    dt = time.perf_counter() - t0
    print(f"pipe write: {N} events in {dt*1000:.0f}ms -> {N/dt:.0f} events/s")

    # 测端到端延迟：在空白桌面画点，看是否生效（用 getevent 不行，这里只测注入耗时可测部分）
    t0 = time.perf_counter()
    ch.down(630, 1400); ch.wait(0.02)
    for i in range(10):
        ch.move(630 + i * 8, 1400); ch.wait(0.016)
    ch.up(710, 1400)
    dt = time.perf_counter() - t0
    print(f"drag gesture (12 events): {dt*1000:.0f}ms total")

    ch.close()
