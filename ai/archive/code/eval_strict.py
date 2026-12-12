"""严格评估 —— 按源文件分组交叉验证，杜绝数据泄漏。

【为什么需要这个】
上一步 5 折交叉验证得了 100%，但 lobby 的 18 个样本是从 6 张原图
（裁剪+调亮）增强出来的。如果同一张原图的变体同时出现在训练折和测试折，
模型等于"见过"测试样本，100% 是虚高的。

【严格做法：GroupKFold】
按「源文件」分组，保证同一源图的全部变体只出现在同一折。
这才是对泛化能力的诚实估计。
"""
from __future__ import annotations

import json
import os
import random
import time
from collections import defaultdict

import cv2
import numpy as np
import torch
import torch.nn.functional as F

from model import SmallPolicy, count_params, IN_W, IN_H

DS = "ds_final"
SEED = 31
W, H = 2800, 1260

STATE_ACTION = {
    "lobby":   ("tap_battle",      1176,  914),
    "battle":  ("tap_5v5",          980,  893),
    "mode5v5": ("tap_ai_mode",     1779, 1044),
    "aimode":  ("tap_difficulty1", 1344,  308),
    "room":    ("tap_start_match", 1774, 1155),
}


def group_of(fname: str) -> str:
    """提取源文件分组：lobby_bk1_0.png -> bk1；battle_003.png -> battle_burst"""
    base = fname.rsplit(".", 1)[0]
    if base.startswith("lobby_"):
        parts = base.split("_")
        return f"lobby_{parts[1]}" if len(parts) > 1 else base
    # ds_v4 的 burst 帧都来自同一次录制
    return base.rsplit("_", 1)[0]


def load():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    rows = [r for r in rows if r["state"] in STATE_ACTION]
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
        groups.append(group_of(r["file"]))
    xy = np.zeros((len(states), 2), np.float32)
    for s, i in s2i.items():
        _, x, y = STATE_ACTION[s]
        xy[i] = [x / W, y / H]
    return np.array(imgs), np.array(ys), xy, states, groups


def aug(im, rng):
    h, w = im.shape[:2]
    x = im
    if rng.random() < 0.7:
        d = rng.randint(1, 4)
        x = cv2.resize(x[d:h - d, d:w - d], (w, h))
    if rng.random() < 0.9:
        x = np.clip(x.astype(np.float32) * rng.uniform(0.75, 1.25), 0, 255).astype(np.uint8)
    if rng.random() < 0.3:
        x = cv2.GaussianBlur(x, (3, 3), 0)
    return x


def to_batch(imgs):
    a = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    return torch.from_numpy((a / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, xy, n_cls, epochs=120, n_copy=6, seed=SEED):
    torch.manual_seed(seed)
    rng = random.Random(seed)
    m = SmallPolicy(n_actions=n_cls)
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3, weight_decay=1e-3)
    sch = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    yt = torch.tensor(ys, dtype=torch.long)
    tt = torch.from_numpy(xy)
    for _ in range(epochs):
        m.train()
        ims = []
        for _ in range(n_copy):
            ims.extend([aug(i, rng) for i in imgs])
        xb = to_batch(ims)
        yb = yt.repeat(n_copy)
        lo, px = m(xb)
        sel = px[torch.arange(len(yb)), yb]
        loss = (F.cross_entropy(lo, yb, label_smoothing=0.05)
                + 10.0 * F.mse_loss(sel, tt[yb]))
        opt.zero_grad(); loss.backward(); opt.step(); sch.step()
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


def group_kfold(imgs, ys, xy, n_cls, groups, k=5):
    """按组划分，同源图的样本必在同一折。"""
    by_group = defaultdict(list)
    for i, g in enumerate(groups):
        by_group[g].append(i)
    gnames = sorted(by_group)
    random.Random(SEED).shuffle(gnames)
    folds = [gnames[i::k] for i in range(k)]

    conf = np.zeros((n_cls, n_cls), int)
    for fi, gfold in enumerate(folds):
        te = set()
        for g in gfold:
            te.update(by_group[g])
        tr = np.array([i for i in range(len(ys)) if i not in te])
        ti = sorted(te)
        m = fit(imgs[tr], ys[tr], xy, n_cls)
        p = predict(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
        print(f"  fold {fi+1}/{k} (组 {len(gfold)} 个, 测试 {len(ti)} 样本): "
              f"acc={np.trace(conf)/max(conf.sum(),1):.3f}")
    return float(np.trace(conf)) / max(conf.sum(), 1), conf


if __name__ == "__main__":
    imgs, ys, xy, states, groups = load()
    print(f"数据 {len(imgs)} 条 / {len(states)} 类")
    print(f"源文件分组 {len(set(groups))} 个")
    from collections import Counter
    print("各组样本数:", dict(Counter(groups)))

    print(f"\n模型 {count_params(SmallPolicy(n_actions=len(states))):,} 参数")
    t0 = time.time()
    print("\n=== 严格分组交叉验证（防数据泄漏）===")
    acc, conf = group_kfold(imgs, ys, xy, len(states), groups, k=5)
    print(f"\n严格准确率: {acc:.3f}  (随机基线 {1/len(states):.3f})")
    print("\n混淆矩阵:")
    print("         " + "".join(f"{s[:7]:>9s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:9d}" for j in range(len(states))))

    print(f"\n耗时 {time.time()-t0:.0f}s")
