"""训练质量门控（思路来自开源项目 QingJ01/WZ-Agent 的 quality gate）。

四道闸，任何一道不过 → 拒绝把模型标记为可用：

1. **坐标越界**：带坐标头的策略，坐标必须落在 [0,1]；
2. **可执行动作样本不足**：最小类的样本数低于阈值（模型学不到该类）；
3. **单一动作占比过高**：策略退化（例如只会"补兵"或只会"等待"）；
4. **验证宏召回率过低**：宏平均能掩盖"某个动作类完全不召回"，必须单独看。

用法：
    import train_quality as tq
    rep = tq.dataset_report(actions, coords)
    mr, per = tq.macro_recall(y_true, y_pred)
    ok, reasons = tq.gate(rep, mr)
"""

import numpy as np

# 默认阈值（可按项目调整）
MIN_PER_CLASS = 10       # 任一类样本数下限
MAX_DOMINANT = 0.85      # 单一动作占比上限（超过视为退化）
MAX_COORD_BAD = 0.01     # 坐标越界比例上限
MIN_MACRO_RECALL = 0.30  # 宏召回率下限


def dataset_report(actions, coords=None, n_actions=None,
                   min_per_class=MIN_PER_CLASS, max_dominant=MAX_DOMINANT,
                   max_coord_bad=MAX_COORD_BAD) -> dict:
    """检查训练数据本身是否有问题。"""
    a = np.asarray(actions, dtype=int)
    if a.size == 0:
        return {"ok": False, "reasons": ["数据为空"], "n": 0}

    cnt = np.bincount(a, minlength=(n_actions or int(a.max()) + 1))
    nz = cnt[cnt > 0]
    rep = {
        "n": int(a.size),
        "counts": cnt.tolist(),
        "n_classes_present": int(len(nz)),
        "min_per_class": int(nz.min()) if len(nz) else 0,
        "dominant_ratio": round(float(cnt.max() / a.size), 3),
        "ok": True,
        "reasons": [],
    }

    if rep["min_per_class"] < min_per_class:
        rep["ok"] = False
        rep["reasons"].append("最小类仅 %d 条（< %d）" % (rep["min_per_class"], min_per_class))
    if rep["dominant_ratio"] > max_dominant:
        rep["ok"] = False
        rep["reasons"].append("单一动作占比 %.1f%%（> %.0f%%，策略退化）"
                              % (rep["dominant_ratio"] * 100, max_dominant * 100))

    if coords is not None:
        c = np.asarray(coords, dtype=float).reshape(-1, 2)
        bad = float(((c < 0) | (c > 1)).any(axis=1).mean())
        rep["coord_bad_ratio"] = round(bad, 4)
        if bad > max_coord_bad:
            rep["ok"] = False
            rep["reasons"].append("坐标越界 %.2f%%（> %.1f%%）" % (bad * 100, max_coord_bad * 100))

    return rep


def macro_recall(y_true, y_pred, min_support=1):
    """宏召回率：只统计出现过的类，避免被未出现类稀释。"""
    yt = np.asarray(y_true, dtype=int)
    yp = np.asarray(y_pred, dtype=int)
    per = {}
    for c in np.unique(yt):
        m = yt == c
        if m.sum() < min_support:
            continue
        per[int(c)] = float((yp[m] == c).mean())
    if not per:
        return 0.0, {}
    return float(np.mean(list(per.values()))), per


def gate(rep: dict, macro: float, min_macro=MIN_MACRO_RECALL) -> tuple:
    """合并数据集与验证结果，返回 (是否通过, 原因列表)。"""
    reasons = list(rep.get("reasons", []))
    if macro < min_macro:
        reasons.append("宏召回率 %.2f（< %.2f）" % (macro, min_macro))
    return (len(reasons) == 0), reasons


def format_report(rep: dict, macro: float = None, per: dict = None) -> str:
    lines = ["数据 n=%d，类数=%d，最小类=%d，单一动作占比=%.1f%%"
             % (rep.get("n", 0), rep.get("n_classes_present", 0),
                rep.get("min_per_class", 0), rep.get("dominant_ratio", 0) * 100)]
    if "coord_bad_ratio" in rep:
        lines.append("坐标越界=%.2f%%" % (rep["coord_bad_ratio"] * 100))
    if macro is not None:
        lines.append("宏召回率=%.3f" % macro)
    if per:
        lines.append("逐类召回: " + "  ".join("%d:%.2f" % (k, v) for k, v in sorted(per.items())))
    return "\n".join(lines)