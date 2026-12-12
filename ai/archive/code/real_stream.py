"""真机实时视觉基座 —— 480x216 @ 25fps 的 h264 流。

项目位置：工作区 /王者荣耀AI训练/hok-bot（原 hok-bot，已整体迁移）。

【为什么必须是这个方案（实测对比）】
  screencap -p        86 秒/帧      ❌ 完全不可用
  screencap 落盘+pull 80 秒/帧      ❌
  h264 480x216@1M     25.8 fps       ✅ 唯一可行
  h264 640x288@1.5M  失败（带宽不够）❌

【架构】
后台线程持续读 adb 的 h264 流 → PyAV 解码 → 只保留最新一帧。
主线程 latest() 立即拿到最新画面，永不阻塞。

这样决策循环的延迟 = 解码一帧的时间（约 40ms），而不是 86 秒。
"""
from __future__ import annotations

import json
import os
import subprocess
import threading
import time

import av
import numpy as np

# 统一走 bot_base 的「USB 优先」设备探测，避免这里再写一份默认值。
try:
    from bot_base import SERIAL as SERIAL_DEFAULT, resolve_serial
except Exception:  # 独立运行时兜底
    SERIAL_DEFAULT = os.environ.get("HOK_SERIAL", "192.168.1.124:5555")

    def resolve_serial():
        return SERIAL_DEFAULT
# ---------------------------------------------------------------------------
# 【2026-11-29 关键修正：按屏幕方向选尺寸，黑边从 79% → 0%】
#
# 原来用 480x216（20:9 横屏），但手机是 1080x2340（9:19.5 竖屏）。
# screenrecord 会把竖屏内容塞进横屏画布的中间，两侧 79% 全是黑边。
#
# 实测（持续制造画面变化，见 草稿/pick_portrait.py）：
#   480x216   @1M  45.8 fps   内容占比 20.8%   黑边 79.2%
#   360x780   @1M  56.0 fps   内容占比 100%    黑边 0%   ← 竖屏选它
#   480x1040  @2M  30.3 fps   内容占比 100%    黑边 0%
#   540x1170  @2M  11.3 fps   内容占比 100%    黑边 0%
#
# 【号主要求：和手机屏幕一模一样，他横我也横，他竖我也竖】
#   所以尺寸不能写死一种，要按当前旋转角选：
#     竖屏（rotation 0/2）→ 360x780   （0.4615，与 1080x2340 同比例）
#     横屏（rotation 1/3）→ 780x360   （2.1667，与 2340x1080 同比例）
#   两个尺寸像素数相同、码率相同，只是长宽互换 —— 零黑边且带宽不变。
# ---------------------------------------------------------------------------
PORTRAIT_SIZE = os.environ.get("HOK_SIZE", "360x780")
LANDSCAPE_SIZE = os.environ.get("HOK_SIZE_LAND", "780x360")
STREAM_BITRATE = os.environ.get("HOK_BITRATE", "1M")


def size_for_rotation(rot: int) -> str:
    """按旋转角返回该用的流尺寸。"""
    return LANDSCAPE_SIZE if (int(rot) % 4) in (1, 3) else PORTRAIT_SIZE


# 兼容旧引用：默认按竖屏
STREAM_SIZE = PORTRAIT_SIZE


