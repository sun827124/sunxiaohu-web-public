"""本地训练：真实截图界面分类器（P0 感知层，9 类）。

【诚实定位】
本文件训练的是「现在在哪个界面」的分类器，用于菜单自动化导航，
**不是**会打 5V5 的策略模型。它不会补兵、不会走位、不会放技能。

【数据】
ds_train：288 张真机截图 / 9 类 / 41 组（每组 = 同一轮独立采集）。
必须按 group 分组做交叉验证：同一轮的增强样本跨折会造成严重泄漏
（历史踩坑：泄漏时 100%，严格验证只有 23.1%）。

【产出】
policy_menu.pt          部署权重（含 states/actions/输入尺寸）
train_menu_report.json  交叉验证准确率、混淆矩阵、拒识阈值扫描

用法：
  python train_menu.py            # 4 折 / 60 轮
  python train_menu.py --quick    # 3 折 / 25 轮
"""
from __future__ import annotations

import argparse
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

# 界面 → (动作名, 基准坐标 2800x1260)
# 坐标会在 device_profile 里按实际横屏分辨率缩放
STATE_ACTION = {
    "login":   ("tap_start_game",     2346, 1032),
    "lobby":   ("tap_battle",         1176,  914),
    "battle":  ("tap_5v5",             980,  893),
    "mode5v5": ("tap_ai_mode",        1779, 1044),
    "aimode":  ("tap_start_practice", 2128,  994),
    "room":    ("tap_start_match",    1774, 1155),
    "ingame":  ("tap_minimap",         150,  150),
    "result":  ("tap_back_lobby",     1226, 1139),
    "dialog":  ("tap_close_x",        2189,  173),
}


