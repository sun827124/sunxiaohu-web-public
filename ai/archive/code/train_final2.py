"""鍦?ds_v2锛?4 鏍锋湰 / 5 绫伙級涓婅缁冨苟瀵规瘮鏁堟灉銆?
銆愬姣斿疄楠屻€?  ds_big锛?9 鏍锋湰 / 6 绫?鈫?浜ゅ弶楠岃瘉 51.3%
  ds_v2 锛?4 鏍锋湰 / 5 绫?鈫?鏈剼鏈?鏍锋湰缈诲€嶃€佸幓鎺夋槗娣锋穯鐨?login 绫伙紝棰勬湡鍑嗙‘鐜囨樉钁楁彁鍗囥€?"""
from __future__ import annotations

import json
import os
import random
import time

import cv2
import numpy as np
import torch
import torch.nn.functional as F

from model import SmallPolicy, count_params, IN_W, IN_H

DS = "ds_final"
SEED = 23

# 鐘舵€?-> (鍔ㄤ綔鍚? 鐪熷疄 x, 鐪熷疄 y)
STATE_ACTION = {
    "lobby":   ("tap_battle",      1176,  914),
    "battle":  ("tap_5v5",          980,  893),
    "mode5v5": ("tap_ai_mode",     1779, 1044),
    "aimode":  ("tap_difficulty1", 1344,  308),
    "room":    ("tap_start_match", 1774, 1155),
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
        p = os.path.join(DS, r["file"])
        im = cv2.imread(p)
        if im is None:
            continue
        imgs.append(cv2.resize(im, (IN_W, IN_H), interpolation=cv2.INTER_AREA))
        ys.append(s2i[r["state"]])
    xy_table = np.zeros((len(states), 2), np.float32)
    for s, i in s2i.items():
        _, x, y = STATE_ACTION[s]
        xy_table[i] = [x / W, y / H]
    return np.array(imgs), np.array(ys), xy_table, states


def aug(im, rng):
    h, w = im.shape[:2]
    x = im
    if rng.random() < 0.8:
        d = rng.randint(1, 5)
        x = cv2.resize(x[d:h - d, d:w - d], (w, h))
    if rng.random() < 0.9:
        x = np.clip(x.astype(np.float32) * rng.uniform(0.7, 1.3), 0, 255).astype(np.uint8)
    if rng.random() < 0.4:
        g = np.array([rng.uniform(0.9, 1.1) for _ in range(3)], np.float32)
        x = np.clip(x.astype(np.float32) * g, 0, 255).astype(np.uint8)
    if rng.random() < 0.4:
        x = cv2.GaussianBlur(x, (3, 3), 0)
    return x


def to_batch(imgs):
    a = np.stack([cv2.cvtColor(i, cv2.COLOR_BGR2RGB) for i in imgs]).astype(np.float32)
    return torch.from_numpy((a / 255.0 - 0.5) / 0.5).permute(0, 3, 1, 2)


def fit(imgs, ys, xy_table, n_cls, epochs=200, n_copy=8, seed=SEED, verbose=False):
    torch.manual_seed(seed)
    rng = random.Random(seed)
    m = SmallPolicy(n_actions=n_cls)
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3, weight_decay=1e-3)
    sch = torch.optim.lr_scheduler.CosineAnnealingLR(opt, T_max=epochs)
    y_t = torch.tensor(ys, dtype=torch.long)
    t_t = torch.from_numpy(xy_table)
    for ep in range(epochs):
        m.train()
        ims = []
        for _ in range(n_copy):
            ims.extend([aug(i, rng) for i in imgs])
        xb = to_batch(ims)
        yb = y_t.repeat(n_copy)
        lo, xy = m(xb)
        xy_sel = xy[torch.arange(len(yb)), yb]
        loss = (F.cross_entropy(lo, yb, label_smoothing=0.05)
                + 10.0 * F.mse_loss(xy_sel, t_t[yb]))
        opt.zero_grad(); loss.backward(); opt.step(); sch.step()
        if verbose and ep % 50 == 0:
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


def cross_val(imgs, ys, xy_table, n_cls, k=5):
    n = len(imgs)
    order = list(range(n))
    random.Random(SEED).shuffle(order)
    folds = [order[i::k] for i in range(k)]
    conf = np.zeros((n_cls, n_cls), int)
    for fi in range(k):
        te = set(folds[fi])
        tr = np.array([i for i in range(n) if i not in te])
        ti = sorted(te)
        m = fit(imgs[tr], ys[tr], xy_table, n_cls, epochs=150)
        p = predict(m, [imgs[i] for i in ti])
        for j, i in enumerate(ti):
            conf[ys[i], p[j]] += 1
        print(f"  fold {fi+1}/{k}: acc={np.trace(conf)/max(conf.sum(),1):.3f}")
    return float(np.trace(conf)) / max(conf.sum(), 1), conf


if __name__ == "__main__":
    imgs, ys, xy_table, states = load()
    print(f"鏁版嵁 {len(imgs)} 鏉?/ {len(states)} 绫? {states}")
    print(f"妯″瀷 {count_params(SmallPolicy(n_actions=len(states))):,} 鍙傛暟")

    t0 = time.time()
    print("\n=== 5 鎶樹氦鍙夐獙璇?===")
    acc, conf = cross_val(imgs, ys, xy_table, len(states), k=5)
    print(f"\n鍑嗙‘鐜? {acc:.3f}  (闅忔満鍩虹嚎 {1/len(states):.3f}, "
          f"{acc/(1/len(states)):.1f}脳 闅忔満)")
    print("\n娣锋穯鐭╅樀:")
    print("         " + "".join(f"{s[:7]:>9s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:9d}" for j in range(len(states))))

    print("\n=== 鍏ㄩ噺璁粌 ===")
    final = fit(imgs, ys, xy_table, len(states), epochs=300, n_copy=10, verbose=True)
    torch.save({"sd": final.state_dict(), "states": states,
                "actions": {s: STATE_ACTION[s] for s in states},
                "xy_table": xy_table, "in_w": IN_W, "in_h": IN_H}, "policy_v2.pt")
    tr = float(np.mean(np.array(predict(final, list(imgs))) == ys))
    print(f"\n璁粌闆嗗噯纭巼 {tr:.3f}")
    print(f"鑰楁椂 {time.time()-t0:.0f}s -> policy_v2.pt")

