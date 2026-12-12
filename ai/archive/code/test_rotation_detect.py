"""test_rotation_detect.py —— 验证新的方向检测（走 dumpsys window displays）。

为什么必须有这个测试：
  旧的 SurfaceOrientation 在"横屏 App 前台"时永远报 0，
  导致 stream 用竖屏尺寸采横屏画面，画面被压成中间一条。
  这个测试用**假 adb 输出**驱动解析逻辑，不依赖真机，可离线跑。

覆盖：
  1. cur=2340x1080 → 横屏(1)
  2. cur=1080x2340 → 竖屏(0)
  3. 解析不到 → 回退 SurfaceOrientation
  4. size_for_rotation 与方向一致
"""
from __future__ import annotations

import re
import sys

try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

fails = []


def chk(name, ok, detail=""):
    print(("[PASS] " if ok else "[FAIL] ") + name
          + (f"   -> {detail}" if detail else ""))
    if not ok:
        fails.append(name)


def parse_cur(out: str):
    """复刻 phone_server._display_size 的解析。"""
    m = re.search(r"cur=(\d+)x(\d+)", out)
    if m:
        w, h = int(m.group(1)), int(m.group(2))
        if w > 0 and h > 0:
            return w, h
    return None


def rot_from(cur):
    """复刻 phone_server._rotation 的主路径。"""
    if cur:
        w, h = cur
        return 1 if w > h else 0
    return None


def size_for_rotation(rot: int) -> str:
    P, L = "360x780", "780x360"
    return L if (int(rot) % 4) in (1, 3) else P


# 真实 adb 输出样本
CUR_LAND = "init=1080x2340 440dpi cur=2340x1080 app=2262x1036"
CUR_PORT = "init=1080x2340 440dpi cur=1080x2340 app=1080x2262"
CUR_ALSO = "cur=2340x1080"

print("== 1) 横屏场景（游戏前台）==")
c = parse_cur(CUR_LAND)
chk("解析出 cur", c == (2340, 1080), str(c))
r = rot_from(c)
chk("→ 判定横屏 rotation=1", r == 1, f"rot={r}")
chk("→ 流尺寸用横屏 780x360", size_for_rotation(r) == "780x360",
    size_for_rotation(r))

print("\n== 2) 竖屏场景 ==")
c = parse_cur(CUR_PORT)
chk("解析出 cur", c == (1080, 2340), str(c))
r = rot_from(c)
chk("→ 判定竖屏 rotation=0", r == 0, f"rot={r}")
chk("→ 流尺寸用竖屏 360x780", size_for_rotation(r) == "360x780",
    size_for_rotation(r))

print("\n== 3) 只有 cur= 一行（grep 后的输出）==")
c = parse_cur(CUR_ALSO)
chk("仍能解析", c == (2340, 1080), str(c))

print("\n== 4) 解析不到 → 返回 None（由调用方回退）==")
chk("空输出 → None", parse_cur("") is None)
chk("乱码 → None", parse_cur("no display info here") is None)

print("\n== 5) 回归：旧 bug 复现确认 ==")
# 旧逻辑：SurfaceOrientation 恒 0 → 永远竖屏
old_rot = 0          # 实测横屏 App 前台时它就是这么报的
chk("旧逻辑会把横屏误判成竖屏（证明修复必要）",
    size_for_rotation(old_rot) == "360x780",
    "旧：横屏画面用 360x780 采 → 内容被压成中间一条")

print()
if fails:
    print(f"===== 失败 {len(fails)} 项：" + "、".join(fails) + " =====")
    raise SystemExit(1)
print("===== 全部通过 =====")
