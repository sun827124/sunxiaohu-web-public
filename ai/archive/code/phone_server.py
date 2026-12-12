"""真机实时可视化看板 —— 把手机画面 + AI 决策实时投到网页。

【与前一个看板的区别】
前一个（live_server.py）展示的是**模拟环境**的曲线和回放。
本文件展示的是**真实手机**上发生的一切：
  · 手机实时画面（480x216 h264 流）
  · AI 当前识别的界面 / 决策 / 点击坐标
  · 每一步的耗时、成功与否
  · 对局统计（补兵/击杀/死亡）

【接口】
  GET  /                    看板页面（AI 视角）
  GET  /remote              网页操控页面（人工点击/滑动）
  GET  /api/frame           JPEG 帧
  GET  /api/view            画面几何信息（bbox / 设备分辨率 / 开关状态）
  GET  /api/state           AI 状态（识别结果/动作/耗时/统计）
  GET  /api/device          手机状态
  GET  /api/log             最近的动作日志
  POST /api/start           启动自动操作
  POST /api/stop            停止自动操作
  POST /api/input           网页操控注入（tap / swipe / key / text / wake）

【为什么用轮询而不是 WebSocket】
零依赖（标准库），浏览器 fetch 轮询即可。480x216 JPEG 约 5–15KB。
"""
from __future__ import annotations
# --- stdio utf-8 容错：管道/控制台是 GBK 时 print 中文或符号不再崩溃 ---
import sys as _sys
try:
    _sys.stdout.reconfigure(encoding="utf-8", errors="replace")
    _sys.stderr.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass
# --- /stdio ---


import base64
import io
import json
import os
import re
import subprocess
import sys
import threading
import time
from collections import deque
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import cv2
import numpy as np

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

from real_stream import (RealStream, StableTouch, SERIAL_DEFAULT,
                         size_for_rotation, PORTRAIT_SIZE, LANDSCAPE_SIZE,
                         STREAM_BITRATE)
# autopilot 会拉起 torch（导入约 5-10 秒）。这里不导入，
# 延迟到 decide_worker 里再导，保证看板端口能立刻监听（设备不可达时尤其明显）。
import pkg_guard

SERIAL = os.environ.get("HOK_SERIAL", SERIAL_DEFAULT)

# ---------- 两个独立的点击开关（不要合并）----------
# allow_click : AI 自动决策是否真点击。默认 False（只识别不点），
#               要真点必须 HOK_UNSAFE=1。这是项目铁律，别为了省事放宽。
# allow_remote: 网页"人工操控"是否可注入。默认 True。
#               理由：远程操控是**人**在点，不是 AI 在猜，风险性质不同；
#               而用户要的就是"通过网页操控手机"，默认就得能用。
#               不需要时用 HOK_REMOTE=0 关掉（关掉后 /api/input 返回 403）。
allow_click = os.environ.get("HOK_UNSAFE") == "1"
allow_remote = os.environ.get("HOK_REMOTE", "1") != "0"


def _rotation(serial: str) -> int:
    """读当前屏幕旋转角（0/1/2/3）。

    【2026-12-01 重大修正：不要再优先信 SurfaceOrientation】
      这个函数原来读 `dumpsys input | grep SurfaceOrientation`。实测（真机
      Redmi Note 9 + 王者荣耀前台）它**永远是 0**：那是「系统设置里的锁定值」，
      横屏专用 App 通过 `setRequestedOrientation` 自己转屏时，它不跟着变。
      于是我们一直以为手机是竖屏 → stream 用 360x780 去采 2340x1080 的横屏画面
      → 内容被压成中间一条、上下大片黑。这正是号主反复说的"画面还是有问题"。

      现在改成读**真实显示尺寸** `dumpsys window displays` 的 `cur=WxH`：
        · 实测 0.14 秒，不需要传图，适合每 2 秒轮询
        · 横屏 App 前台时它真的报 2340x1080（screencap 也是这个尺寸）
      用它反推旋转角：宽>高 → 横屏(1)，否则竖屏(0)。
      读不到才退回旧方法（至少比瞎猜好）。
    """
    cur = _display_size(serial)
    if cur:
        w, h = cur
        return 1 if w > h else 0
    # 兜底：老的 SurfaceOrientation（在普通 App 下是准的）
    try:
        p = subprocess.run(
            ["adb", "-s", serial, "shell",
             "dumpsys input | grep -m1 SurfaceOrientation"],
            capture_output=True, timeout=8)
        m = re.search(r"SurfaceOrientation:\s*(\d+)",
                      p.stdout.decode("utf-8", "replace"))
        if m:
            return int(m.group(1)) % 4
    except Exception:
        pass
    return 0


def _display_size(serial: str) -> tuple[int, int] | None:
    """读**当前实际显示**尺寸 (w, h)，横屏时 w>h。

    `dumpsys window displays` 输出里 `init=1080x2340 440dpi cur=2340x1080 app=...`：
      · init = 面板原生方向（永远竖屏 1080x2340）
      · cur  = 当前实际合成尺寸 ← **这个才是画面方向**
    一行 grep 拿 cur，0.14 秒，不传图。
    """
    try:
        p = subprocess.run(
            ["adb", "-s", serial, "shell",
             "dumpsys window displays | grep -oE 'cur=[0-9]+x[0-9]+' | head -1"],
            capture_output=True, timeout=8)
        m = re.search(r"cur=(\d+)x(\d+)", p.stdout.decode("utf-8", "replace"))
        if m:
            w, h = int(m.group(1)), int(m.group(2))
            if w > 0 and h > 0:
                return w, h
    except Exception:
        pass
    return None


