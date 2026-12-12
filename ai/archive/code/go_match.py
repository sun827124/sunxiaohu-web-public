"""从大厅稳定进入 5v5 人机对局，并采集全流程训练数据。

已验证的真实坐标（2800x1260）：
  对战          (1176,  914)
  5v5 卡片      ( 980,  893)
  开始游戏      (2246, 1050)
  分路-中路     (1218,  462)
  分路-确定     (1400, 1106)
  开始匹配      (1778, 1120)
  匹配确认      (1400, 1092)
"""
from __future__ import annotations

import json
import os
import time

import cv2
import numpy as np

import bot_base as b
import popups

DATA = "dataset_final"
W, H = 2800, 1260
SW, SH = 224, 100

STEPS = [
    ("tap_battle",  (1176,  914), 3.5, "battle_menu"),
    ("tap_5v5",     ( 980,  893), 3.5, "mode_page"),
    ("tap_play",    (2246, 1050), 4.0, "lobby_5v5"),
    ("tap_start",   (1778, 1120), 5.0, "matching"),
]

os.makedirs(DATA, exist_ok=True)
rows = []


def grab(tag: str) -> np.ndarray:
    f = b.screencap(os.path.join(DATA, f"full_{tag}.png"))
    small = cv2.resize(f, (SW, SH), interpolation=cv2.INTER_AREA)
    cv2.imwrite(os.path.join(DATA, f"m_{len(rows):04d}_{tag}.png"), small)
    rows.append({"file": f"m_{len(rows):04d}_{tag}.png", "state": tag,
                 "mean": round(float(f.mean()), 1),
                 "t": time.strftime("%H:%M:%S")})
    print(f"  grab {tag:16s} mean={float(f.mean()):6.1f}")
    return f


print("=== 清理弹窗 ===")
popups.dismiss_popups()
grab("lobby")

for name, (x, y), wait, tag in STEPS:
    print(f"=== {name} @({x},{y}) ===")
    b.tap(x, y)
    time.sleep(wait)
    popups.dismiss_popups(max_rounds=3, verbose=False)
    grab(tag)

print("=== 检查是否已进对局 ===")
for i in range(6):
    f = grab(f"wait_{i}")
    if float(f.mean()) < 60:
        print("  画面变暗，可能进入选人/加载")
        break
    time.sleep(4)

with open(os.path.join(DATA, "index.json"), "w", encoding="utf-8") as fh:
    json.dump(rows, fh, ensure_ascii=False, indent=1)
print(f"共 {len(rows)} 帧")