class RealStream:
    """真机 h264 实时流。"""

    def __init__(self, serial: str = SERIAL_DEFAULT,
                 size: str = STREAM_SIZE, bitrate: str = STREAM_BITRATE):
        self.serial = serial
        self.size = size
        self.bitrate = bitrate
        self.frame: np.ndarray | None = None
        self.seq = 0
        self.fps = 0.0
        self.proc: subprocess.Popen | None = None
        self._stop = threading.Event()
        self._th: threading.Thread | None = None
        self.err: str = ""
        # 【新增】最近一次**真正收到 h264 数据**的时间戳。
        #   为什么需要它：screenrecord 只在画面变化时出帧。手机静止（比如停在
        #   某个菜单不动）时，几十秒都没有新帧，但流本身完全正常。
        #   前端若用"多久没新帧"判断存活，静止 = 必然误报"画面中断"。
        #   有了这个时间戳，前端可以区分「流断了」和「画面没动」。
        self.last_rx_at: float = 0.0
        self.last_frame_at: float = 0.0

    def _cmd(self, seconds: int = 180):
        # 【实测坑】--time-limit=0 在 Android 12（这台 Redmi）上不被支持，
        # 会立刻退出、零字节输出。必须给正数。screenrecord 最大 180 秒，
        # 所以用 180 并在流结束时自动续接。
        return (["adb", "-s", self.serial, "exec-out", "screenrecord",
                 "--output-format=h264", f"--bit-rate={self.bitrate}",
                 f"--time-limit={seconds}", f"--size={self.size}", "-"])

    def _run(self):
        """持续读取 h264 流；流结束（180s 上限）自动重启，实现无限时长。"""
        restarts = 0
        while not self._stop.is_set():
            try:
                self.proc = subprocess.Popen(
                    self._cmd(), stdout=subprocess.PIPE,
                    stderr=subprocess.PIPE, bufsize=0)
                codec = av.CodecContext.create("h264", "r")
                # 【实测坑】不要设 codec.thread_type = "AUTO"：
                # PyAV 19 + 这台 Redmi 的 screenrecord 流下，AUTO 会让
                # 解码器 30 秒吐 0 帧（同样数据默认参数 4 秒内出帧）。
                # 保持默认单线程解码，CPU 完全够（480x216）。
                # 【必须用当前 seq 当基线，不能写 0】
                #   self.seq 是**跨重启累计**的；每 180 秒 screenrecord 结束会自动续接，
                #   若这里把 n_last 归 0，第一次算 fps 就是 (累计seq-0)/1s。
                #   实测因此写出过 fps=14564 这种脏数据（进了 MySQL，报表曲线被拉成一根针）。
                #   用 self.seq 做基线 → 重启后第一秒 fps 从 0 开始正常爬升。
                t_last, n_last = time.time(), self.seq
                while not self._stop.is_set():
                    # 【实测坑】不能用 self.proc.stdout.read(16384)：
                    # 低码率（1M / 静止画面）下 15 秒才 6KB，read(16384)
                    # 会一直等满 16KB，首帧永远出不来。os.read 只取当前
                    # 可用字节，立刻返回。
                    chunk = os.read(self.proc.stdout.fileno(), 8192)
                    if not chunk:
                        # 记录 adb/screenrecord 的退出原因，便于定位
                        # “another screenrecord is running / 无权限”等问题
                        try:
                            e = self.proc.stderr.read(400)
                            if e:
                                self.err = e.decode("utf-8", "replace")[:300]
                        except Exception:
                            pass
                        break          # 180 秒到或设备断开
                    # 收到字节 = 流是活的（哪怕解不出一帧）
                    self.last_rx_at = time.time()
                    try:
                        for pkt in codec.parse(chunk):
                            for fr in codec.decode(pkt):
                                self.frame = fr.to_ndarray(format="bgr24")
                                self.seq += 1
                                self.last_frame_at = time.time()
                                now = time.time()
                                if now - t_last >= 1.0:
                                    # 夹到 [0, 120]：screenrecord 实际不可能超 60fps，
                                    # 出现更大值一定是统计口径错了（重启基线、时间跳变）。
                                    # 这里兜一道，别让脏数据再进 MySQL。
                                    v = (self.seq - n_last) / (now - t_last)
                                    self.fps = max(0.0, min(120.0, v))
                                    t_last, n_last = now, self.seq
                    except Exception:
                        continue
            except Exception as e:
                self.err = str(e)
            finally:
                if self.proc:
                    try:
                        self.proc.terminate()
                    except Exception:
                        pass
            if self._stop.is_set():
                break
            restarts += 1
            self.restarts = restarts
            # 无线调试重启后端口/序列号会变（实测 5555 ↔ mDNS ↔ :43225），
            # 每隔一次重启就重新探测当前在线设备，避免一直对着旧序列号。
            if restarts % 2 == 0:
                try:
                    self.serial = resolve_serial()
                except Exception:
                    pass
            # 递增退避：设备端 screenrecord 退出后需要几秒才释放编码器，
            # 固定 0.3 秒会连续撞 "another screenrecord is running"。
            time.sleep(min(5.0, 0.5 * restarts))

    def wake(self):
        """唤醒屏幕。息屏时 screenrecord 输出为空（不是零字节就是极小），
        表现为“首帧永远不来”，必须先把屏幕点亮。"""
        try:
            subprocess.run(
                ["adb", "-s", self.serial, "shell",
                 "input keyevent KEYCODE_WAKEUP"],
                capture_output=True, timeout=20)
            time.sleep(0.8)
        except Exception:
            pass

    def start(self, warmup=2.0):
        self.wake()
        self._th = threading.Thread(target=self._run, daemon=True)
        self._th.start()
        t0 = time.time()
        while self.frame is None and time.time() - t0 < 25:
            time.sleep(0.05)
        # 预热，让码率稳定
        el = time.time() - t0
        if el < warmup:
            time.sleep(warmup - el)
        return self

    def latest(self) -> np.ndarray | None:
        return self.frame

    def alive(self) -> bool:
        """进程还活着、且最近 10 秒内确实收到过数据流。

        【为什么不能用 frame is not None】
          帧是"上一次解出来的图"，静止画面时它一直都在，永远非 None，
          所以旧判据等于永远 True —— 手机拔了也能报"活着"，没意义。
          反过来只看"有没有新帧"又会把静止画面误判成死亡。
          正确判据：**最近有没有收到字节**（last_rx_at），它两个极端都覆盖。
        """
        if self._stop.is_set():
            return False
        if self.proc is None or self.proc.poll() is not None:
            # 进程已退出：允许 10 秒的重启窗口
            return (time.time() - self.last_rx_at) < 10 if self.last_rx_at else False
        return (time.time() - self.last_rx_at) < 10

    def stop(self):
        self._stop.set()
        if self.proc:
            try:
                self.proc.terminate()
            except Exception:
                pass

    def __enter__(self):
        return self.start()

    def __exit__(self, *a):
        self.stop()


