"""设备会话管理：唤醒、解锁、保持常亮、收起通知栏。"""
import subprocess
import time


def sh(serial, cmd, timeout=60):
    p = subprocess.run(["adb", "-s", serial, "shell", cmd],
                       capture_output=True, timeout=timeout)
    return p.stdout.decode("utf-8", "replace").strip()


def ensure_screen(serial, pin="827124"):
    """确保屏幕亮着且在桌面/应用层，不在锁屏。"""
    # 1. 永不息屏（需要 WRITE_SETTINGS 之外的途径：svc power stayon 不需要）
    sh(serial, "svc power stayon true")
    sh(serial, "settings put system screen_off_timeout 2147483647")
    # 2. 唤醒
    sh(serial, "input keyevent KEYCODE_WAKEUP")
    time.sleep(0.6)
    # 3. 收起通知栏（避免 overlay 挡住应用）
    sh(serial, "cmd statusbar collapse")
    time.sleep(0.4)
    # 4. 解锁
    kg = sh(serial, "dumpsys window | grep -m1 isKeyguardShowing")
    if "true" in kg:
        sh(serial, "input swipe 630 2300 630 700 180")
        time.sleep(0.8)
        # 有密码就走密码
        if "true" in sh(serial, "dumpsys window | grep -m1 isKeyguardShowing"):
            sh(serial, f"input text {pin}")
            time.sleep(0.3)
            sh(serial, "input keyevent 66")
            time.sleep(1.2)
    # 5. 再收一次（解锁后可能又弹）
    sh(serial, "cmd statusbar collapse")
    time.sleep(0.3)
    return {
        "wake": sh(serial, "dumpsys power | grep -m1 mWakefulness"),
        "keyguard": sh(serial, "dumpsys window | grep -m1 isKeyguardShowing"),
        "focus": sh(serial, "dumpsys window | grep -m1 mCurrentFocus"),
    }


if __name__ == "__main__":
    import sys, json
    s = sys.argv[1]
    print(json.dumps(ensure_screen(s), indent=2, ensure_ascii=False))
