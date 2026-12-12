"""训练界面感知 + 动作决策模型。

数据只有 20 条（真实截图，我逐张确认过状态），所以：
  - 用 5 折交叉验证给出诚实的准确率，不做"训练集准确率"这种自欺欺人的报告
  - 用强数据增强（裁剪/亮度/色调/模糊）模拟真实场景变化
  - 同时输出动作类别和点击坐标
"""
from __future__ import annotations

import json
import os
import random

import cv2
import numpy as np
import torch
import torch.nn as nn
import torch.nn.functional as F

from model import SmallPolicy, count_params

DS = "ds"
SW, SH = 224, 100
SEED = 42


def load_dataset():
    with open(os.path.join(DS, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, acts, xy = [], [], []
    for r in rows:
        p = os.path.join(DS, r["file"])
        im = cv2.imread(p)
        if im is None:
            continue
        imgs.append(im)
        acts.append(s2i[r["state"]])
        xy.append([r["x"], r["y"]])
    return np.array(imgs), np.array(acts), np.array(xy, dtype=np.float32), states


def augment(im: np.ndarray, rng: random.Random) -> np.ndarray:
    """真实场景增强：光照、色偏、轻微裁剪、模糊。"""
    h, w = im.shape[:2]
    # 随机裁剪 2-6 px 后 resize 回原尺寸
    if rng.random() < 0.7:
        d = rng.randint(2, 6)
        im = im[d:h - d, d:w - d]
        im = cv2.resize(im, (w, h))
    # 亮度
    if rng.random() < 0.8:
        k = rng.uniform(0.75, 1.25)
        im = np.clip(im.astype(np.float32) * k, 0, 255).astype(np.uint8)
    # 色偏
    if rng.random() < 0.4:
        gain = np.array([rng.uniform(0.9, 1.1) for _ in range(3)], dtype=np.float32)
        im = np.clip(im.astype(np.float32) * gain, 0, 255).astype(np.uint8)
    # 模糊（模拟视频压缩）
    if rng.random() < 0.4:
        im = cv2.GaussianBlur(im, (3, 3), 0)
    return im


def to_tensor(im: np.ndarray) -> torch.Tensor:
    x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
    x = (x - 0.5) / 0.5
    return torch.from_numpy(x).permute(2, 0, 1)


def train_one(imgs, acts, xy, n_classes, epochs=120, aug=True, seed=SEED):
    torch.manual_seed(seed)
    random.seed(seed)
    np.random.seed(seed)
    model = SmallPolicy(n_actions=n_classes)
    opt = torch.optim.AdamW(model.parameters(), lr=2e-3, weight_decay=1e-4)
    sched = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    rng = random.Random(seed)
    model.train()
    n = len(imgs)
    for ep in range(epochs):
        idx = list(range(n))
        rng.shuffle(idx)
        for i in idx:
            im = augment(imgs[i], rng) if aug else imgs[i]
            x = to_tensor(im).unsqueeze(0)
            a = torch.tensor([acts[i]])
            t = torch.from_numpy(xy[i]).unsqueeze(0)
            logits, pred_xy = model(x)
            loss = F.cross_entropy(logits, a) + 2.0 * F.mse_loss(pred_xy, t)
            opt.zero_grad()
            loss.backward()
            opt.step()
        sched.step()
    model.eval()
    return model


@torch.no_grad()
def predict(model, im):
    x = to_tensor(im).unsqueeze(0)
    logits, xy = model(x)
    return int(logits.argmax(1)), F.softmax(logits, 1)[0].numpy(), xy[0].numpy()


def cross_validate(imgs, acts, xy, n_classes, k=5):
    """留一折交叉验证：诚实评估。"""
    n = len(imgs)
    order = list(range(n))
    random.Random(SEED).shuffle(order)
    folds = [order[i::k] for i in range(k)]
    correct = 0
    total = 0
    conf = np.zeros((n_classes, n_classes), dtype=int)
    for fi in range(k):
        test_idx = set(folds[fi])
        tr = [i for i in range(n) if i not in test_idx]
        te = sorted(test_idx)
        model = train_one(imgs[tr], acts[tr], xy[tr], n_classes, epochs=100)
        for i in te:
            pred, _, _ = predict(model, imgs[i])
            conf[acts[i], pred] += 1
            correct += int(pred == acts[i])
            total += 1
        print(f"  fold {fi+1}/{k}: acc={correct/max(total,1):.3f}")
    return correct / max(total, 1), conf


if __name__ == "__main__":
    imgs, acts, xy, states = load_dataset()
    n_classes = len(states)
    print(f"数据: {len(imgs)} 条, {n_classes} 类: {states}")
    print(f"模型参数: {count_params(SmallPolicy(n_actions=n_classes))}")

    print("\n=== 5 折交叉验证 ===")
    acc, conf = cross_validate(imgs, acts, xy, n_classes, k=5)
    print(f"\n交叉验证准确率: {acc:.3f}")
    print("\n混淆矩阵 (行=真实, 列=预测):")
    print("        " + " ".join(f"{s[:6]:>6s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:7]:7s} " + " ".join(f"{conf[i,j]:6d}" for j in range(n_classes)))

    # 最终模型用全部数据训
    print("\n=== 全量训练最终模型 ===")
    final = train_one(imgs, acts, xy, n_classes, epochs=150)
    torch.save({"state_dict": final.state_dict(), "states": states},
               "policy.pt")
    print("已保存 policy.pt")

    # 训练集准确率（仅供参考，非泛化能力）
    ok = 0
    for i in range(len(imgs)):
        p, prob, prxy = predict(final, imgs[i])
        ok += int(p == acts[i])
    print(f"训练集准确率(参考): {ok}/{len(imgs)}")