class StableTouch:
    """真机触控：input 命令，带重试与连接恢复。"""

    def __init__(self, serial=SERIAL_DEFAULT):
        self.serial = serial
        self.last_ms = 0.0
        self.use_root = None

    def _adb(self, shell_cmd, timeout=40):
        return subprocess.run(["adb", "-s", self.serial, "shell", shell_cmd],
                              capture_output=True, timeout=timeout)

    def _run(self, cmd, timeout=40):
        t0 = time.perf_counter()
        if self.use_root:
            p = self._adb('su -c "%s"' % cmd, timeout=timeout)
        else:
            p = self._adb(cmd, timeout=timeout)
            err = (p.stderr or b"") + (p.stdout or b"")
            stuck = (p.returncode != 0
                     or b"INJECT_EVENTS" in err
                     or b"SecurityException" in err)
            if stuck:
                if self.use_root is None:
                    q = self._adb("su -c id", timeout=10)
                    self.use_root = (q.returncode == 0
                                     and b"uid=0" in (q.stdout or b""))
                if self.use_root:
                    p = self._adb('su -c "%s"' % cmd, timeout=timeout)
        self.last_ms = (time.perf_counter() - t0) * 1000
        return p.returncode == 0

    def tap(self, x, y) -> bool:
        return self._run(f"input tap {int(x)} {int(y)}")

    def swipe(self, x1, y1, x2, y2, ms=200) -> bool:
        """持续拖动（input 按 duration 全程发 MOVE，可驱动摇杆）。"""
        return self._run(f"input swipe {int(x1)} {int(y1)} "
                         f"{int(x2)} {int(y2)} {int(ms)}", timeout=30 + ms // 100)

    def hold(self, x, y, ms=800) -> bool:
        return self.swipe(x, y, x, y, ms)


def check_bandwidth(serial=SERIAL_DEFAULT) -> dict:
    """快速测当前抓帧能力。"""
    out = {"serial": serial}
    t0 = time.time()
    with RealStream(serial) as s:
        n, t = 0, time.time()
        while time.time() - t < 3.0:
            if s.latest() is not None:
                n += 1
            time.sleep(0.01)
        out["fps_estimate"] = round(s.seq / max(0.1, time.time() - t0), 1)
        out["ready_s"] = round(time.time() - t0, 2)
        out["shape"] = list(s.latest().shape) if s.latest() is not None else None
        out["fps_measured"] = round(s.fps, 1)
    return out


if __name__ == "__main__":
    import sys
    serial = sys.argv[1] if len(sys.argv) > 1 else SERIAL_DEFAULT
    print(f"目标设备: {serial}")
    print("启动实时流…")
    with RealStream(serial) as s:
        if s.latest() is None:
            print(f"✗ 首帧超时 seq={s.seq} restarts={getattr(s,'restarts',0)} "
                  f"err={s.err!r} proc={s.proc}")
            raise SystemExit(2)
        print(f"首帧就绪: shape={s.latest().shape}")
        for i in range(8):
            time.sleep(1.0)
            f = s.latest()
            print(f"  t={i+1}s  seq={s.seq}  fps={s.fps:.1f}  "
                  f"mean={float(f.mean()):.1f}")
        # 测取帧延迟
        t0 = time.perf_counter()
        for _ in range(200):
            s.latest()
        print(f"latest() 200 次: {(time.perf_counter()-t0)*1000:.2f}ms")
        if s.err:
            print(f"流错误: {s.err}")
