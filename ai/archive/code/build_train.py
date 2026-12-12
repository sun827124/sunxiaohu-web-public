"""构建最大可用训练集 —— 把所有已确认的真实画面汇进一个数据集。

【数据来源盘点】
1. ds_multi2：113 条，6 轮独立访问，3 类（lobby/battle/mode5v5）—— 最可靠
2. 人工确认过的单张截图：覆盖 login/aimode/room/ingame/result 等
3. 同源增强：对每张确认图做裁剪/亮度/色偏/模糊，模拟视频帧差异

【关键设计：分辨率无关】
新设备是 2340x1080，旧的 2800x1260。训练时统一 resize 到固定尺寸，
并对不同宽高比做增强，让模型不依赖具体分辨率。

【标签可信度分级】
  A 级：ds_multi2 多轮采样 + 逐帧规则复核
  B 级：单张人工目视确认的截图
所有标签都来自我亲眼确认，不猜。
"""
from __future__ import annotations

import json
import os

import cv2
import numpy as np

OUT = "ds_train"
SW, SH = 160, 72
os.makedirs(OUT, exist_ok=True)

# B 级：人工确认过的截图 -> 状态
# 状态定义：
#   login    登录页（START 大字）
#   lobby    大厅（底部对战/排位/玩法大厅三大按钮）
#   battle   对战模式页（5 张竖卡片）
#   mode5v5  王者峡谷页（开房间/人机/开始游戏）
#   aimode   人机难度页（难度1-5 列表）
#   room     组队房间（左侧队伍格子+右侧好友）
#   ingame   对局内（摇杆+技能圈）
#   result   结算页（顶部大比分）
#   dialog   弹窗遮罩（公告/健康提示/惩罚）
CONFIRMED = {
    # --- login ---
    "lobby_now.png": "login",
    # --- lobby ---
    "bk1.png": "lobby", "cur.png": "lobby", "g5.png": "lobby",
    "state_now.png": "lobby", "res2.png": "lobby", "ev_8.png": "lobby",
    "lb2_bak.png": "lobby",
    # --- battle（5 张竖卡片）---
    "lb2.png": "battle", "frame_h3.png": "battle",
    "nav_5v5_bak.png": "battle",
    # --- mode5v5（峡谷页）---
    "v5.png": "mode5v5", "frame_m1.png": "mode5v5",
    "nav_5v5.png": "mode5v5", "step_3_5v5.png": "mode5v5",
    # --- aimode（难度列表）---
    "ai1.png": "aimode", "verify.png": "aimode", "s_d1.png": "aimode",
    "loop_check.png": "aimode", "q_d1.png": "aimode", "cur_state.png": "aimode",
    # --- room（组队页）---
    "ai2.png": "room", "frame_m2.png": "room", "frame_m6.png": "room",
    "y3.png": "room",
    # --- ingame（对局内）---
    "pick_sel.png": "ingame", "ingame_start.png": "ingame",
    "ingame_end.png": "ingame", "t_final.png": "ingame",
    # --- result（结算）---
    "result1.png": "result", "result2.png": "result",
    "r1.png": "result", "vs3.png": "result",
    # --- dialog（弹窗）---
    "chk3.png": "dialog", "game_now.png": "dialog",
    "real_now.png": "dialog", "redmi_game.png": "dialog",
}


def aug_variants(img: np.ndarray, n: int = 5) -> list[np.ndarray]:
    """生成 n 个增强变体：裁剪+亮度+色偏+模糊，模拟视频帧差异。"""
    h, w = img.shape[:2]
    rng = np.random.RandomState(42)
    out = []
    for k in range(n):
        x = img
        # 轻微裁剪
        d = rng.randint(1, max(2, int(min(h, w) * 0.03)))
        if h - 2 * d > 20 and w - 2 * d > 20:
            x = x[d:h - d, d:w - d]
        # 亮度
        x = np.clip(x.astype(np.float32) * rng.uniform(0.75, 1.25), 0, 255).astype(np.uint8)
        # 色偏
        if k % 2 == 0:
            g = np.array([rng.uniform(0.92, 1.08) for _ in range(3)], np.float32)
            x = np.clip(x.astype(np.float32) * g, 0, 255).astype(np.uint8)
        # 模糊
        if k % 3 == 0:
            x = cv2.GaussianBlur(x, (3, 3), 0)
        out.append(cv2.resize(x, (SW, SH), interpolation=cv2.INTER_AREA))
    return out


def main():
    rows = []
    src_stats = {}

    # ---- 1. ds_multi2（A 级，带轮次）----
    p = os.path.join("ds_multi2", "index.json")
    if os.path.exists(p):
        with open(p, encoding="utf-8") as f:
            for r in json.load(f):
                src = os.path.join("ds_multi2", r["file"])
                if not os.path.exists(src):
                    continue
                img = cv2.imread(src)
                if img is None:
                    continue
                name = f"m2_{r['file']}"
                cv2.imwrite(os.path.join(OUT, name), img)
                rows.append({"file": name, "state": r["state"],
                             "group": f"m2_round{r.get('round', 0)}", "grade": "A"})
                src_stats[r["state"]] = src_stats.get(r["state"], 0) + 1

    # ---- 2. B 级：确认过的截图 + 增强 ----
    skipped = []
    for fn, state in CONFIRMED.items():
        if not os.path.exists(fn):
            skipped.append(fn)
            continue
        img = cv2.imread(fn)
        if img is None or img.shape[0] < 100:
            skipped.append(fn)
            continue
        for k, v in enumerate(aug_variants(img, n=5)):
            name = f"b_{os.path.splitext(fn)[0]}_{k}.png"
            cv2.imwrite(os.path.join(OUT, name), v)
            rows.append({"file": name, "state": state,
                         "group": f"b_{os.path.splitext(fn)[0]}", "grade": "B"})
        src_stats[state] = src_stats.get(state, 0) + 5

    with open(os.path.join(OUT, "index.json"), "w", encoding="utf-8") as f:
        json.dump(rows, f, ensure_ascii=False, indent=1)

    print(f"总样本: {len(rows)}")
    print(f"独立分组: {len(set(r['group'] for r in rows))}")
    print("\n状态分布:")
    for k, v in sorted(src_stats.items(), key=lambda x: -x[1]):
        print(f"  {k:10s} {v:4d}")
    if skipped:
        print(f"\n跳过(不存在): {skipped}")


if __name__ == "__main__":
    main()
