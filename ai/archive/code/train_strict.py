"""严格训练 —— 按轮次分组交叉验证，这才是诚实的泛化评估。

【数据】
ds_multi2：6 轮独立访问 × 3 类（lobby/battle/mode5v5），共 113 样本。
每轮的界面动画、队友列表、推荐位都不同，是真正的独立场景。

【为什么按轮次分组】
同一轮内连续录的 6 帧几乎是同一张图。若跨折混合，
模型会"见过"测试样本，准确率虚高（上一版就是这样得到 100% 又崩到 23%）。
按轮次分组，保证测试轮从未在训练中出现。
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

DS = "ds_multi2"
SEED = 41
W, H = 2800, 1260

STATE_ACTION = {
    "lobby":   ("tap_battle",  1176,  914),
    "battle":  ("tap_5v5",      980,  893),
    "mode5v5": ("tap_ai_mode", 1779, 1044),
}


def load():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    rows = [r for r in rows if r["state"] in STATE_ACTION]
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, ys, rounds = [], [], []
    for r in rows:
        im = cv2.imread(os.path.join(DS, r["file"]))
        if im is None:
            continue
        imgs.append(cv2.resize(im, (IN_W, IN_H), interpolation=cv2.INTER_AREA))
        ys.append(s2i[r["state"]])
        rounds.append(r["round"])
    xy = np.zeros((len(states), 2), np.float32)
    for s, i in s2i.items():
        _, x, y = STATE_ACTION[s]
        xy[i] = [x / W, y / H]
    return np.array(imgs), np.array(ys), xy, states, rounds


def aug(im, rng):
    h, w = im.shape[:2]
    x = im
    if rng.random() < 0.7:
        d = rng.randint(1, 4)
        x = cv2.resize(x[d:h - d, d:w - d], (w, h))
    if rng.random() < 0.9:
        x = np.clip(x.astype(np.float32) * rng.uniform(0.8, 1.2), 0, 255).astype(np.uint8)
    if rng.random() < 0.3:
        x = cv2.GaussianBlur(x, (3, 3), 0)
    return x


def to_batch(imgs):
    a = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    return torch.from_numpy((a / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, xy, n_cls, epochs=150, n_copy=6, seed=SEED):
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


def round_kfold(imgs, ys, xy, n_cls, rounds, k=6):
    """留一轮交叉验证：每折用一个完整轮次做测试。"""
    by_round = defaultdict(list)
    for i, r in enumerate(rounds):
        by_round[r].append(i)
    rnames = sorted(by_round)
    conf = np.zeros((n_cls, n_cls), int)

    for fi, rname in enumerate(rnames):
        te = set(by_round[rname])
        tr = np.array([i for i in range(len(ys)) if i not in te])
        ti = sorted(te)
        m = fit(imgs[tr], ys[tr], xy, n_cls)
        p = predict(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
        acc_so_far = np.trace(conf) / max(conf.sum(), 1)
        print(f"  fold {fi+1}/{k} (测试轮 {rname}, {len(ti)} 样本): "
              f"累计 acc={acc_so_far:.3f}")

    return float(np.trace(conf)) / max(conf.sum(), 1), conf


if __name__ == "__main__":
    imgs, ys, xy, states, rounds = load()
    print(f"数据 {len(imgs)} 样本 / {len(states)} 类: {states}")
    print(f"轮次分布: {dict(Counter(rounds))}")
    print(f"模型 {count_params(SmallPolicy(n_actions=len(states))):,} 参数")

    t0 = time.time()
    print("\n=== 留一轮交叉验证（真正独立场景）===")
    acc, conf = round_kfold(imgs, ys, xy, len(states), rounds, k=len(set(rounds)))
    print(f"\n严格准确率: {acc:.3f}  (随机基线 {1/len(states):.3f}, "
          f"{acc/(1/len(states)):.1f}× 随机)")
    print("\n混淆矩阵 (行=真, 列=预测):")
    print("         " + "".join(f"{s[:7]:>9s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:9d}" for j in range(len(states))))

    print("\n=== 全量训练（部署用）===")
    final = fit(imgs, ys, xy, len(states), epochs=250, n_copy=8)
    torch.save({"sd": final.state_dict(), "states": states,
                "actions": {s: STATE_ACTION[s] for s in states},
                "xy_table": xy, "in_w": IN_W, "in_h": IN_H}, "policy_final.pt")
    tr = float(np.mean(np.array(predict(final, list(imgs))) == ys))
    print(f"训练集准确率 {tr:.3f}")
    print(f"耗时 {time.time()-t0:.0f}s -> policy_final.pt")