def _screen_size(serial: str) -> tuple[int, int]:
    """读设备**当前方向**下的分辨率 (w, h)。

    不再固定返回"横屏基准"：竖屏时返回 (1080,2340)，
    横屏时返回 (2340,1080)。这样：
      · 截屏/流尺寸能按当前方向选
      · 点击坐标直接就是当前方向下的像素
    读不到时按竖屏兜底（Redmi Note 9 原生 1080x2340）。
    """
    try:
        p = subprocess.run(["adb", "-s", serial, "shell", "wm size"],
                           capture_output=True, timeout=8)
        nums = re.findall(r"(\d+)x(\d+)",
                          p.stdout.decode("utf-8", "replace"))
        if nums:
            a, b = (int(v) for v in nums[-1])
            small, big = min(a, b), max(a, b)
            rot = _rotation(serial)
            # rotation 1/3 = 横屏（顺时针/逆时针 90°）
            if rot in (1, 3):
                return big, small
            return small, big
    except Exception:
        pass
    return 1080, 2340


def _wm_size(serial: str) -> tuple[int, int] | None:
    """读 `wm size` 的原始顺序 (w, h) —— 不要排序！

    【为什么不能排序】
      Redmi Note 9：`wm size` = 1080x2340（竖屏），rotation 0。
      早期 bot_base 里写死 2800x1260 是因为**另一台设备**（iQOO Neo10），
      这里若照抄会把 x/y 弄反，点击全部偏移。
    """
    try:
        p = subprocess.run(["adb", "-s", serial, "shell", "wm size"],
                           capture_output=True, timeout=8)
        nums = re.findall(r"(\d+)x(\d+)",
                          p.stdout.decode("utf-8", "replace"))
        if nums:
            a, b = (int(v) for v in nums[-1])
            return a, b
    except Exception:
        pass
    return None


def _device_dims_for_bbox(bbox: list[int]) -> tuple[int, int]:
    """当前该用的设备坐标尺寸（w, h），严格跟随屏幕方向。

    【优先级：旋转角 > 内容比例 > 兜底】
      1. 先读 SurfaceOrientation —— 这是系统事实，最可靠
      2. 读不到再看内容区比例（宽 > 高 视为横屏）
      3. 都不行按竖屏兜底

    【为什么优先用缓存】
      这个函数在 /api/view 与 /api/input 的热路径上。现场跑 adb shell
      首次连接要 ~10 秒，页面就会白等十几秒、坐标标签一直显示 "—"。
      rotation_watch 线程每 2 秒刷新一次缓存，热路径只读内存。
    """
    small, big = _dev_small_big()
    with _rot_lock:
        rot = _cur_rotation
    if rot in (1, 3):
        return big, small          # 横屏
    if rot in (0, 2):
        return small, big          # 竖屏
    # 旋转角还没测出来：退回按内容比例猜
    try:
        bw, bh = int(bbox[2]), int(bbox[3])
        if bw > 0 and bh > 0 and bw > bh * 1.15:
            return big, small
    except Exception:
        pass
    return small, big


# 设备物理尺寸缓存：(small, big)，由 rotation_watch 每轮刷新
_dev_sz_lock = threading.Lock()
_dev_sz: tuple[int, int] | None = None


def _dev_small_big(refresh: bool = False) -> tuple[int, int]:
    """读设备物理尺寸（缓存）。refresh=True 时强制重新 adb。

    返回 (短边, 长边)。Redmi Note 9 是 (1080, 2340)。
    """
    global _dev_sz
    if not refresh:
        with _dev_sz_lock:
            if _dev_sz is not None:
                return _dev_sz
    sz = _wm_size(SERIAL)
    if sz:
        small, big = min(sz), max(sz)
    else:
        small, big = 1080, 2340
    with _dev_sz_lock:
        _dev_sz = (small, big)
    return small, big


DEV_W, DEV_H = _screen_size(SERIAL)

# 共享状态
_lock = threading.Lock()
_state = {
    "running": False,
    "mode": "idle",
    "scene": "-",
    "action": "-",
    "tap": None,
    "confidence": 0.0,
    "step_ms": 0,
    "step": 0,
    "ok": 0,
    "fail": 0,
    "cs": 0,
    "kills": 0,
    "deaths": 0,
    "attacks": 0,
    "skills": 0,
    "moves": 0,
    "elapsed": 0.0,
    "fps": 0.0,
    "note": "",
    "last_err": "",
}
_log: deque = deque(maxlen=60)
_frame_jpeg: bytes = b""
_frame_lock = threading.Lock()
_worker: threading.Thread | None = None
_stop = threading.Event()

stream: RealStream | None = None
touch: StableTouch | None = None

