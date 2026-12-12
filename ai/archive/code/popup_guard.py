"""弹窗守卫 —— 自动化运行前先清障。

【为什么必须单独做这一层】
实测被三类弹窗打断过自动化流程：
  1. 「呵护双眼 请您休息一下」健康提示（累计在线时长触发）
  2. 「进入队列失败」逃脱惩罚提示
  3. 「适龄提示」「公告」开屏弹窗
它们覆盖在原界面之上，会让模型把界面判错（弹窗画面在训练集里不存在）。

识别思路：弹窗都有共同特征——中央有大面积半透明遮罩 + 底部若干按钮，
整体亮度下降、中央区域边缘密度低。
"""
from __future__ import annotations

import time

import cv2
import numpy as np

import bot_base as b

W, H = 2800, 1260


def detect_popup(f: np.ndarray) -> bool:
    """判断是否有弹窗遮挡。

    【实测标定的弹性判据】
    弹窗形状各异（多按钮 / 单按钮 / 纯公告蓝色面板），但共同点是：
      A. 中央区域像一块「均匀的遮罩面板」（局部颜色接近，std 偏低）
      B. 且满足下列之一：
         · 按钮带里有 ≥2 个中等尺寸亮块（健康提示/多按钮弹窗）
         · 中央蓝色占比高 + 右上角有白色 X（版本更新公告）

    实测数据：
      「呵护双眼」  center std≈41.5 mean≈101.9，按钮带 3 块
      「版本更新公告」center 大片均匀蓝，右上白 X，底部无按钮
      「进入队列失败」center 偏暗，底部单个蓝「确定」
    """
    h, w = f.shape[:2]
    center = f[int(h * 0.22):int(h * 0.68), int(w * 0.22):int(w * 0.78)]
    if center.size == 0:
        return False
    std_c = float(center.std())
    mean_c = float(center.mean())

    # 面板必须"比较均匀"，正常游戏画面中央 std 通常 > 70
    if std_c > 62 or mean_c < 22:
        return False

    # --- A. 多按钮弹窗 ---
    band = f[int(h * 0.55):int(h * 0.72), int(w * 0.30):int(w * 0.74)]
    n_btn = 0
    if band.size:
        g = cv2.cvtColor(band, cv2.COLOR_BGR2GRAY)
        _, m = cv2.threshold(g, 150, 255, cv2.THRESH_BINARY)
        m = cv2.morphologyEx(m, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8))
        n, _, st, _ = cv2.connectedComponentsWithStats(m, 8)
        for i in range(1, n):
            x, y, ww, hh, a = st[i]
            if a > 2000 and 60 < ww < 220 and 30 < hh < 110:
                n_btn += 1
    if n_btn >= 2:
        return True

    # --- B. 蓝色公告面板 + 右上白色 X ---
    hsv_c = cv2.cvtColor(center, cv2.COLOR_BGR2HSV)
    blue_ratio = float(cv2.inRange(hsv_c, (95, 55, 70), (130, 255, 255)).mean())
    if blue_ratio > 30:
        xr = f[int(h * 0.04):int(h * 0.24), int(w * 0.70):int(w * 0.88)]
        if xr.size:
            gx = cv2.cvtColor(xr, cv2.COLOR_BGR2GRAY)
            _, mx = cv2.threshold(gx, 185, 255, cv2.THRESH_BINARY)
            nx, _, stx, _ = cv2.connectedComponentsWithStats(mx, 8)
            for i in range(1, nx):
                if stx[i][4] > 250:
                    return True

    return False


