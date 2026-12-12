"""稳定连接层 —— 借鉴 airtest_mobileauto 的重连哲学。

【为什么需要这一层】
今天实测暴露的最大问题不是 AI 不够强，而是**脚本太脆**：
  · 设备掉线两次（USB 拔插、无线断连），脚本直接抛异常退出
  · 弹窗（呵护双眼/惩罚提示/适龄提示）打断流程，脚本卡死
  · 截图偶发失败，整个回合崩掉

airtest_mobileauto 的解法（README 原文）：
  > 套壳 AirTest 函数, 多次运行失败则尝试重新连接而不是报错
  > 减少网络故障获取截图失败导致的程序终止

本文件把这套思路移植过来，并适配我们的无线调试场景：
  · 设备列表里找不到目标 → 自动尝试 mDNS 重新发现 + 重连
  · shell/screencap 失败 → 重试 N 次，中间重建 adb 连接
  · 提供 ensure_alive() 供上层在每步前调用
"""
from __future__ import annotations

import os
import re
import subprocess
import time

ADB = "adb"

# 已知 USB 序列号（vivo iQOO Neo10）。无线地址作为回落提示。
# 旧值 192.168.1.124:40749 是无线端口，被误当成 USB 序列号，
# 导致 USB 真插上时也不会被优先选中，现修正为物理序列号。
USB_SERIAL = os.environ.get("HOK_USB_SERIAL", "10CF6604XN002ZR")
WIFI_SERIAL_HINT = os.environ.get("HOK_WIFI_SERIAL", "192.168.1.124:5555")


def _run(args, timeout=60, capture=True):
    return subprocess.run([ADB, *args], capture_output=True,
                          timeout=timeout) if capture else subprocess.run(
        [ADB, *args], timeout=timeout)


def list_devices() -> list[tuple[str, str]]:
    """返回 [(serial, state), ...]。"""
    try:
        out = _run(["devices"], timeout=30).stdout.decode("utf-8", "replace")
    except Exception:
        return []
    devs = []
    for line in out.splitlines()[1:]:
        line = line.strip()
        if not line or "\t" not in line:
            continue
        serial, state = line.split("\t", 1)
        devs.append((serial.strip(), state.strip()))
    return devs


def mdns_services() -> list[str]:
    """用 adb mDNS 发现无线调试服务，返回 host:port 列表。"""
    try:
        out = _run(["mdns", "services"], timeout=20).stdout.decode("utf-8", "replace")
    except Exception:
        return []
    found = []
    for line in out.splitlines():
        m = re.search(r"(\d+\.\d+\.\d+\.\d+:\d+)", line)
        if m and "_adb-tls-connect" in line:
            found.append(m.group(1))
    return found


