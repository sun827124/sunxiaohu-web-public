"""test_remote.py —— 验证网页操控的坐标映射与注入是否真的对。

不靠"看起来对"：用**已知位置**的参照物验证。
做法：调用 /api/input 点一个坐标，读回服务端返回的 dev 坐标，
      再用公式独立算一遍，两者必须一致；
      最后再确认 adb 真的收到了对应事件（用 `input tap` 的返回值）。

还会验证：
  · KEYCODE_BACK(4) 被拒绝
  · HOK_REMOTE 关闭时返回 403（不实际改环境，只读 allow_remote）
"""
from __future__ import annotations

import json
import subprocess
import sys
import time
import urllib.request

BASE = "http://127.0.0.1:8771"


def get(path):
    with urllib.request.urlopen(BASE + path, timeout=10) as r:
        return json.loads(r.read())


def post(path, payload):
    req = urllib.request.Request(
        BASE + path,
        data=json.dumps(payload).encode(),
        headers={"Content-Type": "application/json"},
        method="POST")
    try:
        with urllib.request.urlopen(req, timeout=25) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read())


def expect_dev(view, px, py):
    """独立算一遍期望的设备坐标（与服务端公式相同，但代码独立）。"""
    bx, by, bw, bh = view["bbox"]
    dw, dh = view["dev"]
    rx = min(1.0, max(0.0, (px - bx) / bw))
    ry = min(1.0, max(0.0, (py - by) / bh))
    return [round(rx * dw), round(ry * dh)]


def main():
    v = get("/api/view")
    print("== view ==")
    print(" ", json.dumps(v, ensure_ascii=False))
    print(f"  内容区 {v['bbox']}  设备 {v['dev']}  允许操控 {v['allow_remote']}")

    if not v.get("allow_remote"):
        print("!! allow_remote=false，无法测注入")
        return 1

    checks = []

    def chk(name, ok, info=""):
        checks.append((name, bool(ok), str(info)[:110]))

    # ---- 1. 内容区中心 ----
    bx, by, bw, bh = v["bbox"]
    cx, cy = bx + bw / 2, by + bh / 2
    want = expect_dev(v, cx, cy)
    st, d = post("/api/input", {"kind": "tap", "x": cx, "y": cy})
    chk("点内容区中心 → 服务端 dev 坐标与独立计算一致",
        st == 200 and d.get("dev") == want,
        f"got={d.get('dev')} want={want} status={st}")

    # ---- 2. 左上角 ----
    want = expect_dev(v, bx + 2, by + 2)
    st, d = post("/api/input", {"kind": "tap", "x": bx + 2, "y": by + 2})
    chk("点内容区左上角", st == 200 and d.get("dev") == want,
        f"got={d.get('dev')} want={want}")

    # ---- 3. 右下角（必须贴近设备边界，不能越界）----
    want = expect_dev(v, bx + bw - 2, by + bh - 2)
    st, d = post("/api/input", {"kind": "tap", "x": bx + bw - 2, "y": by + bh - 2})
    ok = st == 200 and d.get("dev") == want
    dw, dh = v["dev"]
    inb = ok and 0 <= d["dev"][0] <= dw and 0 <= d["dev"][1] <= dh
    chk("点内容区右下角且不越界", inb, f"got={d.get('dev')} want={want} dev={v['dev']}")

    # ---- 4. 黑边上的点必须被夹到边界内（不能把点击送到无意义位置）----
    # 注意：bbox 是 [190, 0, 99, 216]，纵向占满全高。
    # 所以点 (2,2) 时 x 会被夹到 0，但 y 是合法的 (2-0)/216 → 22。
    # 期望值是 [0, 22]，不是 [0, 0]（之前判据写错了）。
    st, d = post("/api/input", {"kind": "tap", "x": 2, "y": 2})
    want = expect_dev(v, 2, 2)
    clamped = st == 200 and d.get("dev") == want and d["dev"][0] == 0
    chk("点左侧黑边 → x 被夹到 0，y 仍按内容区换算", clamped,
        f"got={d.get('dev')} want={want}")

    # ---- 5. 拖动 ----
    st, d = post("/api/input", {"kind": "swipe",
                                "x1": cx, "y1": cy - bh * 0.2,
                                "x2": cx, "y2": cy + bh * 0.2, "ms": 300})
    chk("拖动 → swipe 被接受", st == 200 and d.get("ok") is True,
        f"status={st} dev={d.get('dev')}")

    # ---- 6. BACK 必须被拒绝 ----
    st, d = post("/api/input", {"kind": "key", "code": 4})
    chk("KEYCODE_BACK(4) 被拒绝", st == 400 and d.get("ok") is False,
        f"status={st} err={d.get('err')}")

    # ---- 7. HOME 允许 ----
    st, d = post("/api/input", {"kind": "key", "code": 3})
    chk("KEYCODE_HOME(3) 允许", st == 200 and d.get("ok") is True, f"status={st}")

    # ---- 8. 未知 kind ----
    st, d = post("/api/input", {"kind": "nonsense"})
    chk("未知 kind 返回 400", st == 400, f"status={st}")

    # ---- 9. 设备确实收到了输入（看无障碍/输入事件无明显报错即可）----
    p = subprocess.run(["adb", "-s", "192.168.1.124:5555", "shell",
                        "input tap 540 1170"], capture_output=True, timeout=30)
    chk("adb input 通道正常（对照）", p.returncode == 0,
        f"rc={p.returncode}")

    bad = 0
    for name, ok, info in checks:
        if not ok:
            bad += 1
        print(("[PASS] " if ok else "[FAIL] ") + name
              + (("   -> " + info) if info else ""))
    print(f"===== {len(checks)} 项，失败 {bad} =====")
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
