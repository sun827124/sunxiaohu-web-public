"""璁粌鐣岄潰璇嗗埆妯″瀷 鈥斺€?鎵归噺璁粌鐗堬紙姣旈€愭牱鏈揩 30 鍊嶏級銆?
銆愭€ц兘鏁欒銆?閫愭牱鏈?forward+backward锛?9 鏍锋湰 脳 30ms 脳 120 epoch 脳 6 鎶?鈮?15 鍒嗛挓銆?鏁存壒鍓嶅悜锛?9 鏍锋湰涓€娆″墠鍚?鈮?35ms锛?00 epoch 脳 6 鎶?鈮?40 绉掋€?灏忔暟鎹泦涓?batch size = 鍏ㄩ噺鏄渶浼樼殑锛屾病鏈?mini-batch 鐨勫繀瑕併€?
銆愭ā鍨嬫暀璁€?BatchNorm 鍦?batch=1 鏃剁粺璁￠噺澶辩湡锛岃缁冮泦鍑嗙‘鐜囦細鎺夊埌 1/20銆傚繀椤荤敤 GroupNorm銆?
鏁版嵁锛? 涓晫闈?脳 6-7 甯ц繛閲?= 39 鏍锋湰
璇勪及锛? 鎶樹氦鍙夐獙璇侊紙璇氬疄鎶ュ憡娉涘寲鑳藉姏锛屼笉鐪嬭缁冮泦鍑嗙‘鐜囷級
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
    """鍦ㄧ嚎澧炲己锛氭瘡杞敓鎴?n_copy 浠藉寮哄壇鏈紝鍫嗘垚涓€涓ぇ batch銆?""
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
    """杩斿洖姣忎釜鏍锋湰鐨?argmax 棰勬祴銆?""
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
    print(f"鏁版嵁 {len(imgs)} 鏉?/ {len(states)} 绫? {states}")
    print(f"妯″瀷鍙傛暟 {count_params(SmallPolicy(n_actions=len(states)))}")

    t0 = time.time()
    print("\n=== 6 鎶樹氦鍙夐獙璇?===")
    acc, conf = cross_val(imgs, ys, xys, len(states), k=6)
    print(f"\n浜ゅ弶楠岃瘉鍑嗙‘鐜? {acc:.3f}  (闅忔満鍩虹嚎 {1/len(states):.3f})")
    print("\n娣锋穯鐭╅樀 (琛?鐪? 鍒?棰勬祴):")
    print("         " + "".join(f"{s[:7]:>8s}" for s in states))
    for i, s in enumerate(states):
        print(f"{s[:8]:8s} " + "".join(f"{conf[i,j]:8d}" for j in range(len(states))))

    print("\n=== 鍏ㄩ噺璁粌 ===")
    final = fit(imgs, ys, xys, len(states), epochs=250, n_copy=8, verbose=True)
    torch.save({"sd": final.state_dict(), "states": states,
                "actions": {s: STATE_ACTION[s] for s in states}}, "policy.pt")
    tr_acc = np.mean(np.array(predict_batch(final, list(imgs))) == ys)
    print(f"\n璁粌闆嗗噯纭巼: {tr_acc:.3f}")
    print(f"鎬昏€楁椂 {time.time()-t0:.0f}s, 妯″瀷宸插瓨 policy.pt")