def load(ds: str = DS, in_w: int = IN_W, in_h: int = IN_H):
    with open(os.path.join(ds, "index.json"), encoding="utf-8") as f:
        rows = json.load(f)
    states = sorted({r["state"] for r in rows})
    s2i = {s: i for i, s in enumerate(states)}
    imgs, ys, groups = [], [], []
    for r in rows:
        p = os.path.join(ds, r["file"])
        raw = np.fromfile(p, np.uint8)          # 兼容中文路径
        im = cv2.imdecode(raw, cv2.IMREAD_COLOR)
        if im is None:
            continue
        imgs.append(cv2.resize(im, (in_w, in_h), interpolation=cv2.INTER_AREA))
        ys.append(s2i[r["state"]])
        groups.append(r.get("group", r.get("round", 0)))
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
    a = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs])
    a = a.astype(np.float32)
    return torch.from_numpy((a / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, n_cls, epochs=60, n_copy=4, seed=SEED, verbose=False):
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
        opt.zero_grad()
        loss.backward()
        opt.step()
        sch.step()
        if verbose and (ep % 20 == 0 or ep == epochs - 1):
            acc = (lo.argmax(1) == yb).float().mean().item()
            print(f"    ep{ep:3d} loss={loss.item():.4f} acc={acc:.3f}",
                  flush=True)
    m.eval()
    return m


@torch.no_grad()
def predict_probs(m, imgs, bs=64):
    m.eval()
    out = []
    for i in range(0, len(imgs), bs):
        lo, _ = m(to_batch(list(imgs[i:i + bs])))
        out.append(F.softmax(lo, 1).numpy())
    return np.concatenate(out, 0) if out else np.zeros((0, m.n_actions))


def group_kfold(imgs, ys, states, groups, k=4, epochs=60):
    """分层分组 K 折：同一组的样本不跨折，且尽量保证每折都含每一类。

    历史教训：不分层时，样本少的类（ingame 只有 2 组）可能整类落进测试折，
    训练折里根本没有该类，结果 0% —— 这不是模型不会，而是验证设计错了。
    """
    n_cls = len(states)
    by_g = defaultdict(list)
    for i, g in enumerate(groups):
        by_g[g].append(i)

    # 按类聚合组，再轮询分配到各折
    by_cls = defaultdict(list)
    for g, idxs in by_g.items():
        by_cls[ys[idxs[0]]].append(g)

    folds: list[list] = [[] for _ in range(k)]
    for ci, cls in enumerate(sorted(by_cls)):
        gs = by_cls[cls][:]
        random.Random(SEED + ci).shuffle(gs)
        for j, g in enumerate(gs):
            folds[j % k].append(g)
    folds = [f for f in folds if f]
    k = len(folds)

    conf = np.zeros((n_cls, n_cls), int)
    probs = np.zeros((len(ys), n_cls), float)
    for fi, gf in enumerate(folds):
        te = set()
        for g in gf:
            te.update(by_g[g])
        ti = sorted(te)
        tr = np.array([i for i in range(len(ys)) if i not in te])
        if len(tr) == 0 or len(ti) == 0:
            continue
        m = fit(imgs[tr], ys[tr], n_cls, epochs=epochs)
        p = predict_probs(m, [imgs[i] for i in ti])
        probs[ti] = p
        for j, i in enumerate(ti):
            conf[ys[i], int(p[j].argmax())] += 1
        acc = (
            float(np.trace(conf)) / max(int(conf.sum()), 1)
        )
        print(f"  fold {fi+1}/{k}: 测试组 {len(gf)} 样本 {len(ti)}  "
              f"累计 acc={acc:.3f}", flush=True)
    return float(np.trace(conf)) / max(int(conf.sum()), 1), conf, probs


def threshold_scan(ys, probs, states):
    """模拟上线：低于阈值不动作（拒识），看覆盖率与准确率。"""
    rows = []
    pred = probs.argmax(1)
    for th in (0.40, 0.50, 0.60, 0.70, 0.80, 0.90):
        covered = probs.max(1) >= th
        n = int(covered.sum())
        if n == 0:
            continue
        acc = float((pred[covered] == ys[covered]).mean())
        rows.append({"threshold": th, "coverage": round(n / len(ys), 3),
                     "selective_acc": round(acc, 3), "n": n})
    return rows


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--quick", action="store_true")
    ap.add_argument("--ds", default=DS, help="数据集目录（默认 ds_train）")
    ap.add_argument("--in", dest="insz", default="",
                    help="输入尺寸 WxH，如 192x96；默认 160x72")
    ap.add_argument("--k", type=int, default=0, help="交叉验证折数，0=自动")
    ap.add_argument("--threads", type=int, default=8)
    ap.add_argument("--out", default="policy_menu.pt")
    ap.add_argument("--report", default="train_menu_report.json")
    args = ap.parse_args()

    torch.set_num_threads(max(1, min(args.threads, os.cpu_count() or 1)))
    k = args.k or (3 if args.quick else 4)
    epochs = 25 if args.quick else 60
    in_w, in_h = IN_W, IN_H
    if args.insz:
        in_w, in_h = (int(v) for v in args.insz.lower().split("x"))

    imgs, ys, states, groups = load(args.ds, in_w, in_h)
    print(f"数据 {len(imgs)} 样本 / {len(states)} 类 / "
          f"{len(set(groups))} 组", flush=True)
    print(f"状态: {states}", flush=True)
    print(f"分布: {dict(Counter(states[y] for y in ys))}", flush=True)
    print(f"模型参数 {count_params(SmallPolicy(n_actions=len(states))):,}",
          flush=True)

    t0 = time.time()
    print(f"\n=== 分组交叉验证（k={k}, epochs={epochs}）===", flush=True)
    acc, conf, probs = group_kfold(imgs, ys, states, groups,
                                   k=k, epochs=epochs)
    print(f"\n严格准确率: {acc:.3f}  (随机基线 {1/len(states):.3f}, "
          f"{acc*len(states):.1f}× 随机)", flush=True)

    print("\n混淆矩阵 (行=真, 列=预测):")
    print(f"{'':10s}" + "".join(f"{s[:6]:>8s}" for s in states))
    for i, s in enumerate(states):
        row = "".join(f"{conf[i, j]:8d}" for j in range(len(states)))
        r = conf[i, i] / conf[i].sum() if conf[i].sum() else 0.0
        print(f"{s[:9]:10s}{row}  {r*100:.0f}%")

    scan = threshold_scan(ys, probs, states)
    print("\n拒识阈值扫描（低于阈值 → 不动作）:")
    for r in scan:
        print(f"  th={r['threshold']:.2f}  覆盖率={r['coverage']:.2f}  "
              f"覆盖内准确率={r['selective_acc']:.3f}  n={r['n']}")

    print("\n=== 全量训练（部署用）===", flush=True)
    final = fit(imgs, ys, len(states),
                epochs=int(epochs * 2), n_copy=6, verbose=True)
    tr_probs = predict_probs(final, list(imgs))
    tr = float((tr_probs.argmax(1) == ys).mean())

    torch.save({
        "sd": final.state_dict(),
        "states": states,
        "actions": {s: STATE_ACTION.get(s, ("noop", 0, 0)) for s in states},
        "in_w": in_w, "in_h": in_h,
    }, args.out)
    print(f"\n训练集准确率 {tr:.3f}")
    print(f"耗时 {time.time()-t0:.0f}s -> {args.out}", flush=True)

    report = {
        "dataset": args.ds, "n_samples": int(len(ys)),
        "n_classes": len(states), "n_groups": len(set(groups)),
        "k_folds": k, "epochs": epochs,
        "strict_cv_acc": round(acc, 4),
        "random_baseline": round(1 / len(states), 4),
        "train_acc": round(tr, 4),
        "confusion_matrix": conf.tolist(),
        "states": states,
        "threshold_scan": scan,
        "seconds": round(time.time() - t0, 1),
        "note": ("真实截图界面分类器；仅用于菜单导航，"
                 "不代表会打 5V5。"),
    }
    with open(args.report, "w", encoding="utf-8") as f:
        json.dump(report, f, ensure_ascii=False, indent=1)
    print(f"报告 -> {args.report}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())