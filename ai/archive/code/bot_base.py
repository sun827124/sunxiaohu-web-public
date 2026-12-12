"""王者荣耀自动化基座：坐标系统 + 界面识别 + 安全点击。

【坐标系统 —— 最容易踩的坑，务必先读】
- `wm size` 报的是竖屏原生 1260x2800，但王者强制横屏。
- 实际帧缓冲（exec-out screencap -p 得到、`input tap` 作用）是 **2800 x 1260**（宽 x 高）。
- 截图工具/聊天预览把它缩放到 2000x900，缩放比 1400/1000 = 1.4。
  所以：真实坐标 = 预览坐标 * 1.4（x 和 y 同比例，因为两者都是 20:9）。

其他实测结论：
- 锁屏 PIN 界面是 FLAG_SECURE，截图必然全黑，只能盲输密码。
- 屏幕亮度被设成 1 会导致截图几乎全黑；power 键切换可重置显示管线。
- QQ 授权弹窗是 WebView，uiautomator 只暴露「取消」，点「同意」必须靠颜色定位。
- `input` 每事件 60-100ms；无 root + SELinux enforcing 无法直写 evdev。
"""
from __future__ import annotations

import os
import subprocess
import time
from dataclasses import dataclass

import cv2
import numpy as np

# 项目已迁移到工作区 /王者荣耀AI训练/hok-bot（原 hok-bot）。
# 连接策略（号主铁律：USB 优先）：
#   1. 环境变量 HOK_SERIAL 显式指定时，直接用
#   2. USB 序列号在线 → USB
#   3. USB 不在 → 无线 192.168.1.124:5555（已固化端口）
#   4. 都不在 → 取 `adb devices` 里第一个 device，供别的设备沿用
USB_SERIAL = "604d6cf50820"             # Redmi Note 9（M2010J19SC/lime），2026-11-30 尾插修好后的真机 USB 串号
USB_SERIAL_ALT = "10CF6604XN002ZR"      # vivo iQOO Neo10（备用机）
WIFI_SERIAL = os.environ.get("HOK_WIFI_SERIAL", "192.168.1.124:5555")  # 旧的无线地址，已失效但留作兜底


def _alive(serial: str) -> bool:
    """`adb devices` 里的 device 只是链路登记，TCP 那条随时可能已死；
    真发一条命令才算可用（mDNS 串号形如 adb-xxx._adb-tls-connect._tcp）。"""
    try:
        p = subprocess.run(["adb", "-s", serial, "shell", "echo ok"],
                           capture_output=True, timeout=6)
        return b"ok" in p.stdout
    except Exception:
        return False


def resolve_serial() -> str:
    """按「USB 优先」选一个真实可用的设备（探活通过才返回）。"""
    env = os.environ.get("HOK_SERIAL")
    if env:
        return env
    try:
        p = subprocess.run(["adb", "devices"], capture_output=True, timeout=8)
        out = p.stdout.decode("utf-8", "replace")
        online = [ln.split("\t", 1)[0].strip()
                  for ln in out.splitlines()[1:] if "\tdevice" in ln]
        # 候选顺序：主力 USB → 备用 USB → 固化 WIFI → 其余（无线调试 mDNS 串号）
        seen: set[str] = set()
        for s in [USB_SERIAL, USB_SERIAL_ALT, WIFI_SERIAL] + online:
            if s in seen or s not in online:
                continue
            seen.add(s)
            if _alive(s):
                return s
        if online:
            return online[0]
    except Exception:
        pass
    return WIFI_SERIAL


SERIAL = resolve_serial()

# 横屏实际帧缓冲
W, H = 2800, 1260
PREVIEW_W, PREVIEW_H = 2000, 900
SCALE = W / PREVIEW_W            # = 1.4


def sh(cmd: str, timeout: float = 60.0) -> str:
    p = subprocess.run(["adb", "-s", SERIAL, "shell", cmd],
                       capture_output=True, timeout=timeout)
    return p.stdout.decode("utf-8", "replace").strip()


def screencap(path: str | None = None) -> np.ndarray:
    p = subprocess.run(["adb", "-s", SERIAL, "exec-out", "screencap", "-p"],
                       capture_output=True, timeout=30)
    data = p.stdout
    if path:
        with open(path, "wb") as f:
            f.write(data)
    return cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)


def tap(x: int, y: int, hold_ms: int = 0) -> None:
    if hold_ms:
        sh(f"input swipe {int(x)} {int(y)} {int(x)} {int(y)} {int(hold_ms)}", timeout=15)
    else:
        sh(f"input tap {int(x)} {int(y)}", timeout=15)


def tap_pv(px: int, py: int, hold_ms: int = 0) -> None:
    """用预览坐标点按（自动 ×1.4 换算）。"""
    tap(int(round(px * SCALE)), int(round(py * SCALE)), hold_ms)


def swipe(x1, y1, x2, y2, ms=180) -> None:
    sh(f"input swipe {int(x1)} {int(y1)} {int(x2)} {int(y2)} {int(ms)}", timeout=15)


def swipe_pv(px1, py1, px2, py2, ms=180) -> None:
    swipe(int(px1 * SCALE), int(py1 * SCALE), int(px2 * SCALE), int(py2 * SCALE), ms)


def find_color_boxes(frame: np.ndarray, lo_bgr, hi_bgr, min_area=3000):
    """找指定颜色的所有大连通块，按面积降序。"""
    mask = cv2.inRange(frame, np.array(lo_bgr), np.array(hi_bgr))
    mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8))
    n, _, stats, cents = cv2.connectedComponentsWithStats(mask, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, area = stats[i]
        if area >= min_area:
            out.append({"area": int(area), "bbox": (int(x), int(y), int(w), int(h)),
                        "center": (int(cents[i][0]), int(cents[i][1]))})
    out.sort(key=lambda d: -d["area"])
    return out


def is_black(frame: np.ndarray, thresh=5.0) -> bool:
    return float(frame.mean()) < thresh


def ensure_awake() -> bool:
    f = screencap()
    if is_black(f):
        sh("input keyevent KEYCODE_POWER", timeout=15)
        time.sleep(1.8)
        return True
    return False


def unlock(pin="827124") -> bool:
    ensure_awake()
    if "true" not in sh("dumpsys window | grep -m1 isKeyguardShowing"):
        return True
    sh("input swipe 630 2400 630 700 180", timeout=15)
    time.sleep(1.2)
    sh(f"input text {pin}", timeout=15)
    time.sleep(0.5)
    sh("input keyevent 66", timeout=15)
    time.sleep(1.8)
    return "true" not in sh("dumpsys window | grep -m1 isKeyguardShowing")


def focus() -> str:
    return sh("dumpsys window | grep -m1 mCurrentFocus")


@dataclass
class Scene:
    name: str
    confidence: float
    note: str = ""


def classify(frame: np.ndarray) -> Scene:
    gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
    mean = float(gray.mean())
    if mean < 6:
        return Scene("black_or_secure", 0.99, "全黑：息屏或 FLAG_SECURE")
    edges = cv2.Canny(gray, 60, 160)
    density = float((edges > 0).mean())
    if density > 0.10:
        return Scene("in_game", 0.6, "高边缘密度")
    if density > 0.05:
        return Scene("menu", 0.7, "大厅/菜单")
    return Scene("loading", 0.5, "加载或纯色")


if __name__ == "__main__":
    print("focus:", focus())
    f = screencap("_probe.png")
    print("shape:", f.shape, "mean:", round(float(f.mean()), 1))
    print("scene:", classify(f))