# ---------- 高清流（网页操控专用，「看清再点」）----------
# 【为什么不能直接把主流量提到 1080x608】
#   autopilot 的决策循环吃的是主流（480x216@1M）：它要的是帧率和低延迟，
#   不是清晰度。把主流提上去会同时拖慢 AI 和占用同一条 1Mbps 链路。
#   所以高清流是**独立的、按需启动的**：网页点「高清」才开，用完就关。
#
# 【实测参数（2026-11-29 重测，竖屏比例）】
#   360x780  @1M  → 56.0 fps，内容占比 100%，黑边 0%（标清，选它）
#   480x1040 @2M  → 30.3 fps，黑边 0%
#   540x1170 @2M  → 11.3 fps，黑边 0%
#   480x216  @1M  → 45.8 fps，**黑边 79.2%**（旧方案，已废弃）
#   720x405  @2M  → 0 帧（非标准比例，编码器直接拒绝，别用）
#   1080x608 @4M  → 3.7 fps，但这是**横屏**画布，竖屏下黑边仍大
# 结论：高清也按方向选 —— 竖屏 540x1170、横屏 1170x540（同比例、零黑边）。
HD_SIZE_P = os.environ.get("HOK_HD_SIZE", "540x1170")
HD_SIZE_L = os.environ.get("HOK_HD_SIZE_LAND", "1170x540")
HD_SIZE = HD_SIZE_P          # 兼容旧引用（实际用 hd_size_now()）
HD_BITRATE = os.environ.get("HOK_HD_BITRATE", "4M")


def hd_size_now() -> str:
    """高清流该用的尺寸（跟随当前旋转）。

    只用缓存里的旋转角，**不再现场 adb**：这个函数在 /api/view 热路径上，
    每次请求都跑一次 adb shell 会让页面卡十几秒（首次 adb 连接要 ~10s）。
    """
    with _rot_lock:
        rot = _cur_rotation
    if rot < 0:
        return HD_SIZE_P          # 还没测出来：先按竖屏，watch 线程随后修正
    return HD_SIZE_L if (rot % 4) in (1, 3) else HD_SIZE_P
_hd: RealStream | None = None
_hd_jpeg: bytes = b""
_hd_lock = threading.Lock()
_hd_bbox: list[int] = [0, 0, 0, 0]
_hd_at: float = 0.0
_hd_until: float = 0.0        # 自动关闭时间（省电省带宽）


def current_bbox() -> list[int]:
    """当前生效的内容区 bbox（优先用高清流算的，更准）。

    注意：函数名不能叫 _bbox ——会和模块级变量 _bbox 同名，
    Python 会报 "name '_bbox' is used prior to global declaration"。
    """
    if _hd is not None and (_hd_until == 0 or time.time() < _hd_until):
        with _hd_lock:
            b = list(_hd_bbox)
        if len(b) == 4 and b[2] > 0 and b[3] > 0:
            return b
    with _bbox_lock:
        return list(_bbox)


def _jpeg(frame: np.ndarray, quality=60) -> bytes:
    ok, buf = cv2.imencode(".jpg", frame, [cv2.IMWRITE_JPEG_QUALITY, quality])
    return buf.tobytes() if ok else b""


# ---------- 画面内容区（letterbox）识别 ----------
# 【为什么必须做】
#   screenrecord --size=480x216 输出的是 20:9 横屏画布，但手机原生是
#   1080x2340（9:19.5 竖屏）。竖屏界面会被塞进中间的窄条，两侧全黑。
#   如果网页直接按画布点击，"点中间"实际点在黑边上，坐标全错。
#   所以服务端算出真实内容矩形 bbox，网页按 bbox 做映射。
_bbox: list[int] = [0, 0, 0, 0]
_bbox_at: float = 0.0
_bbox_lock = threading.Lock()


def _content_bbox(frame: np.ndarray, thresh: int = 12) -> list[int]:
    """返回内容区 [x, y, w, h]（相对帧像素）。全黑时退回整帧。"""
    try:
        g = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
        cols = (g > thresh).any(axis=0)
        rows = (g > thresh).any(axis=1)
        xs = np.flatnonzero(cols)
        ys = np.flatnonzero(rows)
        if xs.size == 0 or ys.size == 0:
            return [0, 0, frame.shape[1], frame.shape[0]]
        x0, x1 = int(xs[0]), int(xs[-1])
        y0, y1 = int(ys[0]), int(ys[-1])
        # 忽略细边（状态栏亮线）导致的误判：至少要有 15% 宽 / 30% 高
        w, h = x1 - x0 + 1, y1 - y0 + 1
        if w < frame.shape[1] * 0.15 or h < frame.shape[0] * 0.3:
            return [0, 0, frame.shape[1], frame.shape[0]]
        return [x0, y0, w, h]
    except Exception:
        return [0, 0, frame.shape[1], frame.shape[0]]


async def _noop():
    pass
def hd_worker():
    """高清流后台线程：编码高清帧 + 算高清 bbox。

    自动关闭：_hd_until 到期就退出循环，交给 stop_hd() 收尾。
    这样网页忘了关也不会一直吃带宽（1Mbps 链路很金贵）。
    """
    global _hd_jpeg, _hd_bbox, _hd_at
    while True:
        now = time.time()
        if _hd_until and now > _hd_until:
            log_hd("auto-stop (timeout)")
            return
        fr = _hd.latest() if _hd else None
        if fr is not None:
            ok, buf = cv2.imencode(".jpg", fr,
                                   [cv2.IMWRITE_JPEG_QUALITY, 72])
            if ok:
                with _hd_lock:
                    _hd_jpeg = buf.tobytes()
            if time.time() - _hd_at > 1.5:
                b = _content_bbox(fr)
                with _hd_lock:
                    _hd_bbox = b
                _hd_at = time.time()
        time.sleep(0.12)


def log_hd(msg: str) -> None:
    print(f"[hd] {msg}", flush=True)


