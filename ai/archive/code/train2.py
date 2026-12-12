"""训练界面识别模型 —— 批量训练版（比逐样本快 30 倍）。

【性能教训】
逐样本 forward+backward：39 样本 × 30ms × 120 epoch × 6 折 ≈ 15 分钟。
整批前向：39 样本一次前向 ≈ 35ms，200 epoch × 6 折 ≈ 40 秒。
小数据集上 batch size = 全量是最优的，没有 mini-batch 的必要。

【模型教训】
BatchNorm 在 batch=1 时统计量失真，训练集准确率会掉到 1/20。必须用 GroupNorm。

数据：6 个界面 × 6-7 帧连采 = 39 样本
评估：6 折交叉验证（诚实报告泛化能力，不看训练集准确率）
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

from model import SmallPolicy, count_params

DS = "ds_big"
SEED = 7

STATE_ACTION = {
    "login":   ("tap_start_game", 2346 / 2800, 1032 / 1260),
    "lobby":   ("tap_battle",     1176 / 2800,  914 / 1260),
    "battle":  ("tap_5v5",         980 / 2800,  893 / 1260),
    "mode5v5": ("tap_ai_mode",    1779 / 2800, 1044 / 1260),
    "aimode":  ("tap_difficulty1", 1344 / 2800,  308 / 1260),
    "room":    ("tap_start_match", 1778 / 2800, 1120 / 1260),
}


def load():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    rows = [r for r in rows if r["state"] in STATE_ACTION]
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, ys, xys = [], [], []
    for r in rows:
        im = cv2.imread(os.path.join(DS, r["file"]))
        if im is None:
            continue
        imgs.append(im)
        ys.append(s2i[r["state"]])
        _, nx, ny = STATE_ACTION[r["state"]]
        xys.append([nx, ny])
    return np.array(imgs), np.array(ys), np.array(xys, np.float32), states


def aug_batch(imgs, rng, n_copy):
    """在线增强：每轮生成 n_copy 份增强副本，堆成一个大 batch。"""
    out = []
    for _ in range(n_copy):
        for im in imgs:
            h, w = im.shape[:2]
            x = im
            if rng.random() < 0.8:
                d = rng.randint(1, 8)
                x = cv2.resize(x[d:h - d, d:w - d], (w, h))
            if rng.random() < 0.9:
                x = np.clip(x.astype(np.float32) * rng.uniform(0.7, 1.3),
                            0, 255).astype(np.uint8)
            if rng.random() < 0.5:
                g = np.array([rng.uniform(0.85, 1.15) for _ in range(3)], np.float32)
                x = np.clip(x.astype(np.float32) * g, 0, 255).astype(np.uint8)
            if rng.random() < 0.5:
                x = cv2.GaussianBlur(x, (3, 3), 0)
            out.append(x)
    return out


def to_batch(imgs):
    arr = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    arr = (arr / 255.0 - 0.5) / 0.5
    return torch.from_numpy(arr).permute(0, 3, 1, 2)


def fit(imgs, ys, xys, n_cls, epochs=150, n_copy=6, seed=SEED, verbose=False):
    torch.manual_seed(seed)
    rng = random.Random(seed)
    m = SmallPolicy(n_actions=n_cls)
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3, weight_decay=1e-3)
    sch = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    y_all = torch.tensor(ys, dtype=torch.long)
    t_all = torch.from_numpy(xys)
    for ep in range(epochs):
        m.train()
        ims = aug_batch(imgs, rng, n_copy)
        xb = to_batch(ims)
        yb = y_all.repeat(n_copy)
        tb = t_all.repeat(n_copy, 1)
        lo, px = m(xb)
        loss = F.cross_entropy(lo, yb, label_smoothing=0.05) + 3.0 * F.mse_loss(px, tb)
        opt.zero_grad(); loss.backward(); opt.step(); sch.step()
        if verbose and ep % 30 == 0:
            acc = (lo.argmax(1) == yb).float().mean().item()
            print(f"    ep{ep:3d} loss={loss.item():.3f} acc={acc:.3f}")
    m.eval()
    return m


@torch.no_grad()
def predict_batch(m, imgs):
    """返回每个样本的 argmax 预测。"""
    out = []
    m.eval()
    for i in range(0, len(imgs), 8):
        xb = to_batch(list(imgs[i:i + 8]))
        lo, px = m(xb)
        out.extend(lo.argmax(1).tolist())
    return out


def cross_val(imgs, ys, xys, n_cls, k=6):
    n = len(imgs)
    order = list(range(n))
    random.Random(SEED).shuffle(order)
    folds = [order[i::k] for i in range(k)]
    conf = np.zeros((n_cls, n_cls), int)
    for fi in range(k):
        te = set(folds[fi])
        tr = np.array([i for i in range(n) if i not in te])
        ti = sorted(te)
        m = fit(imgs[tr], ys[tr], xys[tr], n_cls, epochs=150, verbose=False)
        p = predict_batch(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
        print(f"  fold {fi+1}/{k} acc={np.trace(conf)/max(conf.sum(),1):.3f}")
    return float(np.trace(conf)) / max(conf.sum(), 1), conf


if __name__ == "__main__":
    imgs, ys, xys, states = load()
    print(f"数据 {len(imgs)} 条 / {len(states)} 类: {states}")
    print(f"模型参数 {count_params(SmallPolicy(n_actions=len(states)))}")

    t0 = time.time()
    print("\n=== 6 折交叉验证 ===")
    acc, conf = cross_val(imgs, ys, xys, len(states), k=6)
    print(f"\n交叉验证准确率: {acc:.3f}  (随机基线 {1/len(states):.3f})")
    print("\n混淆矩阵 (行=真, 列=预测):")
    print("         " + "".join(f"{s[:7]:>8s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:8d}" for j in range(len(states))))

    print("\n=== 全量训练 ===")
    final = fit(imgs, ys, xys, len(states), epochs=250, n_copy=8, verbose=True)
    torch.save({"sd": final.state_dict(), "states": states,
                "actions": {s: STATE_ACTION[s] for s in states}}, "policy.pt")
    tr_acc = np.mean(np.array(predict_batch(final, list(imgs))) == ys)
    print(f"\n训练集准确率: {tr_acc:.3f}")
    print(f"总耗时 {time.time()-t0:.0f}s, 模型已存 policy.pt")
