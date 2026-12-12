"""直写 evdev 的触控注入器 —— 绕开 `input` 命令每事件 100ms 的 JVM 开销。

原理：/dev/input/event6 ("vivo_ts") 的 ABS_MT_POSITION_X/Y 量程是 12599x27999
（即 10 倍于 1260x2800 屏幕像素），所以要乘 10。shell 用户已属 input 组，
/dev/input/event6 是 root:input 660，可直接写。

协议（MT type B，slot 制）：
    EV_ABS  ABS_MT_SLOT  <slot>
    EV_ABS  ABS_MT_TRACKING_ID  <id>   # 按下时给唯一 id
    EV_ABS  ABS_MT_POSITION_X   <x*10>
    EV_ABS  ABS_MT_POSITION_Y   <y*10>
    EV_SYN  SYN_REPORT          0
抬起：TRACKING_ID = -1 再 SYN_REPORT。

常量：EV_SYN=0 EV_ABS=3 EV_KEY=1；SYN_REPORT=0；
       ABS_MT_SLOT=0x2f ABS_MT_TOUCH_MAJOR=0x30 ABS_MT_TOUCH_MINOR=0x31
       ABS_MT_POSITION_X=0x35 ABS_MT_POSITION_Y=0x36 ABS_MT_TRACKING_ID=0x39
       BTN_TOUCH=0x14a  EV_KEY
"""
from __future__ import annotations

import subprocess
import sys
import threading
import time

EV_SYN, EV_KEY, EV_ABS = 0, 1, 3
SYN_REPORT = 0
ABS_MT_SLOT = 0x2F
ABS_MT_TOUCH_MAJOR = 0x30
ABS_MT_TOUCH_MINOR = 0x31
ABS_MT_POSITION_X = 0x35
ABS_MT_POSITION_Y = 0x36
ABS_MT_TRACKING_ID = 0x39
BTN_TOUCH = 0x14A

SCALE = 10  # 12599 / 1260 ≈ 10.0


class EvdevTouch:
    """通过一条常驻 adb shell 往 /dev/input/event6 写事件。"""

    DEV = "/dev/input/event6"

    def __init__(self, serial: str | None = None):
        self.serial = serial
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", serial] if serial else []) + ["shell"],
            stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, bufsize=0,
        )
        self._next_id = 100
        self._slots: dict[int, int] = {}
        self._lock = threading.Lock()
        self.events_sent = 0
        self._batch: list[str] = []
        self._batching = False

    # ---------- 原始写 ----------
    def _w(self, t: int, c: int, v: int) -> None:
        line = f"sendevent {self.DEV} {t} {c} {v}"
        if self._batching:
            self._batch.append(line)
        else:
            self.proc.stdin.write((line + "\n").encode())
            self.proc.stdin.flush()
        self.events_sent += 1

    def _flush(self) -> None:
        if self._batch:
            self.proc.stdin.write(("\n".join(self._batch) + "\n").encode())
            self.proc.stdin.flush()
            self._batch.clear()

    def begin_batch(self) -> None:
        self._batching = True

    def end_batch(self) -> None:
        self._batching = False
        self._flush()

    def syn(self) -> None:
        self._w(EV_SYN, SYN_REPORT, 0)

    # ---------- 手势 ----------
    def down(self, x: int, y: int, slot: int = 0, syn: bool = True) -> None:
        tid = self._next_id
        self._next_id += 1
        self._slots[slot] = tid
        self._w(EV_ABS, ABS_MT_SLOT, slot)
        self._w(EV_ABS, ABS_MT_TRACKING_ID, tid)
        self._w(EV_ABS, ABS_MT_POSITION_X, int(x) * SCALE)
        self._w(EV_ABS, ABS_MT_POSITION_Y, int(y) * SCALE)
        self._w(EV_ABS, ABS_MT_TOUCH_MAJOR, 6)
        self._w(EV_KEY, BTN_TOUCH, 1)
        if syn:
            self.syn()

    def move(self, x: int, y: int, slot: int = 0, syn: bool = True) -> None:
        self._w(EV_ABS, ABS_MT_SLOT, slot)
        self._w(EV_ABS, ABS_MT_POSITION_X, int(x) * SCALE)
        self._w(EV_ABS, ABS_MT_POSITION_Y, int(y) * SCALE)
        if syn:
            self.syn()

    def up(self, slot: int = 0, syn: bool = True) -> None:
        self._w(EV_ABS, ABS_MT_SLOT, slot)
        self._w(EV_ABS, ABS_MT_TRACKING_ID, -1)
        if slot == 0:
            self._w(EV_KEY, BTN_TOUCH, 0)
        if syn:
            self.syn()
        self._slots.pop(slot, None)

    # ---------- 组合 ----------
    def tap(self, x: int, y: int, hold_ms: int = 40) -> None:
        self.begin_batch()
        self.down(x, y)
        self.end_batch()
        if hold_ms:
            time.sleep(hold_ms / 1000.0)
        self.begin_batch()
        self.up()
        self.end_batch()

    def drag(self, pts: list[tuple[int, int]], step_delay: float = 0.012) -> None:
        """按下 -> 依次移动 -> 抬起。pts[0] 是落点。"""
        self.begin_batch()
        self.down(*pts[0])
        self.end_batch()
        for p in pts[1:]:
            time.sleep(step_delay)
            self.begin_batch()
            self.move(*p)
            self.end_batch()
        time.sleep(step_delay)
        self.begin_batch()
        self.up()
        self.end_batch()

    def close(self) -> None:
        try:
            self.proc.stdin.close()
            self.proc.terminate()
        except Exception:
            pass


def bench(serial: str | None, n: int = 50) -> None:
    t = EvdevTouch(serial)
    time.sleep(0.4)
    # 单事件批（最坏情况）
    t0 = time.perf_counter()
    for i in range(n):
        t.begin_batch(); t.move(600 + i, 1400); t.end_batch()
    dt = time.perf_counter() - t0
    print(f"1-event batches: {n} in {dt*1000:.0f}ms -> {n/dt:.0f}/s (每事件 {dt/n*1000:.1f}ms)")

    # 整批一个手势
    t0 = time.perf_counter()
    t.begin_batch()
    t.down(630, 1400)
    for i in range(n):
        t.move(630 + i, 1400)
    t.up()
    t.end_batch()
    dt = time.perf_counter() - t0
    total_ev = t.events_sent
    print(f"batched gesture: {n+2} moves in {dt*1000:.0f}ms -> {dt/n*1000:.1f}ms/move")
    t.close()


if __name__ == "__main__":
    serial = sys.argv[1] if len(sys.argv) > 1 else None
    bench(serial)