def start_hd(seconds: int = 180) -> dict:
    """启动高清流；已在跑就续期。尺寸跟随当前旋转。"""
    global _hd, _hd_until, _hd_jpeg
    seconds = max(20, min(600, int(seconds)))
    want = hd_size_now()
    if _hd is not None:
        _hd_until = time.time() + seconds
        return {"ok": True, "already": True,
                "size": getattr(_hd, "size", want), "expires_in": seconds}
    try:
        _hd = RealStream(SERIAL, size=want, bitrate=HD_BITRATE)
        _hd.start()
        with _hd_lock:
            _hd_jpeg = b""
        _hd_until = time.time() + seconds
        threading.Thread(target=hd_worker, daemon=True).start()
        log_hd(f"start {want}@{HD_BITRATE} for {seconds}s")
        return {"ok": True, "already": False,
                "size": want, "expires_in": seconds}
    except Exception as e:
        _hd = None
        log_hd(f"start failed: {e}")
        return {"ok": False, "err": str(e)[:160]}


def stop_hd() -> dict:
    global _hd, _hd_until, _hd_jpeg
    if _hd is None:
        return {"ok": True, "was": False}
    try:
        _hd.stop()
    except Exception:
        pass
    _hd = None
    _hd_until = 0.0
    with _hd_lock:
        _hd_jpeg = b""
    log_hd("stopped")
    return {"ok": True, "was": True}


def hd_alive() -> bool:
    return _hd is not None and (_hd_until == 0 or time.time() < _hd_until)


def _hd_wh() -> tuple[int, int]:
    """高清画布**当前**尺寸（跟着旋转走，与流实际采集尺寸一致）。"""
    size = getattr(_hd, "size", None) or hd_size_now()
    try:
        w, h = str(size).lower().split("x")
        return int(w), int(h)
    except Exception:
        return 540, 1170


# 当前实际在用的流尺寸（旋转变化时会改，所以不能只靠常量）
# STREAM_SIZE 现在从 real_stream 的 PORTRAIT_SIZE 来，不能再当本地常量用。
STREAM_SIZE = PORTRAIT_SIZE
_cur_stream_size: str = STREAM_SIZE
_cur_rotation: int = -1
_rot_lock = threading.Lock()


def _canvas_wh() -> tuple[int, int]:
    """标清主流**当前**画布尺寸（跟着旋转走）。

    不能写死 480x216，也不能只用初始常量：
    号主要求"他横我也横，他竖我也竖"，旋转一变尺寸就得跟着变，
    否则前端会按旧尺寸裁切，画面又变回一条。
    """
    with _rot_lock:
        size = _cur_stream_size
    try:
        w, h = size.lower().split("x")
        return int(w), int(h)
    except Exception:
        return 360, 780


def rotation_watch():
    """每 2 秒读一次旋转角；变了就按新方向重启流。

    【为什么必须重启流，不能只转图】
      screenrecord 的 --size 在流启动时固定，运行中改不了。
      竖屏 360x780 转横屏后，如果继续用 360x780 采集，
      横屏内容会被压回竖屏画布 → 两侧又出现黑边，正好违背号主要求。
      所以方向一变就重启，代价是一次首帧延迟（约 1 秒）。
    """
    global stream, _cur_stream_size, _cur_rotation
    time.sleep(1)
    # 先把设备尺寸/旋转角测出来并缓存，/api/view 才不用现场 adb
    try:
        _dev_small_big(refresh=True)
        rot0 = _rotation(SERIAL)
        want0 = size_for_rotation(rot0)
        with _rot_lock:
            _cur_rotation = rot0
            # 【必须同时初始化流尺寸】
            #   原来只写了 _cur_rotation，没写 _cur_stream_size。
            #   下一轮 changed=(rot != _cur_rotation) 恒为 False →
            #   永远不切流，继续用 main() 里起的竖屏 360x780 采横屏画面，
            #   内容被压成中间一条、上下全黑。这是"画面还是不对"的直接原因。
            _cur_stream_size = want0
        print(f"[rot] 初始方向 rot={rot0} → 流尺寸 {want0}", flush=True)
    except Exception as e:
        print(f"[rot] init error: {e}", flush=True)

    while not _stop.is_set():
        try:
            rot = _rotation(SERIAL)
            want = size_for_rotation(rot)
            # 【判据改用「流的实际尺寸 ≠ 应有的尺寸」】
            #   比"旋转角变了没"可靠：旋转角可能因为别的原因被重置，
            #   但只要流尺寸不对，画面就一定不对，一律重启。
            cur_sz = getattr(stream, "size", "") if stream is not None else ""
            if cur_sz != want:
                print(f"[rot] rot={rot} 需要 {want}（当前 {cur_sz or '无'}）→ 重启流",
                      flush=True)
                with _rot_lock:
                    _cur_stream_size = want
                    _cur_rotation = rot
                try:
                    if stream is not None:
                        stream.stop()
                except Exception:
                    pass
                stream = RealStream(SERIAL, size=want,
                                    bitrate=STREAM_BITRATE).start()
                print(f"[rot] 新流就绪 size={want}", flush=True)
            else:
                with _rot_lock:
                    _cur_rotation = rot
        except Exception as e:
            print(f"[rot] watch error: {e}", flush=True)
        time.sleep(2)


def capture_loop():
    """持续把最新帧编码成 JPEG 供网页取。"""
    global _frame_jpeg, _bbox, _bbox_at
    while not _stop.is_set():
        fr = stream.latest() if stream else None
        if fr is not None:
            jpg = _jpeg(fr, 60)
            with _frame_lock:
                _frame_jpeg = jpg
            # bbox 不必每帧算（贵），1 秒一次足够；转屏时会自然更新
            if time.time() - _bbox_at > 1.0:
                b = _content_bbox(fr)
                with _bbox_lock:
                    _bbox = b
                _bbox_at = time.time()
            with _lock:
                _state["fps"] = round(stream.fps, 1)
        time.sleep(0.06)      # 约 16fps 编码


