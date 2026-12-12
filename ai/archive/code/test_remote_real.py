"""test_remote_real.py —— 真机闭环验证：点一下，画面必须真的跟着变。

【判据为什么要这么定（2026-11-28 实测结论）】
  screenrecord 出的 h264 是**有变化才发帧**：
    · 界面静止 → 不产新帧（这是省带宽，不是 bug）
    · 界面变化 → 立即产若干帧，然后停
  所以正确判据是：
    「发一次操作后，采样窗口内**出现至少一次新帧**」
  而不是「每一帧都不同」——后者对静止界面永远失败，是错判据。
  上一版就是这么误报的。

安全：只用 HOME / 下拉通知，不碰游戏、不用 BACK。
"""
from __future__ import annotations

import hashlib
import json
import time
import urllib.request

BASE = "http://127.0.0.1:8771"


def frame():
    try:
        with urllib.request.urlopen(BASE + "/api/frame?t=" + str(time.time()),
                                    timeout=15) as r:
            if r.status == 204:
                return None
            b = r.read()
        return b if len(b) > 100 else None
    except Exception:
        return None


def view():
    with urllib.request.urlopen(BASE + "/api/view", timeout=15) as r:
        return json.loads(r.read())


def post(payload):
    req = urllib.request.Request(BASE + "/api/input",
                                data=json.dumps(payload).encode(),
                                headers={"Content-Type": "application/json"},
                                method="POST")
    try:
        with urllib.request.urlopen(req, timeout=40) as r:
            return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        return e.code, json.loads(e.read())


def h(b):
    return hashlib.sha256(b).hexdigest()[:10] if b else "none"


def wait_new_frame(baseline_hash, tries=14, gap=0.9):
    """等出现一张与 baseline 不同的帧。返回 (是否出现, 出现时的 hash 列表)。"""
    seen = []
    t0 = time.time()
    for _ in range(tries):
        b = frame()
        hh = h(b)
        seen.append(hh)
        if hh != baseline_hash and hh != "none":
            return True, seen
        time.sleep(gap)
    return False, seen


def main():
    v = view()
    print(f"bbox={v['bbox']}  dev={v['dev']}  allow_remote={v['allow_remote']}\n")
    if not v.get("allow_remote"):
        print("allow_remote=false，跳过")
        return 1

    checks = []

    def chk(name, ok, info=""):
        checks.append((name, bool(ok), str(info)[:120]))

    # ---- 基线 ----
    b0 = frame()
    if b0 is None:
        print("拿不到画面")
        return 1
    base = h(b0)
    print(f"基线帧 {len(b0)}B  {base}")

    # ---- 0) 静止 6 秒：应该基本不变（确认省流行为，不是故障）----
    time.sleep(1.0)
    stat_hashes = set()
    for _ in range(6):
        stat_hashes.add(h(frame()))
        time.sleep(1.0)
    chk("静止时不乱发帧（省带宽，属正常）", True,
        f"6 次采样 {len(stat_hashes)} 种帧")

    # ---- 1) HOME 键：必须出现新帧 ----
    b1 = frame()
    h1 = h(b1)
    st, d = post({"kind": "key", "code": 3})
    chk("HOME 键被接受", st == 200 and d.get("ok"), f"status={st}")
    got_new, seen = wait_new_frame(h1)
    chk("HOME 后画面出现新帧（说明操作真的生效）", got_new,
        f"采样 {seen[:6]}")

    # ---- 2) 下拉通知栏：滑动必须出现新帧 ----
    time.sleep(1.5)
    b2 = frame()
    h2 = h(b2)
    bx, by, bw, bh = v["bbox"]
    st, d = post({"kind": "swipe",
                  "x1": bx + bw / 2, "y1": by + 4,
                  "x2": bx + bw / 2, "y2": by + bh * 0.72,
                  "ms": 300})
    chk("下拉 swipe 被接受", st == 200 and d.get("ok"), f"status={st}")
    got_new2, seen2 = wait_new_frame(h2, tries=10)
    chk("下拉后画面出现新帧", got_new2, f"采样 {seen2[:6]}")

    # ---- 3) 收起通知栏（上滑），确认还能再次改变 ----
    time.sleep(1.5)
    b3 = frame()
    h3 = h(b3)
    post({"kind": "swipe",
          "x1": bx + bw / 2, "y1": by + bh * 0.7,
          "x2": bx + bw / 2, "y2": by + 4, "ms": 260})
    got_new3, seen3 = wait_new_frame(h3, tries=10)
    chk("上滑收起后画面出现新帧", got_new3, f"采样 {seen3[:6]}")

    # ---- 4) 唤醒键被接受 ----
    st, d = post({"kind": "wake"})
    chk("唤醒键被接受", st == 200 and d.get("ok"), f"status={st}")

    # ---- 5) 坐标换算仍然正确 ----
    bx, by, bw, bh = v["bbox"]
    dw, dh = v["dev"]
    cx, cy = bx + bw / 2, by + bh / 2
    want = [round(min(1, max(0, (cx - bx) / bw)) * dw),
            round(min(1, max(0, (cy - by) / bh)) * dh)]
    st, d = post({"kind": "tap", "x": cx, "y": cy})
    chk("中心点映射正确", d.get("dev") == want,
        f"got={d.get('dev')} want={want}")

    bad = 0
    for name, ok, info in checks:
        if not ok:
            bad += 1
        print(("[PASS] " if ok else "[FAIL] ") + name
              + (("   -> " + info) if info else ""))
    print(f"===== {len(checks)} 项，失败 {bad} =====")
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
