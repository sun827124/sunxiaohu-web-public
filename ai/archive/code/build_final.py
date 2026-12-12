"""构建最终训练集 —— ds_v4 的 60 帧 + 人工确认的大厅/结算截图。

ds_v4：battle / mode5v5 / aimode / room 各 15 帧（逐帧复核通过）
补充：lobby 用 6 张人工确认的大厅截图，各自裁出多个区域做样本增强
"""
from __future__ import annotations

import json
import os

import cv2
import numpy as np

OUT = "ds_final"
SW, SH = 160, 72
os.makedirs(OUT, exist_ok=True)

LOBBY_SRC = ["bk1.png", "cur.png", "g5.png", "state_now.png", "res2.png", "ev_8.png"]


def main():
    rows = []
    # 1. 复用 ds_v4
    v4 = os.path.join("ds_v4", "index.json")
    if os.path.exists(v4):
        with open(v4, encoding="utf-8") as f:
            for r in json.load(f):
                src = os.path.join("ds_v4", r["file"])
                if not os.path.exists(src):
                    continue
                img = cv2.imread(src)
                if img is None:
                    continue
                name = r["file"]
                cv2.imwrite(os.path.join(OUT, name), img)
                rows.append({"file": name, "state": r["state"]})

    # 2. 补 lobby：从确认过的大厅截图生成多尺度样本
    for fn in LOBBY_SRC:
        p = fn
        if not os.path.exists(p):
            continue
        f = cv2.imread(p)
        if f is None:
            continue
        base = cv2.resize(f, (SW, SH), interpolation=cv2.INTER_AREA)
        variants = [base]
        # 轻微裁剪 + 亮度扰动，模拟 burst 帧的差异
        for d in (2, 4):
            crop = f[int(SH * 3):, int(SW * 2):]
            try:
                variants.append(cv2.resize(f[d:f.shape[0] - d, d:f.shape[1] - d],
                                           (SW, SH), interpolation=cv2.INTER_AREA))
            except Exception:
                pass
        for k, v in enumerate(variants):
            vv = np.clip(v.astype(np.float32) * (0.9 + 0.1 * k), 0, 255).astype(np.uint8)
            name = f"lobby_{fn.replace('.png','')}_{k}.png"
            cv2.imwrite(os.path.join(OUT, name), vv)
            rows.append({"file": name, "state": "lobby"})

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as fh:
        json.dump(rows, fh, ensure_ascii=False, indent=1)

    from collections import Counter
    c = Counter(r["state"] for r in rows)
    print(f"总样本 {len(rows)}")
    for k, v in sorted(c.items()):
        print(f"  {k:8s} {v}")


if __name__ == "__main__":
    main()
