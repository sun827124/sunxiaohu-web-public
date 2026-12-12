"""test_keepalive.py —— 验证息屏保活真的有效。

不靠"看了代码觉得对"，直接制造故障再观察恢复：
  1. 记录当前 Awake 状态
  2. 主动 `input keyevent KEYCODE_SLEEP` 让手机息屏
  3. 确认确实睡着了
  4. 等保活线程（15 秒轮询）把它叫醒
  5. 断言重新 Awake 且画面流继续出帧
"""
import json
import subprocess
import sys
import time
import urllib.request

try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

S = "192.168.1.124:5555"
API = "http://127.0.0.1:8771"
fails = []


def chk(name, ok, detail=""):
    print(("[PASS] " if ok else "[FAIL] ") + name + (f"   -> {detail}" if detail else ""))
    if not ok:
        fails.append(name)


def sh(cmd, t=20):
    try:
        p = subprocess.run(["adb", "-s", S, "shell", cmd],
                           capture_output=True, text=True, timeout=t)
        return ((p.stdout or "") + (p.stderr or "")).strip()
    except Exception as e:
        return "ERR " + str(e)


def awake():
    out = sh("dumpsys power | grep -m1 mWakefulness")
    for k in ("Awake", "Asleep", "Dozing"):
        if k in out:
            return k
    return "?"


def view():
    try:
        with urllib.request.urlopen(API + "/api/view", timeout=20) as r:
            return json.loads(r.read())
    except Exception as e:
        return {"error": str(e)}


print("== 1) 初始状态 ==")
p0 = awake()
print(f"   mWakefulness = {p0}")
v0 = view()
chk("起始时画面有帧", bool(v0.get("frame")), str(v0.get("bbox")))

print("\n== 2) 强制息屏 ==")
sh("input keyevent KEYCODE_SLEEP")
time.sleep(3)
p1 = awake()
print(f"   mWakefulness = {p1}")
chk("确实睡着了（前提成立）", p1 in ("Asleep", "Dozing"), p1)

print("\n== 3) 等保活线程唤醒（最长 40 秒）==")
woke = False
for i in range(20):
    time.sleep(2)
    p = awake()
    if p == "Awake":
        woke = True
        print(f"   第 {2*(i+1)} 秒：已唤醒")
        break
    if (i + 1) % 5 == 0:
        print(f"   {2*(i+1)} 秒，仍是 {p}")
chk("保活自动把手机唤醒", woke, awake())

print("\n== 4) 唤醒后画面继续 ==")
time.sleep(4)
v1 = view()
chk("画面恢复有帧", bool(v1.get("frame")), str(v1.get("bbox")))

print()
if fails:
    print(f"===== 失败 {len(fails)} 项：" + "、".join(fails) + " =====")
    raise SystemExit(1)
print("===== 全部通过 =====")
