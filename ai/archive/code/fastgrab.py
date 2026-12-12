"""低延迟抓帧器 —— 用 screenrecord 流代替 screencap。

【为什么必须这么做】
端到端实测：
  screencap  抓帧 1050ms + 推理 8ms = 1058ms/帧  → 约 1 fps，没有闭环可言
  h264 流    首帧 360ms，之后持续 30-69fps      → 决策延迟只剩推理 8ms

screencap 慢是因为它要完整编码一张 2800x1260 PNG 并走 adb 传输。
screenrecord 走设备端硬件编码器出 H.264，边录边解，帧间隔就是真实帧率。
"""
from __future__ import annotations

import subprocess
import threading
import time

import av
import numpy as np


class FastGrabber:
    """后台持续解码最新一帧，get() 立即返回，永不阻塞抓帧。"""

    def __init__(self, serial: str | None = None, size="1280x576",
                 bitrate="6M", warmup=1.2):
        self.serial = serial
        self.size = size
        self.bitrate = bitrate
        self.frame: np.ndarray | None = None
        self.seq = 0
        self.fps = 0.0
        self.proc = None
        self._stop = threading.Event()
        self._th = None
        self.warmup = warmup

    def _cmd(self):
        return (["adb"] + (["-s", self.serial] if self.serial else [])
                + ["exec-out", "screenrecord", "--output-format=h264",
                   f"--bit-rate={self.bitrate}", "--time-limit", "0",
                   "--size", self.size, "-"])

    def _run(self):
        self.proc = subprocess.Popen(self._cmd(), stdout=subprocess.PIPE,
                                     stderr=subprocess.DEVNULL, bufsize=0)
        codec = av.CodecContext.create("h264", "r")
        codec.thread_type = "AUTO"
        last_t, last_n = time.time(), 0
        while not self._stop.is_set():
            chunk = self.proc.stdout.read(65536)
            if not chunk:
                break
            try:
                for pkt in codec.parse(chunk):
                    for fr in codec.decode(pkt):
                        self.frame = fr.to_ndarray(format="bgr24")
                        self.seq += 1
                        now = time.time()
                        if now - last_t >= 1.0:
                            self.fps = (self.seq - last_n) / (now - last_t)
                            last_t, last_n = now, self.seq
            except Exception:
                continue

    def start(self):
        self._th = threading.Thread(target=self._run, daemon=True)
        self._th.start()
        # 等首帧
        t0 = time.time()
        while self.frame is None and time.time() - t0 < 5:
            time.sleep(0.05)
        time.sleep(max(0.0, self.warmup - (time.time() - t0)))
        return self

    def get(self) -> np.ndarray | None:
        return self.frame

    def stop(self):
        self._stop.set()
        if self.proc:
            try:
                self.proc.terminate()
            except Exception:
                pass

    def __enter__(self):
        return self.start()

    def __exit__(self, *e):
        self.stop()


if __name__ == "__main__":
    import time
    print("=== 测低延迟抓帧 ===")
    # serial=None 时 adb 自动选当前唯一在线设备（USB 优先由 adb 决定）
    with FastGrabber() as g:
        print(f"首帧就绪，seq={g.seq}")
        for i in range(6):
            time.sleep(0.5)
            print(f"  t={i*0.5+0.5:.1f}s seq={g.seq} fps={g.fps:.1f} "
                  f"shape={None if g.get() is None else g.get().shape}")
        # 测 get 的延迟
        t0 = time.perf_counter()
        for _ in range(100):
            g.get()
        print(f"get() 100 次耗时 {(time.perf_counter()-t0)*1000:.2f}ms -> 单次 {(time.perf_counter()-t0)*10:.3f}ms")
