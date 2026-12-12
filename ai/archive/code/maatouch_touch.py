"""MaaTouch 触摸后端：无 root、低延迟的触摸注入。

为什么用它（有据可查）：
- `adb shell input tap` 每次都要启动一个 input 进程（JVM），实测 60-100ms/次；
- Android 10+ 对 shell 域已 SELinux 封禁 `/dev/input`，minitouch 走不通；
- MaaTouch（MaaAssistantArknights，Apache-2.0）是 **jar**，用 `app_process` 常驻一个服务，
  通过 stdin 收指令、内部调 `injectInputEvent` 注入 —— 免 root、支持 Android 13+，
  实测延迟约 20-50ms（来源：NakanoSanku/mtc 的方案对比表）。

协议（minitouch 兼容）：
    d id x y pressure   按下
    m id x y pressure   移动
    u id                抬起
    c                   提交
    k key d/u/o         按键
    t text              文本
握手行形如：`^ 10 2340 1080 2048`（max_contacts / max_x / max_y / max_pressure）

用法：
    from maatouch_touch import MaaTouch
    t = MaaTouch(serial)
    t.start()            # push + 启动 + 读握手（失败抛异常）
    t.tap(1420, 920)
    t.swipe(900, 600, 200, 600, ms=200)
    t.stop()

注意：本模块在 adb 不可达时无法验证；坐标是**设备像素**（max_x/max_y 来自握手）。
"""

import os
import subprocess
import time

HERE = os.path.dirname(os.path.abspath(__file__))
LOCAL_JAR = os.path.join(HERE, "tools", "maatouch")
REMOTE_JAR = "/data/local/tmp/maatouch"
MAIN_CLASS = "com.shxyke.MaaTouch.App"


class MaaTouch:
    def __init__(self, serial: str, jar_local: str = LOCAL_JAR, retry: int = 3):
        self.serial = serial
        self.jar_local = jar_local
        self.retry = retry
        self.proc = None
        self.max_contacts = 10
        self.max_x = 0
        self.max_y = 0
        self.max_pressure = 100
        self.err = ""

    # ---------- 生命周期 ----------
    def _adb(self, *args, timeout=90):
        return subprocess.run(["adb", "-s", self.serial] + list(args),
                              capture_output=True, timeout=timeout)

    def _push(self):
        if not os.path.exists(self.jar_local):
            raise FileNotFoundError("maatouch jar 不存在: %s" % self.jar_local)
        need = True
        p = self._adb("shell", "ls -l %s" % REMOTE_JAR, timeout=30)
        if p.returncode == 0 and str(os.path.getsize(self.jar_local)) in p.stdout.decode("utf-8", "replace"):
            need = False
        if need:
            r = self._adb("push", self.jar_local, REMOTE_JAR, timeout=120)
            if r.returncode != 0:
                raise RuntimeError("push 失败: %s" % r.stderr.decode("utf-8", "replace")[:200])

    def _spawn(self):
        self.proc = subprocess.Popen(
            ["adb", "-s", self.serial, "shell",
             "CLASSPATH=%s app_process / %s" % (REMOTE_JAR, MAIN_CLASS)],
            stdin=subprocess.PIPE, stdout=subprocess.PIPE,
            stderr=subprocess.PIPE, bufsize=0)

        # 读握手：跳过 banner，直到出现 '^ max_contacts max_x max_y max_pressure'
        deadline = time.time() + 8.0
        while time.time() < deadline:
            line = self.proc.stdout.readline()
            if not line:
                break
            s = line.decode("utf-8", "replace").strip()
            if s.startswith("^"):
                parts = s.split()
                if len(parts) >= 5:
                    self.max_contacts = int(parts[1])
                    self.max_x = int(parts[2])
                    self.max_y = int(parts[3])
                    self.max_pressure = int(parts[4])
                    return True
        err = b""
        try:
            err = self.proc.stderr.read(200) or b""
        except Exception:
            pass
        raise RuntimeError("MaaTouch 启动未收到握手: %s" % err.decode("utf-8", "replace")[:200])

    def start(self) -> bool:
        last = None
        for _ in range(self.retry):
            try:
                self._push()
                self._spawn()
                return True
            except Exception as e:      # 设备端进程可能残留，重试前先清
                last = e
                time.sleep(0.8)
        self.err = str(last)[:200]
        return False

    def stop(self):
        if self.proc:
            try:
                self.proc.kill()
                self.proc.wait(timeout=3)
            except Exception:
                pass
            self.proc = None

    def alive(self) -> bool:
        return self.proc is not None and self.proc.poll() is None

    # ---------- 指令 ----------
    def _send(self, text: str):
        if not self.alive():
            if not self.start():
                raise RuntimeError("MaaTouch 不可用: %s" % self.err)
        self.proc.stdin.write(text.encode("utf-8"))
        self.proc.stdin.flush()

    def _tap_cmd(self, x, y, pressure=None, contact=0):
        p = pressure or max(1, self.max_pressure // 2)
        return "d %d %d %d %d\nu %d\nc\n" % (contact, int(x), int(y), p, contact)

    def tap(self, x, y, hold_ms=40) -> bool:
        p = max(1, self.max_pressure // 2)
        try:
            self._send("d 0 %d %d %d\n" % (int(x), int(y), p))
            if hold_ms > 0:
                time.sleep(hold_ms / 1000.0)
            self._send("u 0\nc\n")
            return True
        except Exception as e:
            self.err = str(e)[:120]
            return False

    def swipe(self, x1, y1, x2, y2, ms=200, steps=8) -> bool:
        p = max(1, self.max_pressure // 2)
        try:
            self._send("d 0 %d %d %d\n" % (int(x1), int(y1), p))
            step = max(1, int(ms / max(steps, 1)))
            for i in range(1, steps + 1):
                t = i / float(steps)
                x = int(x1 + (x2 - x1) * t)
                y = int(y1 + (y2 - y1) * t)
                self._send("m 0 %d %d %d\n" % (x, y, p))
                time.sleep(step / 1000.0)
            self._send("u 0\nc\n")
            return True
        except Exception as e:
            self.err = str(e)[:120]
            return False

    def key(self, keycode: int) -> bool:
        try:
            self._send("k %d o\nc\n" % int(keycode))
            return True
        except Exception as e:
            self.err = str(e)[:120]
            return False


if __name__ == "__main__":
    import sys
    serial = sys.argv[1] if len(sys.argv) > 1 else os.environ.get("HOK_SERIAL", "")
    t = MaaTouch(serial)
    ok = t.start()
    print("start", ok, "max_x", t.max_x, "max_y", t.max_y,
          "contacts", t.max_contacts, "err", t.err)
    if ok:
        n = 0
        for _ in range(20):
            t0 = time.time()
            t.tap(t.max_x // 2, t.max_y // 2, hold_ms=20)
            n += 1
        print("20 taps done")
        t.stop()