# ---------- 手机实时状态（电量/充电/温度/网络/前台/存储） ----------
_device: dict = {"ok": False, "ts": ""}
_device_lock = threading.Lock()

_DEV_CMD = (
    "dumpsys battery | grep -E 'level|status|temperature|voltage|AC powered|Max charging current|Charge counter'; "
    "echo ===; dumpsys power | grep -m1 mWakefulness; "
    "echo ===; cat /proc/uptime; "
    "echo ===; df -h /data | tail -1; "
    "echo ===; dumpsys wifi | grep -m1 mWifiInfo"
)


def parse_device(out: str) -> dict:
    d = {"ok": True, "ts": time.strftime("%H:%M:%S")}
    blocks = out.split("===")
    for line in (blocks[0] if blocks else "").splitlines():
        line = line.strip()
        try:
            if line.startswith("level:"):
                d["level"] = int(line.split(":")[1])
            elif line.startswith("status:"):
                d["status"] = int(line.split(":")[1])
            elif line.startswith("temperature:"):
                d["temp"] = round(int(line.split(":")[1]) / 10, 1)
            elif line.startswith("voltage:"):
                d["voltage"] = round(int(line.split(":")[1]) / 1000, 2)
            elif line.startswith("AC powered:"):
                d["ac"] = "true" in line
            elif line.startswith("Max charging current:"):
                d["cur_ma"] = int(line.split(":")[1]) // 1000      # uA -> mA
            elif line.startswith("Charge counter:"):
                d["chg_mah"] = int(line.split(":")[1]) // 1000      # uAh -> mAh
        except Exception:
            pass
    d["charging"] = d.get("status") in (2, 5)
    if len(blocks) > 1:
        m = re.search(r"mWakefulness=(\w+)", blocks[1])
        d["awake"] = m.group(1) if m else "?"
    if len(blocks) > 2:
        try:
            d["uptime_h"] = round(float(blocks[2].split()[0]) / 3600, 1)
        except Exception:
            pass
    if len(blocks) > 3:
        parts = blocks[3].split()
        if len(parts) >= 5:
            d["storage"] = {"total": parts[1], "used": parts[2],
                            "use_pct": parts[4]}
    if len(blocks) > 4:
        w = blocks[4]
        m = re.search(r'SSID: "?([^",]*)"?', w)
        r = re.search(r"RSSI: (-?\d+)", w)
        l = re.search(r"Link speed: (\d+)Mbps", w)
        f = re.search(r"Frequency: (\d+)", w)
        if m:
            d["wifi"] = {"ssid": m.group(1),
                         "rssi": int(r.group(1)) if r else 0,
                         "link": int(l.group(1)) if l else 0,
                         "freq": int(f.group(1)) if f else 0}
    return d


def sample_device() -> dict:
    """采集一次手机状态并写入缓存，返回本次结果。供后台轮询与「立即刷新」共用。"""
    global _device
    try:
        p = subprocess.run(["adb", "-s", SERIAL, "shell", _DEV_CMD],
                           capture_output=True, timeout=30)
        out = p.stdout.decode("utf-8", "replace")
        if out.strip():
            d = parse_device(out)
            try:
                d["pkg"] = pkg_guard.focused_pkg_quick(SERIAL)
            except Exception:
                d["pkg"] = "?"
            with _device_lock:
                _device = d
            return d
        d = {"ok": False, "err": "empty output", "ts": time.strftime("%H:%M:%S")}
    except Exception as e:
        d = {"ok": False, "err": str(e)[:80], "ts": time.strftime("%H:%M:%S")}
    with _device_lock:
        _device = d
    return d


def device_loop():
    """每 20 秒采一次手机状态；看板只读缓存，不额外压链路。"""
    while not _stop.is_set():
        sample_device()
        time.sleep(20)


# ---------- 息屏保活 ----------
# 【为什么必须有】
#   screenrecord 的 h264 流**只在画面变化时出帧**。手机自动息屏后画面静止，
#   于是再也没有新帧：看板停在最后一帧（看起来"还有画面"），操控页 5 秒无帧
#   就判"画面停滞"，用户点半天没反应，还以为程序坏了。
#   这里每 15 秒查一次 mWakefulness，睡着了就发 KEYCODE_WAKEUP 叫醒。
#   只叫醒、不点亮常亮、不干扰游戏，代价是每 15 秒一次 adb shell（约 0.2s）。
_keepalive_enabled = os.environ.get("HOK_KEEPALIVE", "1") != "0"


def _awake_state(serial: str) -> str:
    """返回 'Awake' / 'Asleep' / 'Dozing' / '?'。"""
    try:
        p = subprocess.run(
            ["adb", "-s", serial, "shell",
             "dumpsys power | grep -m1 mWakefulness"],
            capture_output=True, timeout=10)
        m = re.search(r"mWakefulness=(\w+)",
                      p.stdout.decode("utf-8", "replace"))
        return m.group(1) if m else "?"
    except Exception:
        return "?"