def find_buttons(f: np.ndarray) -> list[tuple[int, int]]:
    """找弹窗底部按钮（蓝色/金色矩形），按 x 排序。"""
    h, w = f.shape[:2]
    band = f[int(h * 0.58):int(h * 0.72), int(w * 0.30):int(w * 0.74)]
    if band.size == 0:
        return []
    hsv = cv2.cvtColor(band, cv2.COLOR_BGR2HSV)
    # 蓝色按钮 + 金色按钮
    blue = cv2.inRange(hsv, (90, 60, 100), (130, 255, 255))
    gold = cv2.inRange(hsv, (10, 80, 100), (45, 255, 255))
    mask = cv2.bitwise_or(blue, gold)
    mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((11, 11), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(mask, 8)
    out = []
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        if a > 10000 and 100 < ww < 400 and 35 < hh < 150:
            out.append((int(ce[i][0]) + int(w * 0.30),
                        int(ce[i][1]) + int(h * 0.58)))
    out.sort()
    return out


def find_close_x(f: np.ndarray) -> tuple[int, int] | None:
    """找弹窗右上角的白色 X 关闭按钮（公告类弹窗只有它，没有底部按钮）。"""
    h, w = f.shape[:2]
    xr = f[int(h * 0.03):int(h * 0.26), int(w * 0.66):int(w * 0.90)]
    if xr.size == 0:
        return None
    gx = cv2.cvtColor(xr, cv2.COLOR_BGR2GRAY)
    _, mx = cv2.threshold(gx, 185, 255, cv2.THRESH_BINARY)
    mx = cv2.morphologyEx(mx, cv2.MORPH_CLOSE, np.ones((5, 5), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(mx, 8)
    best = None
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        # X 形：面积几百到几千，宽高接近
        if 250 < a < 8000 and 0.5 < ww / max(hh, 1) < 2.2:
            cx = int(ce[i][0]) + int(w * 0.66)
            cy = int(ce[i][1]) + int(h * 0.03)
            if best is None or a > best[0]:
                best = (a, cx, cy)
    return (best[1], best[2]) if best else None


def clear(timeout=8.0, verbose=True, adb=None) -> int:
    """反复关弹窗直到画面稳定。返回关闭次数。

    【重要】adb 参数可显式传入 StableAdb 实例。
    不传则回落 bot_base（它绑定 USB 序列号）。
    踩过的坑：只连无线时 popup_guard 仍用 bot_base 的 USB 序列号截图，
    拿到空/错图导致弹窗识别失效，公告弹窗一直不关。

    点击优先级：
      1. 底部按钮（多按钮弹窗：健康提示/惩罚提示）→ 点最左（通常是「确定」）
      2. 右上白 X（公告类弹窗，底部无按钮）
      3. 兜底：屏幕中央偏下
    """
    import numpy as _np

    def _grab():
        if adb is not None:
            return cv2.imdecode(_np.frombuffer(adb.screencap(), _np.uint8),
                                cv2.IMREAD_COLOR)
        return b.screencap()

    def _tap(x, y):
        if adb is not None:
            adb.tap(x, y)
        else:
            b.tap(x, y)

    closed = 0
    t0 = time.time()
    while time.time() - t0 < timeout:
        try:
            f = _grab()
        except Exception as e:
            if verbose:
                print(f"    截图失败，停止清弹窗: {e}")
            break
        if f is None or not detect_popup(f):
            break

        btns = find_buttons(f)
        if btns:
            tx, ty = btns[0]
            if verbose:
                print(f"    关闭弹窗(按钮) @({tx},{ty})，共 {len(btns)} 个按钮")
            _tap(tx, ty)
        else:
            x = find_close_x(f)
            if x:
                if verbose:
                    print(f"    关闭弹窗(X) @{x}")
                _tap(*x)
            else:
                if verbose:
                    print("    检测到弹窗但找不到按钮/X，按中央兜底")
                _tap(int(W * 0.50), int(H * 0.637))
        closed += 1
        time.sleep(1.8)
    return closed


if __name__ == "__main__":
    f = b.screencap("popup_check.png")
    print(f"画面 mean={float(f.mean()):.1f}")
    print(f"有弹窗: {detect_popup(f)}")
    print(f"按钮: {find_buttons(f)}")
    n = clear()
    print(f"关闭 {n} 个弹窗")
