"""训练界面识别模型 —— 每动作独立坐标头。

模型：72x160 输入，约 10 万参数，单帧推理 ~2ms。
坐标：xy_head 输出 n_actions x 2，每个动作有自己的目标坐标。
数据：6 界面 × 6-7 帧 = 39 样本（真实截图，人工确认状态）。
评估：6 折交叉验证。
"""
from __future__ import annotations

import json
import os
import random
import time

import cv2
import numpy as np
import torch
import torch.nn as nn
import torch.nn.functional as F

from model import SmallPolicy, count_params, IN_W, IN_H

DS = "ds_big"
SEED = 7

# 状态 -> (动作名, 真实 x, 真实 y)
STATE_ACTION = {
    "login":   ("tap_start_game", 2346, 1032),
    "lobby":   ("tap_battle",     1176,  914),
    "battle":  ("tap_5v5",         980,  893),
    "mode5v5": ("tap_ai_mode",    1779, 1044),
    "aimode":  ("tap_difficulty1", 1344,  308),
    "room":    ("tap_start_match", 1778, 1120),
}
W, H = 2800, 1260


def load():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    rows = [r for r in rows if r["state"] in STATE_ACTION]
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, ys = [], []
    for r in rows:
        im = cv2.imread(os.path.join(DS, r["file"]))
        if im is None:
            continue
        imgs.append(cv2.resize(im, (IN_W, IN_H), interpolation=cv2.INTER_AREA))
        ys.append(s2i[r["state"]])
    # 每动作的归一化目标坐标表（所有样本共享同一张表，因为状态决定动作）
    xy_table = np.zeros((len(states), 2), np.float32)
    for s, i in s2i.items():
        _, x, y = STATE_ACTION[s]
        xy_table[i] = [x / W, y / H]
    return np.array(imgs), np.array(ys), xy_table, states


def aug_one(im, rng):
    h, w = im.shape[:2]
    x = im
    if rng.random() < 0.85:
        d = rng.randint(1, 6)
        x = cv2.resize(x[d:h - d, d:w - d], (w, h))
    if rng.random() < 0.9:
        x = np.clip(x.astype(np.float32) * rng.uniform(0.65, 1.35), 0, 255).astype(np.uint8)
    if rng.random() < 0.5:
        g = np.array([rng.uniform(0.85, 1.15) for _ in range(3)], np.float32)
        x = np.clip(x.astype(np.float32) * g, 0, 255).astype(np.uint8)
    if rng.random() < 0.5:
        x = cv2.GaussianBlur(x, (3, 3), 0)
    return x


def to_batch(imgs):
    arr = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    return torch.from_numpy((arr / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, xy_table, n_cls, epochs=200, n_copy=10, seed=SEED, verbose=False):
    torch.manual_seed(seed)
    rng = random.Random(seed)
    m = SmallPolicy(n_actions=n_cls)
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3, weight_decay=1e-3)
    sch = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    y_all = torch.tensor(ys, dtype=torch.long)
    t_all = torch.from_numpy(xy_table)            # [A,2]
    for ep in range(epochs):
        m.train()
        ims = []
        for _ in range(n_copy):
            ims.extend([aug_one(i, rng) for i in imgs])
        xb = to_batch(ims)
        yb = y_all.repeat(n_copy)
        lo, xy = m(xb)
        # 只对真实类别那一组坐标算 loss（其他位置无监督，但不会被用到）
        xy_sel = xy[torch.arange(len(yb)), yb]   # [N,2]
        tgt = t_all[yb]
        loss = (F.cross_entropy(lo, yb, label_smoothing=0.05)
                + 10.0 * F.mse_loss(xy_sel, tgt))
        opt.zero_grad(); loss.backward(); opt.step(); sch.step()
        if verbose and ep % 40 == 0:
            print(f"    ep{ep:3d} loss={loss.item():.4f} "
                  f"acc={(lo.argmax(1)==yb).float().mean():.3f}")
    m.eval()
    return m


@torch.no_grad()
def predict_batch(m, imgs):
    m.eval()
    out, coords = [], []
    for i in range(0, len(imgs), 16):
        lo, xy = m(to_batch(list(imgs[i:i + 16])))
        idx = lo.argmax(1)
        out.extend(idx.tolist())
        coords.extend(xy[torch.arange(len(idx)), idx].tolist())
    return out, coords


def cross_val(imgs, ys, xy_table, n_cls, k=6):
    n = len(imgs)
    order = list(range(n))
    random.Random(SEED).shuffle(order)
    folds = [order[i::k] for i in range(k)]
    conf = np.zeros((n_cls, n_cls), int)
    coord_err = []
    for fi in range(k):
        te = set(folds[fi])
        tr = np.array([i for i in range(n) if i not in te])
        ti = sorted(te)
        m = fit(imgs[tr], ys[tr], xy_table, n_cls, epochs=150)
        p, co = predict_batch(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
            tgt = xy_table[ys[i]]
            coord_err.append(float(np.abs(np.array(co[j]) - tgt).max()))
        print(f"  fold {fi+1}/{k}: 累计 acc={np.trace(conf)/max(conf.sum(),1):.3f}")
    return float(np.trace(conf)) / max(conf.sum(), 1), conf, float(np.mean(coord_err))


if __name__ == "__main__":
    imgs, ys, xy_table, states = load()
    print(f"数据 {len(imgs)} 条 / {len(states)} 类: {states}")
    print(f"模型参数 {count_params(SmallPolicy(n_actions=len(states))):,}")

    t0 = time.time()
    print("\n=== 6 折交叉验证 ===")
    acc, conf, cerr = cross_val(imgs, ys, xy_table, len(states), k=6)
    print(f"\n分类准确率: {acc:.3f}  (随机基线 {1/len(states):.3f})")
    print(f"坐标平均误差: {cerr:.4f} 归一化 = {cerr*W:.0f}px")
    print("\n混淆矩阵 (行=真, 列=预测):")
    print("         " + "".join(f"{s[:7]:>8s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:8d}" for j in range(len(states))))

    print("\n=== 全量训练 ===")
    final = fit(imgs, ys, xy_table, len(states), epochs=300, n_copy=12, verbose=True)
    torch.save({"sd": final.state_dict(), "states": states,
                "actions": {s: STATE_ACTION[s] for s in states},
                "xy_table": xy_table,
                "in_w": IN_W, "in_h": IN_H}, "policy.pt")
    tr_acc = float(np.mean(np.array(predict_batch(final, list(imgs))[0]) == ys))
    print(f"\n训练集准确率: {tr_acc:.3f}")
    print(f"总耗时 {time.time()-t0:.1f}s -> policy.pt")
