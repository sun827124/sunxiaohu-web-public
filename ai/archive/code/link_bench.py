"""链路基准测试：一次跑完，给出「能不能把画面提到 20fps」的结论。

用法（手机 adb 可达时）：
    python link_bench.py                  # 默认 serial
    python link_bench.py --serial 192.168.137.210:38331

依次测：
    1) ping RTT
    2) adb push 吞吐（判断 WiFi 省电是否在生效）
    3) 息屏状态下的 screenrecord 产出
    4) 唤醒 + 最低亮度下的产出（4M 码率 960x540）
    5) 帧率统计（用通知栏下拉动画制造画面变化，绝不在游戏内滑动）

注意：全程不点游戏内任何按钮。若前台是游戏，测试会自动跳过动态部分。
"""

import argparse
import os
import re
import subprocess
import sys
import time

import av

try:
    from bot_base import SERIAL as DEFAULT_SERIAL   # 统一走「USB 优先」探测
except Exception:
    DEFAULT_SERIAL = os.environ.get("HOK_SERIAL", "604d6cf50820")
TMP_LOCAL = os.path.join(os.path.dirname(os.path.abspath(__file__)), "_bench.h264")
TMP_DEV = "/sdcard/_bench.h264"
GAMES = ("com.tencent.tmgp.sgame", "com.tencent.tmgp.sgamece")


def adb(serial, *args, timeout=60):
    p = subprocess.run(["adb", "-s", serial] + list(args),
                       capture_output=True, timeout=timeout)
    return p.returncode, p.stdout.decode("utf-8", "replace"), p.stderr.decode("utf-8", "replace")


def sh(serial, cmd, timeout=60):
    return adb(serial, "shell", cmd, timeout=timeout)


def check(serial):
    rc, out, err = adb(serial, "get-state")
    if "device" not in out:
        print("!! adb 不可用：%s %s" % (out.strip(), err.strip()[:120]))
        return False
    return True


def ping(serial):
    ip = serial.split(":")[0]
    p = subprocess.run(["ping", "-n", "4", "-w", "2000", ip],
                       capture_output=True, text=True, errors="ignore")
    vals = re.findall(r"[=<]\s*(\d+)\s*ms", p.stdout)
    if not vals:
        return None
    return sum(int(v) for v in vals) / len(vals)


def push_throughput(serial):
    """用 2MB 文件测上行吞吐，判断是否被 WiFi 省电限速。"""
    f = os.path.join(os.path.dirname(TMP_LOCAL), "_bench_push.bin")
    if not os.path.exists(f):
        with open(f, "wb") as fp:
            fp.write(os.urandom(2 * 1024 * 1024))
    t0 = time.time()
    rc, out, err = adb(serial, "push", f, "/data/local/tmp/_bench_push.bin", timeout=120)
    dt = time.time() - t0
    return (2.0 / dt) if dt > 0 else 0.0, dt


def front_pkg(serial):
    rc, out, _ = sh(serial, "dumpsys window | grep -m1 mCurrentFocus")
    m = re.search(r"([a-zA-Z0-9_.]+)/", out)
    return m.group(1) if m else "?"


def count_h264_frames(path, chunk=16384):
    """用 CodecContext 直接解析 h264 裸流，统计可解码帧数（与 real_stream 同一路径）。"""
    codec = av.CodecContext.create("h264", "r")
    n = 0
    try:
        with open(path, "rb") as fp:
            while True:
                buf = fp.read(chunk)
                if not buf:
                    break
                for pkt in codec.parse(buf):
                    for _ in codec.decode(pkt):
                        n += 1
            for _ in codec.decode():
                n += 1
    except Exception:
        pass
    return n


