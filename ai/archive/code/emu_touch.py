"""模拟器 evdev 注入 —— 突破真机 8-15 tap/s 的限制。

【为什么模拟器是正解】
真机 iQOO Neo10：SELinux enforcing → 写 /dev/input/eventN 被拒绝 → 只能用
`input` 命令（每事件 60-100ms）→ 上限 8-15 tap/s → 打不了 MOBA。

模拟器 MuMu 12：SELinux **Permissive** → 可直接写 evdev → 事件延迟降到微秒级。
这才是能真正打游戏的前提。

设备：/dev/input/event4 "Xiaomi Touchscreen"，ABS_MT 范围 0-1079 x 0-1919。
"""
from __future__ import annotations

import struct
import subprocess
import time

EV_SYN, EV_KEY, EV_ABS = 0, 1, 3
SYN_REPORT = 0
ABS_MT_SLOT = 0x2F
ABS_MT_TOUCH_MAJOR = 0x30
ABS_MT_POSITION_X = 0x35
ABS_MT_POSITION_Y = 0x36
ABS_MT_TRACKING_ID = 0x39
BTN_TOUCH = 0x14A

FMT = "<qqHHi"      # struct input_event 24 bytes (arm64/x86_64 Linux)
EV_SIZE = struct.calcsize(FMT)

ADB = r"D:\MuMuPlayer\nx_main\adb.exe"
EMU = "127.0.0.1:16448"
DEV = "/dev/input/event4"
SCR_W, SCR_H = 1080, 1920
TOUCH_MAX_X, TOUCH_MAX_Y = 1080, 1920


def ev(t, c, v):
    return struct.pack(FMT, 0, 0, t, c, v)


class EmuTouch:
    """二进制直写 evdev，一次 write 发送整帧事件。"""

    def __init__(self, adb=ADB, serial=EMU, dev=DEV):
        self.serial = serial
        self.proc = subprocess.Popen(
            [adb, "-s", serial, "shell", f"cat > {dev}"],
            stdin=subprocess.PIPE, stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, bufsize=0)
        self._tid = 100
        self.frames = 0

    def _w(self, data: bytes):
        if not data:
            return
        self.proc.stdin.write(data)
        self.proc.stdin.flush()
        self.frames += 1

    def down(self, x, y):
        tid = self._tid
        self._tid += 1
        self._w(b"".join([
            ev(EV_ABS, ABS_MT_SLOT, 0),
            ev(EV_ABS, ABS_MT_TRACKING_ID, tid),
            ev(EV_ABS, ABS_MT_POSITION_X, int(x)),
            ev(EV_ABS, ABS_MT_POSITION_Y, int(y)),
            ev(EV_ABS, ABS_MT_TOUCH_MAJOR, 6),
            ev(EV_KEY, BTN_TOUCH, 1),
            ev(EV_SYN, SYN_REPORT, 0),
        ]))

    def move(self, x, y):
        self._w(b"".join([
            ev(EV_ABS, ABS_MT_SLOT, 0),
            ev(EV_ABS, ABS_MT_POSITION_X, int(x)),
            ev(EV_ABS, ABS_MT_POSITION_Y, int(y)),
            ev(EV_SYN, SYN_REPORT, 0),
        ]))

    def up(self):
        self._w(b"".join([
            ev(EV_ABS, ABS_MT_SLOT, 0),
            ev(EV_ABS, ABS_MT_TRACKING_ID, -1),
            ev(EV_KEY, BTN_TOUCH, 0),
            ev(EV_SYN, SYN_REPORT, 0),
        ]))

    def tap(self, x, y, hold_ms=30):
        self.down(x, y)
        if hold_ms:
            time.sleep(hold_ms / 1000.0)
        self.up()

    def close(self):
        try:
            self.proc.stdin.close()
            self.proc.terminate()
        except Exception:
            pass


def bench():
    t = EmuTouch()
    time.sleep(0.5)
    print(f"ev_size={EV_SIZE}, proc_alive={t.proc.poll() is None}")

    # 吞吐：连续 200 帧 move
    N = 200
    t0 = time.perf_counter()
    t.down(500, 1000)
    buf = bytearray()
    for i in range(N):
        buf += b"".join([
            ev(EV_ABS, ABS_MT_SLOT, 0),
            ev(EV_ABS, ABS_MT_POSITION_X, 500 + i),
            ev(EV_ABS, ABS_MT_POSITION_Y, 1000),
            ev(EV_SYN, SYN_REPORT, 0),
        ])
    t._w(bytes(buf))
    t.up()
    dt = time.perf_counter() - t0
    print(f"批量 {N} 帧: {dt*1000:.1f}ms -> {N/dt:.0f} 帧/s")

    # 逐帧（模拟闭环控制）
    t0 = time.perf_counter()
    M = 50
    for i in range(M):
        t.tap(300 + i * 3, 1500)
    dt = time.perf_counter() - t0
    print(f"逐次 tap x{M}: {dt*1000:.0f}ms -> {M/dt:.1f} tap/s")

    t.close()


if __name__ == "__main__":
    bench()