def screen_keepalive():
    """息屏自动唤醒，保证画面流持续有帧。"""
    if not _keepalive_enabled:
        print("[keep] 已禁用（HOK_KEEPALIVE=0）", flush=True)
        return
    time.sleep(8)                     # 等流先起好，别和启动抢 adb
    while not _stop.is_set():
        try:
            st = _awake_state(SERIAL)
            if st in ("Asleep", "Dozing"):
                print(f"[keep] 检测到 {st} → 发送 KEYCODE_WAKEUP", flush=True)
                subprocess.run(
                    ["adb", "-s", SERIAL, "shell",
                     "input keyevent KEYCODE_WAKEUP"],
                    capture_output=True, timeout=10)
                time.sleep(1.5)
                # 顺手把 keyguard 也撤掉（有些机型唤醒后仍停在锁屏）
                if os.environ.get("HOK_KEEPALIVE_DISMISS", "1") != "0":
                    subprocess.run(
                        ["adb", "-s", SERIAL, "shell",
                         "wm dismiss-keyguard"],
                        capture_output=True, timeout=10)
        except Exception as e:
            print(f"[keep] error: {e}", flush=True)
        time.sleep(15)


def decide_worker():
    """自动操作主循环：真实策略（autopilot.py），无尽头直到网页点停止。"""
    global _state
    import autopilot          # 懒加载：torch 导入慢，不能在模块级阻塞看板启动
    t0 = time.time()
    pilot = autopilot.AutoPilot(touch, DEV_W, DEV_H)
    last_pkg_at = 0.0
    last_pkg = ""
    # 初始按「不在游戏」处理：第一次包名查询失败时也不会误判成在游戏，
    # 避免把手机桌面/其他 App 的画面当成王者菜单去点。
    in_game = False
    while not _stop.is_set():
        with _lock:
            if not _state["running"]:
                break
        frame = stream.latest() if stream else None
        if frame is None:
            time.sleep(0.1)
            continue

        step_t0 = time.perf_counter()
        now = time.time()
        # 包名守卫每 2.5 秒查一次即可（每次约 150-300ms）
        if now - last_pkg_at > 2.5:
            pkg = pkg_guard.focused_pkg_quick(SERIAL)
            # 无线抖包时 dumpsys 可能超时返回 unknown；此时保持上次判定，
            # 不要因为一次查询失败就误判「不在游戏」而停掉自动流程。
            if pkg != "unknown":
                in_game = pkg == pkg_guard.PKG
                last_pkg = pkg
            last_pkg_at = now

        try:
            res = pilot.step(frame, in_game_pkg=in_game)
            step_ms = (time.perf_counter() - step_t0) * 1000
            mode = "ingame" if res.get("scene") == "ingame" else "menu"
            with _lock:
                _state.update({
                    "mode": mode,
                    "scene": res.get("scene", "-"),
                    "action": res.get("action", "-"),
                    "tap": res.get("tap"),
                    "confidence": round(float(res.get("confidence", 0.0)), 2),
                    "step_ms": round(step_ms, 1),
                    "step": _state["step"] + 1,
                    "elapsed": round(time.time() - t0, 1),
                    "ok": _state["ok"] + 1,
                    "note": res.get("note", ""),
                    "attacks": pilot.attacks_total,
                    "skills": pilot.skills_total,
                    "moves": pilot.moves_total,
                })
            _log.append({"t": time.strftime("%H:%M:%S"),
                         "scene": res.get("scene", "-"),
                         "action": res.get("action", "-"),
                         "ms": round(step_ms, 1)})
        except Exception as e:
            with _lock:
                _state["fail"] += 1
                _state["last_err"] = str(e)[:120]
            time.sleep(0.3)
        time.sleep(0.35)


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _send(self, code, body, ctype="application/json"):
        self.send_response(code)
        self.send_header("Content-Type", ctype + "; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def _json(self, o, code=200):
        self._send(code, json.dumps(o, ensure_ascii=False).encode("utf-8"))

    # ---------- 网页操控（remote control）----------
    def _body_json(self) -> dict:
        try:
            n = int(self.headers.get("Content-Length") or 0)
            if n <= 0 or n > 65536:
                return {}
            raw = self.rfile.read(n)
            v = json.loads(raw.decode("utf-8", "replace"))
            return v if isinstance(v, dict) else {}
        except Exception:
            return {}

    def _screen(self) -> tuple[int, int]:
        """当前该用的设备坐标尺寸（按画面内容区方向自动判断）。

        注意：不要用模块级 DEV_W/DEV_H。那两个是给 autopilot 用的
        "横屏基准"（宽>高），而网页操控要按**当前实际方向**换算，
        否则竖屏时 x/y 会互换，点哪都偏。
        """
        with _bbox_lock:
            b = list(_bbox)
        if b[2] <= 0 or b[3] <= 0:
            b = [0, 0, _canvas_wh()[0], _canvas_wh()[1]]
        return _device_dims_for_bbox(b)

    def _do_input(self):
        """处理 /api/input：把**画面坐标**换算成设备坐标后注入。

        网页只发画面像素（px, py），换算全在这里做：
          1) bbox = 内容区在 480x216 画布里的位置（黑边之外）
          2) 相对位置 = (px - bbox.x) / bbox.w
          3) 设备坐标 = 相对位置 × 设备尺寸
        这样网页端完全不用知道黑边、分辨率、转屏。
        """
        if not allow_remote:
            self._json({"ok": False, "err": "远程操控已关闭（HOK_REMOTE=0）"}, 403)
            return
        d = self._body_json()
        kind = str(d.get("kind") or "tap")
        # bbox 优先用高清流算的：竖屏内容在高清画布里的比例更精确，
        # 且网页点高清图时发的就是高清画布坐标。
        bx, by, bw, bh = current_bbox()
        if bw <= 0 or bh <= 0:
            cw, chh = _canvas_wh()
            bx, by, bw, bh = 0, 0, cw, chh
        dw, dh = self._screen()

        def to_dev(px, py):
            rx = (float(px) - bx) / float(bw)
            ry = (float(py) - by) / float(bh)
            # 夹到 [0,1]，防止网页算出界把点击送到黑边外的无意义位置
            rx = min(1.0, max(0.0, rx))
            ry = min(1.0, max(0.0, ry))
            return int(round(rx * dw)), int(round(ry * dh))

        try:
            if kind == "tap":
                x, y = to_dev(d.get("x", 0), d.get("y", 0))
                ok = touch.tap(x, y)
                self._json({"ok": bool(ok), "kind": kind, "dev": [x, y]})
            elif kind == "swipe":
                x1, y1 = to_dev(d.get("x1", 0), d.get("y1", 0))
                x2, y2 = to_dev(d.get("x2", 0), d.get("y2", 0))
                ms = int(max(60, min(3000, d.get("ms", 220))))
                ok = touch.swipe(x1, y1, x2, y2, ms)
                self._json({"ok": bool(ok), "kind": kind,
                            "dev": [x1, y1, x2, y2]})
            elif kind == "key":
                code = int(d.get("code", 0))
                # 明确禁止 BACK：游戏内会弹"是否退出"，点确定直接退到桌面
                if code in (4, 187):
                    self._json({"ok": False,
                                "err": "KEYCODE_BACK 已禁用（会弹退出游戏对话框）"},
                               400)
                    return
                ok = touch._run(f"input keyevent {code}")
                self._json({"ok": bool(ok), "kind": kind, "code": code})
            elif kind == "text":
                t = str(d.get("text", ""))[:200]
                # input text 不接受空格与特殊字符，空格用 %s 表示
                safe = t.replace(" ", "%s")
                ok = touch._run(f'input text "{safe}"')
                self._json({"ok": bool(ok), "kind": kind})
            elif kind == "wake":
                ok = touch._run("input keyevent KEYCODE_WAKEUP")
                self._json({"ok": bool(ok), "kind": kind})
            else:
                self._json({"ok": False, "err": "unknown kind"}, 400)
        except Exception as e:
            self._json({"ok": False, "err": str(e)[:160]}, 500)

    def do_GET(self):
        p = self.path.split("?")[0]
        if p in ("/", "/index.html"):
            fp = os.path.join(HERE, "phone.html")
            if os.path.exists(fp):
                with open(fp, "rb") as f:
                    self._send(200, f.read(), "text/html")
            else:
                self._send(404, b"phone.html missing", "text/plain")
        elif p in ("/remote", "/remote.html"):
            fp = os.path.join(HERE, "remote.html")
            if os.path.exists(fp):
                with open(fp, "rb") as f:
                    self._send(200, f.read(), "text/html")
            else:
                self._send(404, b"remote.html missing", "text/plain")
        elif p == "/nav.js":
            # 统一导航条：本机与服务器共用同一份源文件（hok-bot/nav.js）
            fp = os.path.join(HERE, "nav.js")
            if os.path.exists(fp):
                self.send_response(200)
                self.send_header("Content-Type", "application/javascript; charset=utf-8")
                self.send_header("Cache-Control", "no-cache")
                self.end_headers()
                with open(fp, "rb") as f:
                    self.wfile.write(f.read())
            else:
                self._send(404, b"nav.js missing", "text/plain")
        elif p == "/api/view":
            # 画面几何信息：网页据此做坐标映射与提示
            with _frame_lock:
                have = bool(_frame_jpeg)
            hd = hd_alive()
            if hd:
                with _hd_lock:
                    b = list(_hd_bbox)
                    hdlen = len(_hd_jpeg)
                cw, ch = _hd_wh()
            else:
                b = current_bbox()
                hdlen = 0
                cw, ch = _canvas_wh()
            dw, dh = self._screen()
            with _lock:
                fps = _state.get("fps", 0)
            with _rot_lock:
                rot = _cur_rotation
            if rot < 0:
                rot = 0        # 还没测出来：按竖屏报，别在这里阻塞 adb
            # 【关键：把"流是否真的活着"和"多久没新帧"报给前端】
            #   前端原来只能靠"我多久没收到新图"判断，但 h264 只在画面变化时
            #   出帧 —— 手机停在菜单不动时几十秒没有新帧，流其实完全正常，
            #   页面却报"画面中断（检查设备连接）"。号主看到的一会儿一句就是它。
            #   这里额外给出：
            #     stream_alive  = 最近 10 秒收到过数据（进程/链路都活着）
            #     last_rx_age   = 距上次收到字节多少秒
            #     last_frame_age= 距上次解出画面多少秒（可能很大，属正常）
            sa = bool(stream is not None and stream.alive())
            now = time.time()
            rx_age = round(now - stream.last_rx_at, 1) \
                if (stream is not None and stream.last_rx_at) else None
            fr_age = round(now - stream.last_frame_at, 1) \
                if (stream is not None and stream.last_frame_at) else None
            self._json({
                "ok": True,
                "frame": have,
                "stream_alive": sa,
                "last_rx_age": rx_age,
                "last_frame_age": fr_age,
                "hd": hd,
                "hd_bytes": hdlen,
                "hd_size": (getattr(_hd, "size", None) or hd_size_now())
                           if hd else None,
                "bbox": b,
                "canvas_w": cw,
                "canvas_h": ch,
                "dev": [dw, dh],
                # 屏幕方向：号主要求"他横我也横"，网页据此提示与校验
                "rotation": rot,
                "orientation": "landscape" if rot in (1, 3) else "portrait",
                "allow_click": allow_click,
                "allow_remote": allow_remote,
                "touch": type(touch).__name__ if touch else None,
                "fps": fps,
            })
        elif p == "/api/frame":
            with _frame_lock:
                data = _frame_jpeg
            if data:
                self._send(200, data, "image/jpeg")
            else:
                self._send(204, b"", "image/jpeg")
        elif p == "/api/hd":
            # 高清单帧（网页「高清」用）。未开启时返回 204。
            if not hd_alive():
                self._send(204, b"", "image/jpeg")
                return
            with _hd_lock:
                data = _hd_jpeg
            if data:
                self._send(200, data, "image/jpeg")
            else:
                self._send(204, b"", "image/jpeg")
        elif p == "/api/state":
            with _lock:
                st = dict(_state)
            # 同样带上流活性，前端不必再猜
            st["stream_alive"] = bool(stream is not None and stream.alive())
            now = time.time()
            st["last_frame_age"] = round(now - stream.last_frame_at, 1) \
                if (stream is not None and stream.last_frame_at) else None
            st["has_frame"] = bool(_frame_jpeg)
            self._json(st)
        elif p == "/api/device":
            if "now=1" in self.path:
                self._json(sample_device())      # 按钮：立即采集一次
            else:
                with _device_lock:
                    self._json(dict(_device))
        elif p == "/api/log":
            self._json(list(_log))
        elif p == "/favicon.ico":
            self._send(204, b"")
        else:
            self._send(404, b"not found", "text/plain")

    def do_POST(self):
        global _worker
        p = self.path.split("?")[0]
        if p == "/api/start":
            with _lock:
                _state["running"] = True
                _state["mode"] = "menu"
                _state["step"] = 0
                _state["ok"] = 0
                _state["fail"] = 0
                _state["note"] = ""
            _stop.clear()
            if _worker is None or not _worker.is_alive():
                _worker = threading.Thread(target=decide_worker, daemon=True)
                _worker.start()
            self._json({"ok": True, "msg": "已启动自动对局"})
        elif p == "/api/stop":
            with _lock:
                _state["running"] = False
                _state["mode"] = "idle"
                _state["action"] = "已停止"
            self._json({"ok": True, "msg": "已停止"})
        elif p == "/api/input":
            self._do_input()
        elif p == "/api/hd/start":
            body = self._body_json()
            self._json(start_hd(int(body.get("seconds", 180))))
        elif p == "/api/hd/stop":
            self._json(stop_hd())
        else:
            self._json({"error": "unknown"}, 404)


def main():
    global stream, touch
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 8771

    print("=" * 62, flush=True)
    print("真机实时可视化看板 · 自动对局", flush=True)
    print(f"  设备: {SERIAL}  分辨率 {DEV_W}x{DEV_H}", flush=True)
    print(f"  地址: http://127.0.0.1:{port}", flush=True)
    print(f"  操控: http://127.0.0.1:{port}/remote", flush=True)
    unsafe = os.environ.get("HOK_UNSAFE") == "1"
    print(f"  AI 点击: {'真实点击' if unsafe else '只观察（需 HOK_UNSAFE=1）'}",
          flush=True)
    print(f"  网页操控: {'开启' if allow_remote else '关闭（HOK_REMOTE=0）'}",
          flush=True)
    print("=" * 62, flush=True)

    # 【可靠性】先占住端口，再启动画面流：
    # 设备不可达时 RealStream.start() 会长时间重试，若先起流再起 HTTP，
    # 看板会一直"连接被拒绝"（实测手机断网时卡住 30 秒以上）。
    srv = ThreadingHTTPServer(("127.0.0.1", port), Handler)

    print("启动手机画面流…", flush=True)
    stream = RealStream(SERIAL).start()
    touch = StableTouch(SERIAL)

    # 可选低延迟触摸后端（默认关闭，需 HOK_TOUCH=maatouch 显式开启）
    # 失败时自动回退 adb input，绝不影响主流程。
    if os.environ.get("HOK_TOUCH") == "maatouch":
        try:
            from maatouch_touch import MaaTouch
            mt = MaaTouch(SERIAL)
            if mt.start():
                touch = mt
                print(f"触摸后端: MaaTouch ({mt.max_x}x{mt.max_y}, "
                      f"{mt.max_contacts} 触点)", flush=True)
            else:
                print(f"! MaaTouch 启动失败，回退 adb input: {mt.err}", flush=True)
        except Exception as e:
            print(f"! MaaTouch 不可用，回退 adb input: {e}", flush=True)
    if stream.latest() is None:
        # 首帧可能因设备端编码器被上一次 screenrecord 占用而延迟；
        # 不要因此退出，后台流会自动重试，网页稍后就能出画面。
        print("⚠ 首帧超时，后台继续重试（网页稍后自动出画面）", flush=True)
    else:
        print(f"✓ 画面就绪 {stream.latest().shape}", flush=True)

    threading.Thread(target=capture_loop, daemon=True).start()
    threading.Thread(target=device_loop, daemon=True).start()
    # 横竖屏跟随：号主要求"他横我也横，他竖我也竖"
    threading.Thread(target=rotation_watch, daemon=True).start()
    # 息屏保活：h264 只在画面变化时出帧，息屏就断流，必须自动唤醒
    threading.Thread(target=screen_keepalive, daemon=True).start()

    try:
        srv.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        _stop.set()
        if stream:
            stream.stop()
    return 0


if __name__ == "__main__":
    sys.exit(main())
