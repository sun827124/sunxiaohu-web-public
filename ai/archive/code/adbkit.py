"""ADB 基础封装：截屏 / 注入触摸 / 按键 / 应用控制。

Windows 下统一用 adb.exe（PATH 里已有 platform-tools 37.0.1）。
所有坐标都是手机物理像素（1260x2800 @ 560dpi）。
"""
from __future__ import annotations

import subprocess
import threading
import time


class ADB:
    def __init__(self, serial: str | None = None):
        self.serial = serial
        self._lock = threading.Lock()

    # ---------- 底层 ----------
    def _base(self, *args: str) -> list[str]:
        return ["adb"] + (["-s", self.serial] if self.serial else []) + list(args)

    def run(self, *args: str, timeout: float = 30.0, binary: bool = False):
        with self._lock:
            p = subprocess.run(self._base(*args), capture_output=True, timeout=timeout)
        return p.stdout if binary else p.stdout.decode("utf-8", "replace")

    def shell(self, cmd: str, timeout: float = 30.0) -> str:
        return self.run("shell", cmd, timeout=timeout)

    # ---------- 截图 ----------
    def screencap(self, path: str | None = None) -> bytes:
        """exec-out 方式，少一次设备端落盘。实测约 0.8s，只适合静态识别。"""
        data = self.run("exec-out", "screencap", "-p", binary=True, timeout=20)
        if path:
            with open(path, "wb") as f:
                f.write(data)
        return data

    # ---------- 输入 ----------
    def tap(self, x: int, y: int) -> None:
        self.shell(f"input tap {int(x)} {int(y)}")

    def swipe(self, x1: int, y1: int, x2: int, y2: int, ms: int = 200) -> None:
        self.shell(f"input swipe {int(x1)} {int(y1)} {int(x2)} {int(y2)} {int(ms)}")

    def key(self, code: str | int) -> None:
        self.shell(f"input keyevent {code}")

    def text(self, s: str) -> None:
        """仅 ASCII 安全；中文走 input text 会丢字。"""
        self.shell("input text " + s.replace(" ", "%s"))

    # ---------- 应用 ----------
    def start_app(self, pkg: str) -> str:
        return self.shell(f"monkey -p {pkg} -c android.intent.category.LAUNCHER 1")

    def force_stop(self, pkg: str) -> str:
        return self.shell(f"am force-stop {pkg}")

    def current_focus(self) -> str:
        out = self.shell("dumpsys window | grep -m1 mCurrentFocus")
        return out.strip()

    def is_keyguard_showing(self) -> bool:
        return "isKeyguardShowing=true" in self.shell("dumpsys window | grep isKeyguardShowing")

    def screen_size(self) -> tuple[int, int]:
        out = self.shell("wm size")
        # Physical size: 1260x2800
        for line in out.splitlines():
            if "Physical size" in line:
                wh = line.split(":")[-1].strip()
                w, h = wh.split("x")
                return int(w), int(h)
        return 1260, 2800

    def keep_awake(self, on: bool = True) -> None:
        self.shell(f"svc power stayon {'true' if on else 'false'}")

    def screen_on(self) -> None:
        self.shell("input keyevent KEYCODE_WAKEUP")


class Shell:
    """常驻 adb shell，免去每次 input 的进程启动开销（约 40-80ms/次 → 约 2-5ms）。"""

    def __init__(self, serial: str | None = None):
        self.proc = subprocess.Popen(
            ["adb"] + (["-s", serial] if serial else []) + ["shell"],
            stdin=subprocess.PIPE,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )

    def send(self, cmd: str) -> None:
        if self.proc.poll() is not None:
            raise RuntimeError("adb shell 已退出")
        self.proc.stdin.write((cmd + "\n").encode())
        self.proc.stdin.flush()

    def tap(self, x, y):
        self.send(f"input tap {int(x)} {int(y)}")

    def swipe(self, x1, y1, x2, y2, ms=200):
        self.send(f"input swipe {int(x1)} {int(y1)} {int(x2)} {int(y2)} {int(ms)}")

    def close(self):
        try:
            self.proc.stdin.close()
            self.proc.terminate()
        except Exception:
            pass


if __name__ == "__main__":
    a = ADB()
    print("size:", a.screen_size())
    print("focus:", a.current_focus())
    print("keyguard:", a.is_keyguard_showing())
