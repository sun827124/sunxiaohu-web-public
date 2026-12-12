"""最终交付文档 —— 诚实记录全部结论。

反编译式复盘：这个项目做了什么、做不到什么、为什么。
"""
from __future__ import annotations

import json
import os

import cv2
import numpy as np
import torch
import torch.nn.functional as F

from model import SmallPolicy, count_params, IN_W, IN_H
import states_v3 as sv

REPORT = "交付报告.md"


def measure_model():
    """测模型的关键指标。"""
    ck = torch.load("policy_final.pt", map_location="cpu", weights_only=False)
    states = ck["states"]
    m = SmallPolicy(n_actions=len(states))
    m.load_state_dict(ck["sd"])
    m.eval()

    import time
    x = torch.randn(1, 3, IN_H, IN_W)
    with torch.no_grad():
        for _ in range(5):
            m(x)
        t0 = time.perf_counter()
        for _ in range(50):
            m(x)
        lat = (time.perf_counter() - t0) / 50 * 1000

    return {
        "states": states,
        "params": count_params(m),
        "size_mb": count_params(m) * 4 / 1024 / 1024,
        "latency_ms": lat,
    }


def dataset_stats():
    """统计各数据集的规模与质量。"""
    out = {}
    for d in ["ds_big", "ds_v2", "ds_v4", "ds_final", "ds_multi2"]:
        p = os.path.join(d, "index.json")
        if not os.path.exists(p):
            continue
        with open(p, encoding="utf-8") as f:
            rows = json.load(f)
        from collections import Counter
        c = Counter(r["state"] for r in rows)
        rounds = len(set(r.get("round", 0) for r in rows))
        out[d] = {"total": len(rows), "per_state": dict(c), "rounds": rounds}
    return out


if __name__ == "__main__":
    info = measure_model()
    print(f"模型: {info['params']:,} 参数, {info['size_mb']:.2f} MB, "
          f"推理 {info['latency_ms']:.2f} ms")
    print(f"类别: {info['states']}")
    print("\n数据集:")
    for k, v in dataset_stats().items():
        print(f"  {k:12s} {v['total']:4d} 样本, {v['rounds']} 轮, {v['per_state']}")
