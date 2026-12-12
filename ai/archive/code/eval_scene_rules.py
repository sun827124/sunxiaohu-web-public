"""复现 scene_rules 的全部验证结论（无需手机、无需 GPU）。

运行：
    python eval_scene_rules.py

输出：
    1) 端到端：规则命中多少张、正确多少、误判多少
    2) 留一组交叉验证：room 的 4 组轮流留出是否仍命中
    3) 扰动鲁棒性：上/下采样、亮度、噪声、JPEG 压缩
"""

import json
import os
import sys

import cv2
import numpy as np

from scene_rules import classify_rules

BASE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "ds_train_clean")


def load_all():
    idx = json.load(open(os.path.join(BASE, "index.json"), encoding="utf-8"))
    out = []
    for it in idx:
        fp = os.path.normpath(os.path.join(BASE, it["file"]))
        img = cv2.imdecode(np.fromfile(fp, dtype=np.uint8), cv2.IMREAD_COLOR)
        if img is not None:
            out.append((img, it["state"], it["group"]))
    return out


def part1(items):
    hit = good = 0
    bad = []
    for img, st, grp in items:
        s, _ = classify_rules(img)
        if s is None:
            continue
        hit += 1
        if s == st:
            good += 1
        else:
            bad.append((grp, st, s))
    print("[1] 端到端：命中 %d / %d 张，正确 %d，精度 %.1f%%"
          % (hit, len(items), good, 100.0 * good / max(hit, 1)))
    if bad:
        print("    误判：", bad)
    return bad


def part2(items):
    groups = sorted({g for _, st, g in items if st == "room"})
    print("[2] room 留一组交叉验证（共 %d 组）" % len(groups))
    for g in groups:
        te = [(img, st) for img, st, grp in items if grp == g]
        ok = sum(1 for img, st in te if classify_rules(img)[0] == st)
        print("    留出 %-12s %d/%d" % (g, ok, len(te)))


def variants(img):
    yield "orig", img
    yield "up480", cv2.resize(img, (480, 216), interpolation=cv2.INTER_LINEAR)
    yield "dn320", cv2.resize(img, (320, 144), interpolation=cv2.INTER_AREA)
    yield "bright+", np.clip(img.astype(np.int16) * 1.25, 0, 255).astype(np.uint8)
    yield "bright-", np.clip(img.astype(np.int16) * 0.80, 0, 255).astype(np.uint8)
    yield "noise", np.clip(img.astype(np.int16) +
                           np.random.RandomState(0).normal(0, 6, img.shape), 0, 255).astype(np.uint8)
    ok, buf = cv2.imencode(".jpg", img, [int(cv2.IMWRITE_JPEG_QUALITY), 60])
    yield "jpeg60", cv2.imdecode(buf, cv2.IMREAD_COLOR)


def part3(items):
    tgt = [(img, st) for img, st, _ in items if st in ("room", "aimode", "dialog")]
    res = {}
    for img, st in tgt:
        for name, v in variants(img):
            s, _ = classify_rules(v)
            r = res.setdefault(name, [0, 0])
            if s is not None:
                r[0] += 1
                r[1] += int(s == st)
    print("[3] 扰动鲁棒性（目标样本 %d 张）" % len(tgt))
    print("    %-10s %-6s %-6s %s" % ("扰动", "命中", "正确", "精度"))
    for k, (hit, good) in res.items():
        print("    %-10s %-6d %-6d %5.1f%%" % (k, hit, good, 100.0 * good / max(hit, 1)))


def main():
    items = load_all()
    print("载入 %d 张（ds_train_clean）\n" % len(items))
    bad = part1(items)
    print()
    part2(items)
    print()
    part3(items)
    return 0 if not bad else 1


if __name__ == "__main__":
    sys.exit(main())