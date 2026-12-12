"""真人操作录制器 —— 生成 (frame, touch) 训练对。

关键：shell 用户在 input 组，能读 /dev/input/event6（getevent）。
所以可以「一边录屏，一边录触控」，时间戳对齐后就是专家示范数据。

流程：
  1) getevent -lt /dev/input/event6  → 解析 ABS_MT_* 事件（含 timestamp）
  2) adb exec-out screenrecord --output-format=h264  → PyAV 解码成帧
  3) 按时间戳把触控事件插值到每帧
  4) 落盘：frames.npy + touches.npy + meta.json

这才是「训练模型」的正路：没有任何东西能替代真人操作当监督信号。
"""
from __future__ import annotations

import json
import os
import re
import struct
import subprocess
import threading
import time
from dataclasses import dataclass, field

import numpy as np

# ---- evdev 常量 ----
EV_SYN, EV_KEY, EV_ABS = 0, 1, 3
SYN_REPORT = 0
ABS_MT_SLOT = 0x2F
ABS_MT_POSITION_X = 0x35
ABS_MT_POSITION_Y = 0x36
ABS_MT_TRACKING_ID = 0x39
BTN_TOUCH = 0x14A
SCALE_X, SCALE_Y = 10, 10

EV_RE = re.compile(
    r"\[\s*(\d+\.\d+)\]\s+(\S+):\s+(\w+)\s+(\w+)\s+(-?\d+)"
)


@dataclass
class TouchSample:
    t: float          # 相对起始的秒
    slot: int
    x: float          # 屏幕像素
    y: float
    down: bool        # 该 slot 是否按下


class TouchRecorder(threading.Thread):
    """读 getevent -lt 输出，解析成 TouchSample 流。"""

    def __init__(self, serial: str | None, device="/dev/input/event6"):
        super().__init__(daemon=True)
        self.serial = serial
        self.device = device
        self.samples: list[TouchSample] = []
        self._stop = threading.Event()
        self.t0 = 0.0
        self.proc = None
        self.raw_lines = 0

    def run(self):
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", self.serial] if self.serial else [])
            + ["shell", f"getevent -lt {self.device}"],
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0,
        )
        cur_slot = 0
        slots: dict[int, dict] = {}
        self.t0 = time.time()
        for raw in self.proc.stdout:
            if self._stop.is_set():
                break
            line = raw.decode("utf-8", "replace").strip()
            if not line:
                continue
            self.raw_lines += 1
            m = EV_RE.match(line)
            if not m:
                continue
            ts, dev, etype, code, val = m.groups()
            ts = float(ts) - self.t0
            val = int(val)
            if etype == "EV_ABS":
                if code == "ABS_MT_SLOT":
                    cur_slot = val
                elif code == "ABS_MT_POSITION_X":
                    slots.setdefault(cur_slot, {"x": 0.0, "y": 0.0, "down": True})["x"] = val / SCALE_X
                elif code == "ABS_MT_POSITION_Y":
                    slots.setdefault(cur_slot, {"x": 0.0, "y": 0.0, "down": True})["y"] = val / SCALE_Y
                elif code == "ABS_MT_TRACKING_ID":
                    s = slots.setdefault(cur_slot, {"x": 0.0, "y": 0.0, "down": False})
                    s["down"] = val != -1
                    if val == -1:
                        self.samples.append(TouchSample(ts, cur_slot,
                                                        s.get("x", 0.0), s.get("y", 0.0), False))
                        slots.pop(cur_slot, None)
            elif etype == "EV_KEY" and code in ("BTN_TOUCH", "BTN_TOOL_FINGER"):
                pass
            elif etype == "EV_SYN" and code == "SYN_REPORT":
                s = slots.get(cur_slot)
                if s and s.get("down"):
                    self.samples.append(TouchSample(ts, cur_slot,
                                                    s.get("x", 0.0), s.get("y", 0.0), True))

    def stop(self):
        self._stop.set()
        if self.proc:
            try:
                self.proc.terminate()
            except Exception:
                pass