def record(serial, seconds, size, bitrate, animate):
    """设备端单会话录制；animate 时用通知栏下拉动画制造画面变化。"""
    sh(serial, "rm -f %s" % TMP_DEV)
    if animate:
        cmd = ("(screenrecord --output-format=h264 --size=%s --bit-rate=%s "
               "--time-limit=%d %s &); sleep 0.6; "
               "for i in 1 2 3 4 5 6; do input swipe 540 5 540 900 200; "
               "sleep 0.4; input swipe 540 900 540 5 200; sleep 0.4; done; "
               "sleep %d; ls -l %s"
               % (size, bitrate, seconds, TMP_DEV, max(1, seconds - 5), TMP_DEV))
    else:
        cmd = ("screenrecord --output-format=h264 --size=%s --bit-rate=%s "
               "--time-limit=%d %s; ls -l %s"
               % (size, bitrate, seconds, TMP_DEV, TMP_DEV))
    t0 = time.time()
    rc, out, err = sh(serial, cmd, timeout=seconds + 90)
    wall = time.time() - t0
    adb(serial, "pull", TMP_DEV, TMP_LOCAL, timeout=180)
    size_bytes = os.path.getsize(TMP_LOCAL) if os.path.exists(TMP_LOCAL) else 0

    frames, dur = 0, 0.0
    if size_bytes > 1000:
        # 【实测】av.open(format="h264") 在 PyAV 19 下解不出帧（demuxer 探测失败），
        # 改用与 real_stream 相同的 CodecContext 手动喂包。
        frames = count_h264_frames(TMP_LOCAL)
        dur = wall
    fps = (frames / dur) if dur else 0.0
    return size_bytes, frames, dur, fps, wall


def report(name, data):
    print("\n== %s ==" % name)
    for k, v in data.items():
        print("   %-14s %s" % (k, v))


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--serial", default=DEFAULT_SERIAL)
    ap.add_argument("--seconds", type=int, default=12)
    a = ap.parse_args()

    print("设备: %s" % a.serial)
    if not check(a.serial):
        return 2

    rtt = ping(a.serial)
    report("网络", {"ping RTT": ("%.0f ms" % rtt) if rtt else "不通"})

    mbps, dt = push_throughput(a.serial)
    report("adb 上行（当前屏幕状态）", {"吞吐": "%.2f MB/s" % mbps, "耗时": "%.2f s" % dt})

    pkg = front_pkg(a.serial)
    print("\n前台包名: %s" % pkg)
    in_game = pkg in GAMES

    # 1) 当前（多半是息屏）状态
    size_b, frames, dur, fps, wall = record(a.serial, a.seconds, "960x540", "4M", False)
    report("息屏/当前状态 960x540@4M", {"字节": size_b, "帧数": frames,
                                        "时长": "%.1fs" % dur, "fps": "%.1f" % fps})

    # 2) 唤醒 + 最低亮度
    sh(a.serial, "svc power stayon true; input keyevent 224; "
                 "settings put system screen_brightness 1; "
                 "settings put system screen_brightness_mode 0")
    time.sleep(3)
    mbps2, dt2 = push_throughput(a.serial)
    report("adb 上行（已唤醒）", {"吞吐": "%.2f MB/s" % mbps2, "耗时": "%.2f s" % dt2})

    size_b2, frames2, dur2, fps2, wall2 = record(
        a.serial, a.seconds, "960x540", "4M", animate=not in_game)
    report("唤醒 960x540@4M（%s）" % ("静止" if in_game else "通知栏动画"),
           {"字节": size_b2, "帧数": frames2, "时长": "%.1fs" % dur2, "fps": "%.1f" % fps2})

    print("\n--- 结论参考 ---")
    print("上行 <0.5MB/s  → WiFi 在省电，必须保持唤醒（stayon）")
    print("fps <10        → 码率/分辨率要降，或链路太差")
    print("fps >=15       → 现有 screenrecord 管线够用，不必换 scrcpy 取流")
    sh(a.serial, "svc power stayon false; rm -f %s" % TMP_DEV)
    for f in (TMP_LOCAL,):
        try:
            if os.path.exists(f):
                os.remove(f)
        except OSError as e:      # Windows 上文件可能仍被占用，忽略即可
            print("  (忽略清理失败: %s)" % e)
    return 0


if __name__ == "__main__":
    sys.exit(main())