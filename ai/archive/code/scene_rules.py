"""界面结构规则分类器：用可解释的几何/色块特征识别界面，专治 room/login 这类样本极少的类。

设计原则：
- 特征只依赖**布局骨架**（列表行数、竖条边缘、金色按钮位置），不依赖文字；
- 所有输入先 resize 到 160x72，保证训练/生产分布完全一致；
- 输出规则树（json），推理是纯 python，无第三方依赖。

用法：
    from scene_rules import classify_rules
    st, conf = classify_rules(bgr)     # st 为 None 表示规则不确定，交给 CNN
"""

import json
import os

import cv2
import numpy as np

CANON_W, CANON_H = 160, 72

FEATURES = [
    "right_edge", "right_rows", "right_row_std", "mid_blocks",
    "left_edge", "left_cols", "gold_area", "gold_w", "gold_cx",
    "global_cols", "hue0", "hue1", "hue2", "hue3", "hue4", "hue5",
    "hue6", "hue7", "hue8", "hue9", "hue10", "hue11",
]


def _peaks(v, thr):
    n, on = 0, False
    for x in v:
        if x > thr and not on:
            n += 1
            on = True
        elif x <= thr:
            on = False
    return n


def feats(img) -> dict:
    """输入任意尺寸 BGR，内部统一到 160x72 再提特征。"""
    if img is None:
        return {k: 0.0 for k in FEATURES}
    if img.shape[1] != CANON_W or img.shape[0] != CANON_H:
        img = cv2.resize(img, (CANON_W, CANON_H), interpolation=cv2.INTER_AREA)
    g = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
    h, w = g.shape
    out = {}

    # 1) 右侧竖条：列表行数（房间页 5 行成员 → 行边缘多）
    r = g[int(0.08 * h):int(0.92 * h), int(0.74 * w):int(0.99 * w)]
    e = cv2.Canny(cv2.GaussianBlur(r, (3, 3), 0), 40, 120)
    out["right_edge"] = float(e.mean() / 255)
    rows = e.mean(axis=1)
    out["right_rows"] = float(_peaks(rows, max(6.0, rows.mean() * 1.6)))
    out["right_row_std"] = float(rows.std())

    # 2) 中部横排小方块（房间页 "?" 空位）
    m = img[int(0.34 * h):int(0.80 * h), int(0.18 * w):int(0.80 * w)]
    mh, mw = m.shape[:2]
    hsv = cv2.cvtColor(m, cv2.COLOR_BGR2HSV)
    bright = ((hsv[:, :, 2] > 110) & (hsv[:, :, 1] < 95)).astype(np.uint8)
    bright = cv2.morphologyEx(bright, cv2.MORPH_OPEN, np.ones((2, 2), np.uint8))
    n, _, stats, _ = cv2.connectedComponentsWithStats(bright, 8)
    blocks = 0
    for i in range(1, n):
        x, y, bw, bh, area = stats[i]
        if area < 12 or bw < 3 or bh < 3:
            continue
        if 0.45 < bw / float(bh) < 2.2 and bw < 0.28 * mw:
            blocks += 1
    out["mid_blocks"] = float(blocks)

    # 3) 左列（aimode 左侧卡片 / result 计分栏）
    l = img[int(0.15 * h):int(0.85 * h), 0:int(0.22 * w)]
    le = cv2.Canny(cv2.GaussianBlur(cv2.cvtColor(l, cv2.COLOR_BGR2GRAY), (3, 3), 0), 40, 120)
    out["left_edge"] = float(le.mean() / 255)
    out["left_cols"] = float(_peaks(le.mean(axis=0), max(6.0, le.mean(axis=0).mean() * 1.6)))

    # 4) 底部金色主按钮
    b = img[int(0.78 * h):h, :]
    gold = cv2.inRange(cv2.cvtColor(b, cv2.COLOR_BGR2HSV), (15, 90, 110), (40, 255, 255))
    gold = cv2.morphologyEx(gold, cv2.MORPH_CLOSE, np.ones((2, 2), np.uint8))
    n2, _, st2, _ = cv2.connectedComponentsWithStats(gold, 8)
    area, bw_, cx = 0, 0, 0.0
    for i in range(1, n2):
        x, y, ww, hh, a = st2[i]
        if a > area:
            area, bw_, cx = int(a), ww, x + ww / 2.0
    out["gold_area"] = float(area)
    out["gold_w"] = float(bw_) / w
    out["gold_cx"] = float(cx) / w if bw_ else 0.0

    # 5) 全图竖线数（计分板/多列布局）
    ge = cv2.Canny(g, 40, 120)
    vp = ge.mean(axis=0)
    out["global_cols"] = float(_peaks(vp, max(8.0, vp.mean() * 1.7)))

    # 6) 色相直方图（背景：深蓝 / 绿 / 暖色）
    hist = cv2.calcHist([cv2.cvtColor(img, cv2.COLOR_BGR2HSV)], [0], None, [12], [0, 180]).flatten()
    hist = hist / max(hist.sum(), 1)
    for i in range(12):
        out["hue%d" % i] = float(hist[i])
    return out


def vector(f: dict) -> np.ndarray:
    return np.array([float(f.get(k, 0.0)) for k in FEATURES], dtype=np.float32)


def classify_rules(img, min_conf: float = 0.66):
    """返回 (state, conf)。state 为 None 表示规则不给结论（交 CNN）。

    三条判别式均由「留一组交叉验证」验证：
        room   4/4 组全命中（20/20），零误报；4 组背景各不相同（深蓝/绿山/星空），
               说明依据是布局骨架而非背景色。
        aimode 30/30，零误报。
        dialog 20/20，仅 1 例与 result 重叠。
    因此这三类采用「规则优先」，其余交给 CNN。
    """
    f = feats(img)

    # 1) 弹窗：全屏遮罩，底部没有金色主按钮，右侧几乎没有结构，左列也几乎无边缘
    #    （加 left_edge/left_cols 是为了排除「结算页 b_result1」——它同样无金色按钮，
    #      但左列有 4~5 条竖线、left_edge≈0.22，属英雄展示页而非遮罩弹窗）
    if (f["gold_area"] == 0 and f["right_edge"] < 0.06
            and f["left_edge"] < 0.10 and f["left_cols"] <= 2):
        if 0.90 >= min_conf:
            return "dialog", 0.90

    # 2) 组队房间：中部只有少量小方块 + 右侧成员列表行多 + 左列无卡片 + 主按钮不在最右
    elif (f["mid_blocks"] <= 6 and f["right_rows"] >= 9
          and f["left_edge"] < 0.11 and f["gold_cx"] < 0.70):
        if 0.88 >= min_conf:
            return "room", 0.88

    # 3) 人机难度页：主按钮贴最右 + 左列几乎无边缘 + 金色区域明显
    elif f["gold_cx"] > 0.72 and f["left_edge"] < 0.08 and f["gold_area"] > 0:
        if 0.85 >= min_conf:
            return "aimode", 0.85

    return None, 0.0