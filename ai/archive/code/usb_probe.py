"""USB 插拔实时探针：用户插/换线时，立刻看出 Windows 有没有枚举到设备。

用法：
    python usb_probe.py            # 监控 120 秒
    python usb_probe.py 300        # 监控 300 秒

判定：
    出现 VID_2717...  → 小米手机的 USB 数据通道是通的（可用 adb over USB）
    出现"未知/无法识别的设备" → 数据通了但驱动/模式问题（可修）
    什么都没出现      → 物理层不通（线只有电源 / 尾插损坏 / 口坏）
"""

import json
import subprocess
import sys
import time

PS = ("Get-PnpDevice -PresentOnly -ErrorAction SilentlyContinue | "
      "Select-Object InstanceId,FriendlyName,Status,Class | ConvertTo-Json -Compress")


def snapshot() -> dict:
    try:
        p = subprocess.run(["powershell", "-NoProfile", "-Command", PS],
                           capture_output=True, text=True, errors="ignore", timeout=30)
        data = json.loads(p.stdout) if p.stdout.strip() else []
        if isinstance(data, dict):
            data = [data]
        return {d["InstanceId"]: d for d in data if d.get("InstanceId")}
    except Exception:
        return {}


def main() -> int:
    seconds = int(sys.argv[1]) if len(sys.argv) > 1 else 120
    base = snapshot()
    print("基线设备数: %d" % len(base))
    print("现在插上手机（或换线/换口），我盯着…\n")
    t0 = time.time()
    hits = []
    while time.time() - t0 < seconds:
        cur = snapshot()
        for iid in set(cur) - set(base):
            d = cur[iid]
            name = d.get("FriendlyName") or "?"
            cls = d.get("Class") or "?"
            st = d.get("Status") or "?"
            line = "  + [%s] %s  (%s)" % (st, name, iid)
            print(line)
            if "2717" in iid:
                print("    ^^ 小米手机数据通道已枚举！可以 adb USB 连接")
            hits.append(line)
        for iid in set(base) - set(cur):
            print("  - %s" % (base[iid].get("FriendlyName") or iid))
        base = cur
        time.sleep(2)

    print("\n--- 结果 ---")
    if not hits:
        print("期间没有任何 USB 设备被枚举 → 物理层不通（线只有电源 / 尾插损坏 / 口坏）")
    else:
        print("检测到 %d 次变化，见上方日志" % len(hits))
    return 0


if __name__ == "__main__":
    sys.exit(main())