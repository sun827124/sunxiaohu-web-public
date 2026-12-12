"""训练 9 类界面识别模型 —— 带严格分组交叉验证。

【为什么用分组交叉验证】
ds_multi2 的多轮采样是真正独立的；但 B 级增强样本来自同一张原图，
如果跨折混合会造成数据泄漏（之前踩过：看起来 100%，严格验证只有 23%）。
所以按 group 分组，同一原图/同一轮的样本只出现在同一折。

【模型】
SmallPolicy（model.py）：72x160 输入，约 10 万参数。
GroupNorm（不用 BatchNorm，batch=1 时统计量失真）。
输出：动作分类 + 每动作独立坐标。

【训练速度】
整批前向，约 32ms/步，300 轮约 10 秒（比逐样本快 30 倍）。
"""
from __future__ import annotations

import json
import os
import random
import time
from collections import Counter, defaultdict

import cv2
import numpy as np
import torch
import torch.nn.functional as F

from model import SmallPolicy, count_params, IN_W, IN_H

DS = "ds_train"
SEED = 77
W, H = 2800, 1260

# 每个界面 -> (动作名, 基准坐标 2800x1260)
# 坐标可在 device_profile 里按实际分辨率缩放
STATE_ACTION = {
    "login":   ("tap_start_game",   2346, 1032),
    "lobby":   ("tap_battle",       1176,  914),
    "battle":  ("tap_5v5",           980,  893),
    "mode5v5": ("tap_ai_mode",      1779, 1044),
    "aimode":  ("tap_start_practice", 2128, 994),
    "room":    ("tap_start_match",  1774, 1155),
    "ingame":  ("tap_minimap",       150,  150),
    "result":  ("tap_back_lobby",   1226, 1139),
    "dialog":  ("tap_close_x",      2189,  173),
}


def load():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, ys, groups = [], [], []
    for r in rows:
        p = os.path.join(DS, r["file"])
        im = cv2.imread(p)
        if im is None:
            continue
        imgs.append(cv2.resize(im, (IN_W, IN_H), interpolation=cv2.INTER_AREA))
        ys.append(s2i[r["state"]])
        groups.append(r["group"])
    return np.array(imgs), np.array(ys), states, groups


def aug(im, rng):
    h, w = im.shape[:2]
    x = im
    if rng.random() < 0.7:
        d = rng.randint(1, 4)
        if h - 2 * d > 20 and w - 2 * d > 20:
            x = cv2.resize(x[d:h - d, d:w - d], (w, h))
    if rng.random() < 0.9:
        x = np.clip(x.astype(np.float32) * rng.uniform(0.75, 1.25),
                    0, 255).astype(np.uint8)
    if rng.random() < 0.35:
        x = cv2.GaussianBlur(x, (3, 3), 0)
    return x


def to_batch(imgs):
    a = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    return torch.from_numpy((a / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, n_cls, epochs=300, n_copy=8, seed=SEED, verbose=False):
    torch.manual_seed(seed)
    rng = random.Random(seed)
    m = SmallPolicy(n_actions=n_cls)
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3, weight_decay=1e-3)
    sch = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    yt = torch.tensor(ys, dtype=torch.long)
    for ep in range(epochs):
        m.train()
        ims = []
        for _ in range(n_copy):
            ims.extend([aug(i, rng) for i in imgs])
        xb = to_batch(ims)
        yb = yt.repeat(n_copy)
        lo, _ = m(xb)
        loss = F.cross_entropy(lo, yb, label_smoothing=0.05)
        opt.zero_grad(); loss.backward(); opt.step(); sch.step()
        if verbose and ep % 60 == 0:
            print(f"    ep{ep:3d} loss={loss.item():.4f} "
                  f"acc={(lo.argmax(1)==yb).float().mean():.3f}")
    m.eval()
    return m


@torch.no_grad()
def predict(m, imgs):
    m.eval()
    out = []
    for i in range(0, len(imgs), 32):
        lo, _ = m(to_batch(list(imgs[i:i + 32])))
        out.extend(lo.argmax(1).tolist())
    return out


def group_kfold(imgs, ys, states, groups, k=5):
    """按 group 分组做交叉验证，避免同源泄漏。"""
    n_cls = len(states)
    by_g = defaultdict(list)
    for i, g in enumerate(groups):
        by_g[g].append(i)
    gnames = sorted(by_g)
    random.Random(SEED).shuffle(gnames)
    folds = [gnames[i::k] for i in range(k)]

    conf = np.zeros((n_cls, n_cls), int)
    for fi, gf in enumerate(folds):
        te = set()
        for g in gf:
            te.update(by_g[g])
        tr = np.array([i for i in range(len(ys)) if i not in te])
        ti = sorted(te)
        if len(tr) == 0 or len(ti) == 0:
            continue
        m = fit(imgs[tr], ys[tr], n_cls, epochs=180)
        p = predict(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
        acc = np.trace(conf) / max(conf.sum(), 1)
        print(f"  fold {fi+1}/{k}: 测试组 {len(gf)} 样本 {len(ti)}  累计 acc={acc:.3f}")
    return float(np.trace(conf)) / max(conf.sum(), 1), conf


if __name__ == "__main__":
    imgs, ys, states, groups = load()
    print(f"数据 {len(imgs)} 样本 / {len(states)} 类")
    print(f"分组 {len(set(groups))} 个")
    print(f"状态: {states}")
    print(f"分布: {dict(Counter(states[y] for y in ys))}")
    print(f"模型参数 {count_params(SmallPolicy(n_actions=len(states))):,}")

    t0 = time.time()
    print("\n=== 按分组交叉验证（防数据泄漏）===")
    acc, conf = group_kfold(imgs, ys, states, groups, k=5)
    print(f"\n严格准确率: {acc:.3f}  (随机基线 {1/len(states):.3f}, {acc*len(states):.1f}× 随机)")
    print("\n混淆矩阵 (行=真, 列=预测):")
    hdr = "".join(f"{s[:6]:>8s}" for s in states)
    print(f"{'':10s}{hdr}")
    for i, s in enumerate(states):
        row = "".join(f"{conf[i,j]:8d}" for j in range(len(states)))
        mark = ""
        if conf[i].sum() > 0:
            r = conf[i, i] / conf[i].sum()
            mark = f"  {r*100:.0f}%"
        print(f"{s[:9]:10s}{row}{mark}")

    print("\n=== 全量训练（部署用）===")
    final = fit(imgs, ys, len(states), epochs=400, n_copy=10, verbose=True)
    torch.save({
        "sd": final.state_dict(),
        "states": states,
        "actions": {s: STATE_ACTION[s] for s in states},
        "in_w": IN_W, "in_h": IN_H,
    }, "policy_v3.pt")
    tr = float(np.mean(np.array(predict(final, list(imgs))) == ys))
    print(f"\n训练集准确率 {tr:.3f}")
    print(f"耗时 {time.time()-t0:.0f}s -> policy_v3.pt")
