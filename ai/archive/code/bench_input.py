"""测量 input 通道的真实端到端延迟，并探测可用的加速方案。"""
import subprocess
import time


def sh(serial, cmd, timeout=60):
    p = subprocess.run(["adb", "-s", serial, "shell", cmd],
                       capture_output=True, timeout=timeout)
    return p.stdout.decode("utf-8", "replace"), p.stderr.decode("utf-8", "replace")


def timed(serial, cmd, n=5):
    """在设备上用 toybox 的 date 打点，绕开主机 RTT。"""
    script = (
        f"t0=$($(which date) +%s%N 2>/dev/null || date +%s); "
    )
    # 用 /proc/uptime 更可靠（单位秒，小数）
    cmd2 = (
        'S=$(cat /proc/uptime | cut -d" " -f1); '
        f'for i in $(seq 1 {n}); do {cmd}; done; '
        'E=$(cat /proc/uptime | cut -d" " -f1); '
        f'echo "scale=3; ({n} * 0) " >/dev/null; '
        'awk -v s=$S -v e=$E -v n=' + str(n) + ' "BEGIN{printf \\"%.1f ms/cmd total=%.0fms\\", (e-s)*1000/n, (e-s)*1000}"'
    )
    out, err = sh(serial, cmd2, timeout=120)
    return out.strip(), err.strip()


if __name__ == "__main__":
    import sys
    s = sys.argv[1]
    cases = [
        ("input tap 630 1400", "tap"),
        ("input motionevent DOWN 630 1400", "mt DOWN"),
        ("input motionevent MOVE 640 1400", "mt MOVE"),
        ("input motionevent UP 640 1400", "mt UP"),
        ("input keyevent 0", "keyevent"),
        ("true", "shell 空命令基线"),
    ]
    for cmd, label in cases:
        out, err = timed(s, cmd, n=5)
        print(f"{label:16s} {cmd:34s} -> {out}  {err[:60]}")

    # 探测可用的加速器
    print("\n=== 探测加速器 ===")
    for probe, label in [
        ("which app_process", "app_process"),
        ("which dalvikvm", "dalvikvm"),
        ("which java", "java"),
        ("ls /system/framework/*.jar 2>/dev/null | head -3", "framework jars"),
        ("which sh; getprop ro.build.type", "build type"),
    ]:
        out, _ = sh(s, probe)
        print(f"{label:16s} -> {out.strip()[:120]}")
