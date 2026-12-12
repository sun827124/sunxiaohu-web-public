"""局内操作能力测试 —— 用实测数据量化"能做什么、不能做什么"。

【对局内可用的输入方式】
王者的操作：
  - 移动：点地面（Tap-to-move）或按住左下摇杆拖动
  - 平A：右下角攻击按钮（按住可连发）
  - 技能：右下 3 个技能按钮，可点击或用摇杆瞄准
  - 回城/恢复/闪现：底部小按钮

注入能力 15 tap/s，所以：
  ✓ 点地面移动（每次点击改变目的地）
  ✓ 点击技能按钮释放
  ✓ 点击回城/恢复
  ✗ 按住摇杆持续拖动（需要 >30Hz 的连续 MOVE 事件）
  ✗ 拖动技能瞄准（同上）

本脚本实测每一项，输出可行性结论。
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260

# 局内关键坐标（从实际对局截图测得）
UI = {
    "joystick":     (330, 1090),    # 左下摇杆中心
    "attack":       (2320, 1090),   # 右下普攻
    "skill1":       (1935, 1120),   # 一技能
    "skill2":       (2020, 1010),   # 二技能
    "skill3":       (2120, 900),    # 三技能
    "recall":       (1620, 1140),   # 回城
    "heal":         (1730, 1140),   # 恢复
    "flash":        (1830, 1140),   # 闪现
    "tap_move_pt":  (1400, 700),    # 点地面移动的目标点
    "minimap":      (150, 150),     # 小地图中心
}


def mean(f):
    return float(f.mean())


def diff(a, b_):
    return float(cv2.absdiff(a, b_).mean())


def detect_hud(f):
    """检测是否在对局内：左下摇杆圈 + 右下技能圈。"""
    joy = f[950:1250, 150:520]
    skill = f[850:1250, 1850:2500]
    if joy.size == 0 or skill.size == 0:
        return False, 0.0, 0.0
    je = float((cv2.Canny(cv2.cvtColor(joy, cv2.COLOR_BGR2GRAY), 40, 120) > 0).mean())
    se = float((cv2.Canny(cv2.cvtColor(skill, cv2.COLOR_BGR2GRAY), 40, 120) > 0).mean())
    return (je > 0.03 and se > 0.03), je, se


def test_tap_move() -> dict:
    """测点地面移动：点远处，看小地图上英雄位置是否变化。"""
    f1 = b.screencap("t_move1.png")
    mm1 = f1[20:330, 20:330].copy()
    b.tap(*UI["tap_move_pt"])
    time.sleep(0.8)
    f2 = b.screencap("t_move2.png")
    mm2 = f2[20:330, 20:330]
    d = diff(mm1, mm2)
    return {"测试": "点地面移动", "小地图变化": round(d, 2),
            "可用": d > 1.0}


def test_skill() -> dict:
    """测技能释放：点一技能，看技能圈是否变化（CD 转圈）。"""
    f1 = b.screencap("t_sk1.png")
    sk1 = f1[1050:1200, 1880:2000].copy()
    b.tap(*UI["skill1"])
    time.sleep(0.6)
    f2 = b.screencap("t_sk2.png")
    sk2 = f2[1050:1200, 1880:2000]
    d = diff(sk1, sk2)
    return {"测试": "点技能按钮", "技能区变化": round(d, 2),
            "可用": d > 1.0}


def test_attack() -> dict:
    """测普攻：连点攻击按钮。"""
    f1 = b.screencap("t_at1.png")
    r1 = f1[1000:1200, 2250:2450].copy()
    for _ in range(3):
        b.tap(*UI["attack"])
        time.sleep(0.1)
    time.sleep(0.5)
    f2 = b.screencap("t_at2.png")
    r2 = f2[1000:1200, 2250:2450]
    d = diff(r1, r2)
    return {"测试": "连点普攻(3次)", "攻击区变化": round(d, 2),
            "可用": d > 1.0}


def test_recall() -> dict:
    """测回城。"""
    f1 = b.screencap("t_rc1.png")
    b.tap(*UI["recall"])
    time.sleep(1.5)
    f2 = b.screencap("t_rc2.png")
    d = diff(f1, f2)
    return {"测试": "点回城", "全屏变化": round(d, 2), "可用": d > 1.0}


def measure_inject_rate(n=20) -> float:
    """测连续点击的真实速率。"""
    t0 = time.perf_counter()
    for i in range(n):
        b.tap(1400 + i * 5, 700)
    dt = time.perf_counter() - t0
    return n / dt


if __name__ == "__main__":
    print("=== 0. 确认在对局内 ===")
    f = b.screencap("hud.png")
    ok, je, se = detect_hud(f)
    print(f"  HUD 检测: {ok}  (摇杆边缘 {je:.3f}, 技能区边缘 {se:.3f})")
    print(f"  画面 mean={mean(f):.1f}")
    if not ok:
        print("  ⚠ 可能不在对局内，后续测试结果仅供参考")

    print("\n=== 1. 注入速率 ===")
    rate = measure_inject_rate(20)
    print(f"  {rate:.1f} tap/s")

    print("\n=== 2. 各项操作可行性 ===")
    results = []
    for fn, name in [(test_tap_move, "点地面移动"),
                     (test_skill, "技能释放"),
                     (test_attack, "普攻"),
                     (test_recall, "回城")]:
        try:
            r = fn()
            results.append(r)
            print(f"  {r['测试']:16s} 变化={list(r.values())[1]:7} "
                  f"→ {'✓可用' if r['可用'] else '✗无效'}")
        except Exception as e:
            print(f"  {name} 异常: {e}")

    b.screencap("t_final.png")
    print(f"\n结论: 注入 {rate:.0f} tap/s，"
          f"{sum(1 for r in results if r['可用'])}/{len(results)} 项操作可用")
