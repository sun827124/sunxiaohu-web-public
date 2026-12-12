"""包名守卫 —— 最重要的一道安全闸。

【为什么必须有】
实测踩坑：手机停在天猫/微信等第三方 App 上（不在王者里），但界面分类器
仍把它判成 mode5v5（conf 0.51），脚本于是往社交 App 上乱点。
根因：分类器只认识「游戏内界面」，没有「不在游戏」这一档。

【做法】
每步先查 mCurrentFocus 的包名：
  · 是 com.tencent.tmgp.sgame → 才允许继续决策点击
  · 不是 → 判定 out_of_game，可选自动拉起游戏，绝不乱点
这比任何视觉分类都可靠，因为包名是系统事实而非像素推测。
"""
from __future__ import annotations

import re

PKG = "com.tencent.tmgp.sgame"
LAUNCH = f"{PKG}/{PKG}.SGameActivity"


def focused_pkg(adb) -> str:
    """返回当前前台包名；拿不到返回 unknown。

    【实测确定的优先级（Android 17 / vivo 上验证）】
    1. `dumpsys activity activities | grep topResumedActivity` —— **最可靠**
       游戏跑起来后，实测只有它能返回正确的 com.tencent.tmgp.sgame。
    2. `dumpsys window | grep mCurrentFocus` —— 常见但会返回 null
       （实测游戏在前台时 mCurrentFocus 和 mFocusedApp 都是 null！）
    3. `dumpsys activity top | grep ACTIVITY` —— **不可靠**，
       实测游戏在前台时它返回的还是 com.bbk.launcher2（过时数据）
    4. Window 列表兜底

    教训：一度用 dumpsys activity top 判断，导致游戏明明开着却报「不在游戏内」。
    """
    # 1) topResumedActivity（最可靠）
    try:
        out = adb.shell("dumpsys activity activities | grep -m1 topResumedActivity",
                        retry=2)
        m = re.search(r"u0\s+([A-Za-z0-9_.]+)/", out)
        if m:
            return m.group(1)
    except Exception:
        pass

    # 2) mCurrentFocus
    try:
        out = adb.shell("dumpsys window | grep -m1 mCurrentFocus", retry=2)
        m = re.search(r"u0\s+([A-Za-z0-9_.]+)/", out)
        if m:
            return m.group(1)
    except Exception:
        pass

    # 3) mFocusedApp
    try:
        out = adb.shell("dumpsys window | grep -m1 mFocusedApp", retry=1)
        m = re.search(r"u0\s+([A-Za-z0-9_.]+)/", out)
        if m:
            return m.group(1)
    except Exception:
        pass

    # 4) Window 列表兜底
    try:
        out = adb.shell("dumpsys window | grep -m5 'Window #'", retry=1)
        for line in out.splitlines():
            m = re.search(r"com\.[A-Za-z0-9_.]+", line)
            if m:
                return m.group(0)
    except Exception:
        pass

    return "unknown"


def in_game(adb) -> bool:
    return focused_pkg(adb) == PKG


def is_home_or_other(pkg: str) -> str:
    """粗分类，便于日志理解。"""
    if pkg == PKG:
        return "game"
    if pkg == "unknown":
        return "unknown(可能是息屏/加载中)"
    if "launcher" in pkg or pkg.startswith("com.android."):
        return "system/launcher"
    return f"other({pkg})"


def ensure_game(adb, launch: bool = True, wait: float = 12.0,
                settle: float = 0.0) -> bool:
    """确保在前台的是王者。不在就（可选）拉起。

    【实测教训】游戏冷启动时会被其他 App 抢前台：
    实测启动王者后 12 秒，前台被 com.ss.android.ugc.aweme（抖音）抢占，
    游戏退到后台。所以拉起后要**持续确认**，被抢就再抢回来。
    """
    import time

    pkg = focused_pkg(adb)
    if pkg == PKG:
        return True
    if not launch:
        return False

    # 最多抢 3 次（应对启动期间被其他 App 抢占）
    for attempt in range(3):
        try:
            adb.shell(f"am start -n {LAUNCH}", timeout=30, retry=2)
        except Exception:
            return False
        t0 = time.time()
        last = ""
        while time.time() - t0 < wait:
            time.sleep(2.0)
            last = focused_pkg(adb)
            if last == PKG:
                # 再过 6 秒复核一次，防止刚进来又被抢走
                time.sleep(6.0)
                if focused_pkg(adb) == PKG:
                    return True
                break
        # 被抢走了，记录并重试
        if last != PKG:
            continue
    return focused_pkg(adb) == PKG


if __name__ == "__main__":
    import stable_adb as sa
    a = sa.StableAdb()
    pkg = focused_pkg(a)
    print(f"前台包名: {pkg}")
    print(f"分类: {is_home_or_other(pkg)}")
    print(f"在王者内: {in_game(a)}")

def focused_pkg_quick(serial: str, timeout: float = 8.0) -> str:
    """快速取前台包名（只做两次短路查询）。

    专供实时循环用：面板循环调用不能等 4 个回退路径。

    【实测修正（Redmi Note 9 / MIUI 14 / Android 12）】
    这台设备的 `dumpsys activity activities` 里**没有 topResumedActivity 行**，
    只有 mResumedActivity；照抄旧实现会让实时循环永远返回 unknown，
    于是 decide_worker 每一帧都判「不在游戏内」，自动操作根本不会启动。
    现在改为：先看 mCurrentFocus（本机有效、开销小），
    再回退 mResumedActivity / topResumedActivity。
    """
    import subprocess

    probes = (
        "dumpsys window | grep -m1 mCurrentFocus",
        "dumpsys activity activities | grep -m1 -E "
        "'mResumedActivity|topResumedActivity'",
    )
    for cmd in probes:
        try:
            p = subprocess.run(
                ["adb", "-s", serial, "shell", cmd],
                capture_output=True, timeout=timeout)
            out = p.stdout.decode("utf-8", "replace")
        except Exception:
            continue
        m = re.search(r"u0\s+([A-Za-z0-9_.]+)/", out)
        if m:
            return m.group(1)
    return "unknown"
