"""设备适配层 —— 换设备只需改这里，坐标自动按分辨率换算。

【为什么必须做这一层】
之前所有坐标都按 vivo V2425A（2800x1260）手工测量并写死。
现在换新设备（192.168.1.124，型号未知），如果继续写死，所有点击都会偏。

【设计】
1. 基准坐标系 BASE = (2800, 1260)，所有 ACTION 表里存的是基准坐标
2. 运行时读实际 screen size，算出 sx/sy 缩放
3. tap/坐标全部经过 scale() 换算
4. 大部分王者的按钮是按屏幕比例排布的（对战按钮在底部中央、
   摇杆在左下角等），所以等比缩放通常准确；个别不准的用
   per-device 修正表 override
"""
from __future__ import annotations

import json
import os

# 基准分辨率：所有内置坐标都是在 2800x1260 上量的
BASE_W, BASE_H = 2800, 1260

PROFILE_FILE = "device_profile.json"


class DeviceProfile:
    """记录当前设备的实际分辨率与缩放关系。"""

    def __init__(self, serial: str = "", w: int = BASE_W, h: int = BASE_H):
        self.serial = serial
        self.w = w
        self.h = h
        self.sx = w / BASE_W
        self.sy = h / BASE_H
        # 允许为个别按钮设绝对坐标覆盖（key -> (x, y)）
        self.overrides: dict[str, tuple[int, int]] = {}

    @property
    def is_base(self) -> bool:
        return self.w == BASE_W and self.h == BASE_H

    def scale(self, x: float, y: float) -> tuple[int, int]:
        """基准坐标 → 当前设备坐标。"""
        return (int(round(x * self.sx)), int(round(y * self.sy)))

    def resolve(self, key: str, base_xy: tuple[int, int]) -> tuple[int, int]:
        """取某按钮的最终坐标：优先绝对覆盖，否则等比缩放。"""
        if key in self.overrides:
            return self.overrides[key]
        return self.scale(*base_xy)

    def describe(self) -> str:
        if self.is_base:
            return f"{self.w}x{self.h}（基准，无需缩放）"
        return (f"{self.w}x{self.h}（缩放 x{self.sx:.3f} y{self.sy:.3f}）")

    # ---------- 持久化 ----------
    def save(self, path: str = PROFILE_FILE):
        data = {"serial": self.serial, "w": self.w, "h": self.h,
                "overrides": {k: list(v) for k, v in self.overrides.items()}}
        with open(path, "w", encoding="utf-8") as f:
            json.dump(data, f, ensure_ascii=False, indent=1)

    @classmethod
    def load(cls, path: str = PROFILE_FILE) -> "DeviceProfile | None":
        if not os.path.exists(path):
            return None
        try:
            with open(path, encoding="utf-8") as f:
                d = json.load(f)
            p = cls(d.get("serial", ""), d.get("w", BASE_W), d.get("h", BASE_H))
            p.overrides = {k: tuple(v) for k, v in d.get("overrides", {}).items()}
            return p
        except Exception:
            return None


def detect(adb) -> DeviceProfile:
    """从设备读横屏分辨率。

    【关键】王者是横屏游戏，但手机原生是竖屏。如果游戏没在前台，
    screencap 拿到的是竖屏图（如 1080x2340），直接当横屏用会导致
    缩放算错（实测 sx=0.386 sy=1.857，坐标全偏）。
    所以：宽高取 max/min，强制按横屏理解。
    """
    import numpy as np
    import cv2

    serial = getattr(adb, "serial", "")

    def _landscape(w, h):
        """确保宽 > 高（横屏）。"""
        return (max(w, h), min(w, h))

    # 1) 截图取真实像素（可能是竖屏，需归一化）
    try:
        data = adb.screencap()
        img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
        if img is not None:
            h, w = img.shape[:2]
            W, H = _landscape(w, h)
            return DeviceProfile(serial, W, H)
    except Exception:
        pass

    # 2) 兜底：wm size
    try:
        out = adb.shell("wm size")
        import re
        m = re.search(r"(\d+)x(\d+)", out)
        if m:
            a, b = int(m.group(1)), int(m.group(2))
            W, H = _landscape(a, b)
            return DeviceProfile(serial, W, H)
    except Exception:
        pass
    return DeviceProfile(serial)


if __name__ == "__main__":
    import stable_adb as sa
    a = sa.StableAdb()
    print(f"链路: {a.serial}")
    p = detect(a)
    print(f"分辨率: {p.describe()}")
    print(f"基准坐标 (1176,914) -> 本机 {p.scale(1176, 914)}")
    p.save()
    print(f"已保存 {PROFILE_FILE}")