class StableAdb:
    """带自动重连的 adb 封装。所有操作失败都会尝试恢复一次。

    【连接优先级（号主明确要求：优先 USB）】
      1. USB 序列号在线 → 用 USB（最稳，基线延迟 136ms）
      2. USB 不在 → 回落到无线（已知地址 → mDNS 发现）
      3. 无线连着期间如果 USB 重新出现 → 自动切回 USB
    原因：无线实测基线延迟 206ms、有丢包与断连风险。
    """

    def __init__(self, serial: str | None = None, max_retry: int = 3,
                 prefer_usb: bool = True):
        env = os.environ.get("HOK_SERIAL")
        # 优先级：显式参数 > 环境变量 > USB
        self.serial = serial or env or USB_SERIAL
        self.max_retry = max_retry
        self.prefer_usb = prefer_usb
        self.reconnects = 0
        self.last_error = ""

        # ★ 关键修正：构造时必须落在一个「真实在线」的设备上。
        # 踩过的坑：直接 self.serial = USB_SERIAL，但 USB 没插时，
        # 后续所有 `adb -s <不存在的序列号> shell ...` 都静默返回空字符串
        # （不报错！），导致上层以为设备正常，实际所有命令都丢失。
        if not self.is_online() and self.prefer_usb:
            # 先试 USB（可能刚插上但 adb 还没枚举）
            if self.usb_online():
                self.serial = USB_SERIAL
            elif WIFI_SERIAL_HINT and self.is_online(WIFI_SERIAL_HINT):
                # USB 不在（当前 Redmi 的 USB 口已损坏）→ 直接用已知无线地址
                self.serial = WIFI_SERIAL_HINT
            else:
                # 都没有，交给 reconnect（mDNS / 重启 server）
                self.reconnect()

    # ---------- 连接管理 ----------
    def is_online(self, serial: str | None = None) -> bool:
        target = serial or self.serial
        return any(s == target and st == "device"
                   for s, st in list_devices())

    def usb_online(self) -> bool:
        return self.is_online(USB_SERIAL)

    def _prefer_usb_if_available(self) -> bool:
        """USB 一出现就切回 USB。"""
        if self.usb_online():
            if self.serial != USB_SERIAL:
                # 断开无线，避免两条通道并存产生歧义
                try:
                    if ":" in self.serial:
                        _run(["disconnect", self.serial], timeout=15)
                except Exception:
                    pass
                self.serial = USB_SERIAL
            return True
        return False

    def reconnect(self) -> bool:
        """尝试恢复连接。顺序固定为 USB 优先。"""
        self.reconnects += 1

        # ★ 第 0 步：只要 USB 在，立即用 USB（最高优先级）
        if self.prefer_usb and self.usb_online():
            self.serial = USB_SERIAL
            return True

        # 1) 当前设备在列表里但状态异常（offline/unauthorized）
        for s, st in list_devices():
            if s == self.serial and st != "device":
                try:
                    _run(["reconnect", "offline"], timeout=20)
                except Exception:
                    pass

        # 2) USB 重新插上但 adb 未感知 → 重启 server 让它枚举
        if self.prefer_usb and not self.usb_online():
            try:
                _run(["start-server"], timeout=20)
            except Exception:
                pass
            time.sleep(0.8)
            if self.usb_online():
                self.serial = USB_SERIAL
                return True

        # 3) 无线：重连已知地址
        if ":" in self.serial:
            try:
                _run(["connect", self.serial], timeout=20)
            except Exception:
                pass
            time.sleep(1.0)
            if self.is_online():
                return True

        # 3.5) 当前 serial 是 USB 串号但 USB 不在 → 连已知无线地址
        if (WIFI_SERIAL_HINT and ":" in WIFI_SERIAL_HINT
                and WIFI_SERIAL_HINT != self.serial):
            try:
                _run(["connect", WIFI_SERIAL_HINT], timeout=20)
            except Exception:
                pass
            time.sleep(1.0)
            if self.is_online(WIFI_SERIAL_HINT):
                self.serial = WIFI_SERIAL_HINT
                return True

        # 4) mDNS 重新发现（无线端口会变）
        for target in mdns_services():
            try:
                _run(["connect", target], timeout=20)
            except Exception:
                continue
            time.sleep(1.0)
            if self.is_online(target):
                # 发现无线后，再确认一次 USB 是否已回来（USB 优先）
                if self.prefer_usb and self.usb_online():
                    self.serial = USB_SERIAL
                else:
                    self.serial = target
                return True

        # 5) 最后的兜底：重启 adb server
        try:
            _run(["kill-server"], timeout=20)
            time.sleep(1.5)
            _run(["start-server"], timeout=30)
            time.sleep(1.5)
        except Exception:
            pass
        if self.prefer_usb and self.usb_online():
            self.serial = USB_SERIAL
            return True
        if self.is_online():
            return True
        for target in mdns_services():
            try:
                _run(["connect", target], timeout=20)
                time.sleep(1.0)
                if self.is_online(target):
                    self.serial = (USB_SERIAL if (self.prefer_usb and self.usb_online())
                                   else target)
                    return True
            except Exception:
                continue
        return False


    def ensure_alive(self) -> bool:
        """每步操作前调用：确认连接可用，不行就恢复。"""
        if self.is_online():
            # 再发个轻量命令确认真的能通（设备可能在列表里但 shell 已死）
            try:
                out = self.shell("echo __ok__", retry=1)
                if "__ok__" in out:
                    return True
            except Exception as e:
                self.last_error = f"ping failed: {e}"
        return self.reconnect()

    # ---------- 带重试的操作 ----------
    def shell(self, cmd: str, timeout: float = 60.0, retry: int | None = None) -> str:
        """执行 shell 命令。

        【踩过的坑】原判断 `returncode==0 or "error" not in err.lower()`
        太宽松：设备不存在时 adb 可能返回非 0 但 stderr 不含 "error" 字样，
        于是被当成成功、静默返回空字符串，上层以为设备正常。
        修正：returncode != 0 一律视为失败，必须重连重试。
        """
        retry = self.max_retry if retry is None else retry
        last = None
        for attempt in range(retry):
            try:
                p = _run(["-s", self.serial, "shell", cmd], timeout=timeout)
                out = p.stdout.decode("utf-8", "replace")
                err = p.stderr.decode("utf-8", "replace").strip()
                if p.returncode == 0:
                    return out.strip()
                # 非 0 退出码：记录并重试
                last = err or f"exit {p.returncode}"
            except Exception as e:
                last = str(e)
            if attempt < retry - 1:
                self.reconnect()
                time.sleep(1.0)
        self.last_error = last or "unknown"
        raise RuntimeError(f"shell 失败({retry}次): {cmd[:40]} | {self.last_error}")

    def screencap(self, path: str | None = None, retry: int | None = None) -> bytes:
        """截图，失败自动重连重试。返回 PNG 字节。"""
        retry = self.max_retry if retry is None else retry
        last = None
        for attempt in range(retry):
            try:
                p = _run(["-s", self.serial, "exec-out", "screencap", "-p"],
                         timeout=40)
                data = p.stdout
                # 合法 PNG 以 \x89PNG 开头
                if data[:4] == b"\x89PNG":
                    if path:
                        with open(path, "wb") as f:
                            f.write(data)
                    return data
                last = f"bad png ({len(data)} bytes)"
            except Exception as e:
                last = str(e)
            if attempt < retry - 1:
                self.reconnect()
                time.sleep(1.2)
        raise RuntimeError(f"截图失败({retry}次): {last}")

    def tap(self, x: int, y: int, retry: int = 2) -> None:
        self.shell(f"input tap {int(x)} {int(y)}", timeout=20, retry=retry)

    def swipe(self, x1, y1, x2, y2, ms=200, retry: int = 2) -> None:
        self.shell(f"input swipe {int(x1)} {int(y1)} {int(x2)} {int(y2)} {int(ms)}",
                   timeout=30 + ms // 100, retry=retry)

    def drag(self, x1, y1, x2, y2, ms=300, retry: int = 2) -> None:
        """持续拖动（input swipe 按 duration 全程发 MOVE，摇杆走位用）。"""
        self.swipe(x1, y1, x2, y2, ms, retry)

    def hold(self, x, y, ms=800, retry: int = 2) -> None:
        """原地长按。"""
        self.swipe(x, y, x, y, ms, retry)


if __name__ == "__main__":
    import cv2
    import numpy as np

    a = StableAdb()
    print(f"serial = {a.serial}")
    print(f"devices = {list_devices()}")
    print(f"online  = {a.is_online()}")

    print("\n=== ensure_alive ===")
    ok = a.ensure_alive()
    print(f"  {ok}  (reconnects={a.reconnects}, serial 现在 = {a.serial})")

    if ok:
        print("\n=== 带重试截图 ===")
        data = a.screencap("stable_test.png")
        img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_COLOR)
        print(f"  {img.shape}  mean={float(img.mean()):.1f}")

        print("\n=== 带重试 shell ===")
        print("  " + a.shell("getprop ro.product.model"))
