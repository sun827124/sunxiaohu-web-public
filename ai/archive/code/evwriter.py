"""二进制直写 /dev/input/event6 —— 真正的低延迟触控注入。

背景：`sendevent` 每发一个事件要 fork 一个进程，Android 上约 30-80ms，
一次拖拽 20 个事件就是 1 秒多，完全不能打游戏。
解法：在主机端把 struct input_event 打包成二进制，一次性 cat 进设备节点。

struct input_event (arm64) = 24 字节：
    struct timeval { __kernel_time64_t tv_sec; __kernel_suseconds_t tv_usec; }  # 8+8
    __u16 type;  __u16 code;  __s32 value;                                      # 2+2+4
内核忽略时间戳（填 0 即可）。

权限：shell 用户在 input 组，/dev/input/event6 是 root:input 0660 → 可写。
"""
from __future__ import annotations

import struct
import subprocess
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

FMT = "<qqHHi"          # 24 bytes
EV_SIZE = struct.calcsize(FMT)
SCALE_X = 10            # 12599 / 1260
SCALE_Y = 10            # 27999 / 2800


def ev(t: int, c: int, v: int) -> bytes:
    return struct.pack(FMT, 0, 0, t, c, v)


class EventWriter:
    """保持一条 `cat > /dev/input/event6`，按帧(带结束 SYN)写入，支持多指。"""

    DEV = "/dev/input/event6"

    def __init__(self, serial: str | None = None):
        self.serial = serial
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", serial] if serial else []) + ["shell", f"cat > {self.DEV}"],
            stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, bufsize=0,
        )
        self._next_id = 1
        self._slots: dict[int, bool] = {}
        self._lock = threading.Lock()
        self.frames = 0

    # ---------- 底层 ----------
    def write(self, data: bytes) -> None:
        if not data:
            return
        with self._lock:
            try:
                self.proc.stdin.write(data)
                self.proc.stdin.flush()
            except (BrokenPipeError, ValueError):
                self.restart()
                self.proc.stdin.write(data)
                self.proc.stdin.flush()
        self.frames += 1

    def restart(self) -> None:
        try:
            self.proc.kill()
        except Exception:
            pass
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", self.serial] if self.serial else []) + ["shell", f"cat > {self.DEV}"],
            stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, bufsize=0,
        )

    def alive(self) -> bool:
        return self.proc.poll() is None

    # ---------- 单指 ----------
    def down(self, x: int, y: int, slot: int = 0) -> None:
        tid = self._next_id
        self._next_id += 1
        self._slots[slot] = True
        self.write(b"".join([
            ev(EV_ABS, ABS_MT_SLOT, slot),
            ev(EV_ABS, ABS_MT_TRACKING_ID, tid),
            ev(EV_ABS, ABS_MT_POSITION_X, int(x) * SCALE_X),
            ev(EV_ABS, ABS_MT_POSITION_Y, int(y) * SCALE_Y),
            ev(EV_ABS, ABS_MT_TOUCH_MAJOR, 6),
            ev(EV_ABS, ABS_MT_TOUCH_MINOR, 6),
            ev(EV_KEY, BTN_TOUCH, 1),
            ev(EV_SYN, SYN_REPORT, 0),
        ]))

    def move(self, x: int, y: int, slot: int = 0) -> None:
        self.write(b"".join([
            ev(EV_ABS, ABS_MT_SLOT, slot),
            ev(EV_ABS, ABS_MT_POSITION_X, int(x) * SCALE_X),
            ev(EV_ABS, ABS_MT_POSITION_Y, int(y) * SCALE_Y),
            ev(EV_SYN, SYN_REPORT, 0),
        ]))

    def up(self, slot: int = 0) -> None:
        parts = [ev(EV_ABS, ABS_MT_SLOT, slot), ev(EV_ABS, ABS_MT_TRACKING_ID, -1)]
        if not any(self._slots):
            parts.append(ev(EV_KEY, BTN_TOUCH, 0))
        parts.append(ev(EV_SYN, SYN_REPORT, 0))
        self.write(b"".join(parts))
        self._slots.pop(slot, None)

    # ---------- 组合 ----------
    def tap(self, x: int, y: int, hold_ms: int = 35) -> None:
        self.down(x, y)
        if hold_ms:
            time.sleep(hold_ms / 1000.0)
        self.up()

    def drag(self, pts: list[tuple[int, int]], step_ms: float = 10) -> None:
        self.down(*pts[0])
        for p in pts[1:]:
            if step_ms:
                time.sleep(step_ms / 1000.0)
            self.move(*p)
        if step_ms:
            time.sleep(step_ms / 1000.0)
        self.up()

    def close(self) -> None:
        try:
            self.proc.stdin.close()
            self.proc.terminate()
        except Exception:
            pass


if __name__ == "__main__":
    import sys
    serial = sys.argv[1] if len(sys.argv) > 1 else None
    w = EventWriter(serial)
    time.sleep(0.5)
    print("alive:", w.alive(), "ev_size:", EV_SIZE)

    # 吞吐：一次写入 500 个 move（2000 多事件），测真实耗时
    N = 500
    t0 = time.perf_counter()
    w.down(300, 1400)
    buf = bytearray()
    for i in range(N):
        buf += b"".join([
            ev(EV_ABS, ABS_MT_SLOT, 0),
            ev(EV_ABS, ABS_MT_POSITION_X, (300 + i) * SCALE_X),
            ev(EV_ABS, ABS_MT_POSITION_Y, 1400 * SCALE_Y),
            ev(EV_SYN, SYN_REPORT, 0),
        ])
    w.write(bytes(buf))
    w.up()
    dt = time.perf_counter() - t0
    print(f"{N} moves (each own SYN) written+flushed in {dt*1000:.0f}ms -> {N/dt:.0f} fps 可达")

    # 逐帧（模拟闭环控制：每帧一次 syscall）
    t0 = time.perf_counter()
    M = 100
    for i in range(M):
        w.down(300 + i, 1400); w.move(300 + i, 1400); w.up()
    dt = time.perf_counter() - t0
    print(f"逐帧 tap+move+up x{M}: {dt*1000:.0f}ms -> {M/dt:.0f} 动作/s")
    w.close()
