"""高速抓帧：adb exec-out screenrecord --output-format=h264 -  →  PyAV 解码。

为什么不用 screencap：exec-out screencap -p 一帧约 850ms（≈1.1fps），打不了游戏。
screenrecord 走设备端硬件编码器，h264 流约 30fps，解码后 BGR 帧给 CV 用。

用法：
    from capture import ScreenStream
    for i, frame in enumerate(ScreenStream(size="630x1400").frames()):
        ...
"""
from __future__ import annotations

import subprocess
import threading
import time

import av
import numpy as np


class ScreenStream:
    def __init__(self, serial: str | None = None, size: str | None = None,
                 bitrate: str = "8M", fps: int = 30, extra: list[str] | None = None):
        # size 需为偶数且编码器支持；630x1400 是 1260x2800 的精确半分辨率
        self.serial = serial
        self.size = size
        self.bitrate = bitrate
        self.fps = fps
        self.extra = extra or []
        self.proc: subprocess.Popen | None = None
        self.codec = None
        self._stop = threading.Event()
        self.frames_decoded = 0
        self.t0 = 0.0

    def _cmd(self) -> list[str]:
        cmd = ["adb"] + (["-s", self.serial] if self.serial else []) + [
            "exec-out", "screenrecord",
            "--output-format=h264",
            f"--bit-rate={self.bitrate}",
            "--time-limit", "0",
        ]
        if self.size:
            cmd += ["--size", self.size]
        return cmd + self.extra + ["-"]

    def start(self):
        self.proc = subprocess.Popen(self._cmd(), stdout=subprocess.PIPE,
                                     stderr=subprocess.DEVNULL, bufsize=0)
        self.codec = av.CodecContext.create("h264", "r")
        # 多线程解码，Iris Xe 的 CPU 也能扛 630x1400@30
        try:
            self.codec.thread_type = "AUTO"
            self.codec.thread_count = 4
        except Exception:
            pass
        self.t0 = time.time()
        return self

    def frames(self):
        if self.proc is None:
            self.start()
        assert self.proc and self.proc.stdout and self.codec
        while not self._stop.is_set():
            chunk = self.proc.stdout.read(65536)
            if not chunk:
                break
            try:
                packets = self.codec.parse(chunk)
            except Exception:
                continue
            for pkt in packets:
                try:
                    decoded = self.codec.decode(pkt)
                except Exception:
                    continue
                for fr in decoded:
                    self.frames_decoded += 1
                    yield fr.to_ndarray(format="bgr24")

    def stop(self):
        self._stop.set()
        if self.proc:
            try:
                self.proc.terminate()
            except Exception:
                pass
            self.proc = None

    def __enter__(self):
        return self.start()

    def __exit__(self, *exc):
        self.stop()


class LatestFrame:
    """后台线程持续解码，只保留最新一帧，供决策线程随时读取（不阻塞抓帧）。"""

    def __init__(self, stream: ScreenStream):
        self.stream = stream
        self.frame: np.ndarray | None = None
        self.seq = 0
        self.fps = 0.0
        self._th: threading.Thread | None = None
        self._stop = threading.Event()

    def start(self):
        def run():
            last_t, last_n = time.time(), 0
            for fr in self.stream.frames():
                self.frame = fr
                self.seq += 1
                if self._stop.is_set():
                    break
                now = time.time()
                if now - last_t >= 1.0:
                    self.fps = (self.seq - last_n) / (now - last_t)
                    last_t, last_n = now, self.seq
        self._th = threading.Thread(target=run, daemon=True)
        self._th.start()
        return self

    def stop(self):
        self._stop.set()
        self.stream.stop()


if __name__ == "__main__":
    import sys
    secs = float(sys.argv[1]) if len(sys.argv) > 1 else 4.0
    with ScreenStream(size="630x1400") as st:
        t0 = time.time()
        n = 0
        for fr in st.frames():
            n += 1
            if n == 1:
                print("first frame:", fr.shape, "after %.2fs" % (time.time() - t0))
            if time.time() - t0 > secs:
                break
        dt = time.time() - t0
        print(f"decoded {n} frames in {dt:.2f}s -> {n/dt:.1f} fps, last shape={fr.shape}")