class FrameRecorder(threading.Thread):
    """screenrecord h264 → PyAV 解码，带时间戳。"""

    def __init__(self, serial: str | None, size="630x1400", bitrate="8M"):
        super().__init__(daemon=True)
        self.serial = serial
        self.size = size
        self.bitrate = bitrate
        self.frames: list[tuple[float, np.ndarray]] = []
        self._stop = threading.Event()
        self.proc = None
        self.t0 = 0.0

    def run(self):
        import av
        cmd = (["adb"] + (["-s", self.serial] if self.serial else [])
               + ["exec-out", "screenrecord", "--output-format=h264",
                  f"--bit-rate={self.bitrate}", "--time-limit", "0",
                  "--size", self.size, "-"])
        self.proc = subprocess.Popen(cmd, stdout=subprocess.PIPE,
                                     stderr=subprocess.DEVNULL, bufsize=0)
        codec = av.CodecContext.create("h264", "r")
        codec.thread_type = "AUTO"
        self.t0 = time.time()
        while not self._stop.is_set():
            chunk = self.proc.stdout.read(65536)
            if not chunk:
                break
            try:
                for pkt in codec.parse(chunk):
                    for fr in codec.decode(pkt):
                        if self._stop.is_set():
                            break
                        self.frames.append((time.time() - self.t0,
                                            fr.to_ndarray(format="bgr24")))
                        if len(self.frames) > 20000:   # 内存上限
                            self._stop.set()
            except Exception:
                continue

    def stop(self):
        self._stop.set()
        if self.proc:
            try:
                self.proc.terminate()
            except Exception:
                pass


def record(serial: str, seconds: float = 20.0, out_dir: str = "rec") -> dict:
    """同时录帧和触控，返回落盘摘要。"""
    os.makedirs(out_dir, exist_ok=True)
    fr = FrameRecorder(serial)
    tr = TouchRecorder(serial)
    fr.start()
    time.sleep(0.4)
    tr.start()          # 触控录制晚起，用 fr.t0 对齐
    time.sleep(seconds)
    tr.stop()
    fr.stop()
    time.sleep(0.5)

    frames = fr.frames
    # 用触控起点对齐到帧时间轴：getevent 的 t0 通常晚于 screenrecord 的 t0
    offset = (tr.t0 - fr.t0) if tr.t0 else 0.0
    samples = [TouchSample(s.t + offset, s.slot, s.x, s.y, s.down) for s in tr.samples]

    np.save(os.path.join(out_dir, "frames.npy"),
            np.stack([f for _, f in frames]) if frames else np.zeros((0,)))
    with open(os.path.join(out_dir, "touches.jsonl"), "w", encoding="utf-8") as f:
        for s in samples:
            f.write(json.dumps({"t": round(s.t, 4), "slot": s.slot,
                                "x": round(s.x, 1), "y": round(s.y, 1),
                                "down": s.down}) + "\n")
    meta = {
        "serial": serial, "size": fr.size,
        "frames": len(frames), "touches": len(samples),
        "raw_evdev_lines": tr.raw_lines,
        "duration_s": round(seconds, 2),
        "frame_span": [round(frames[0][0], 3), round(frames[-1][0], 3)] if frames else None,
        "fps": round(len(frames) / seconds, 1) if seconds else 0,
    }
    with open(os.path.join(out_dir, "meta.json"), "w", encoding="utf-8") as f:
        json.dump(meta, f, ensure_ascii=False, indent=2)
    return meta


if __name__ == "__main__":
    import sys
    s = sys.argv[1]
    secs = float(sys.argv[2]) if len(sys.argv) > 2 else 15.0
    out = sys.argv[3] if len(sys.argv) > 3 else "rec"
    m = record(s, secs, out)
    print(json.dumps(m, ensure_ascii=False, indent=2))
