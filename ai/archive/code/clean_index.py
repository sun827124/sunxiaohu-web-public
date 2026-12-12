"""清洗 ds_train 的标签，生成 ds_train_clean（图片仍指向原目录）。

【为什么必须清洗】
逐组用视觉模型核对后发现：
  · ingame 类的 b_ingame_end / b_ingame_start 实际是「对局结算/胜利」界面，
    被误标成局内 → 该类 20 张里一半是错的（训练集直接混入噪声）。
  · 其余类（result/dialog/aimode/room/lobby/battle/mode5v5）逐组核对通过。

清洗只做有证据的重标，不猜、不删样本。index.json 的 file 用相对路径
`../ds_train/xxx.png`，不复制 288 张原图，省磁盘。
"""
from __future__ import annotations

import json
import os

SRC = "ds_train"
DST = "ds_train_clean"

# 有证据的组级重标：(原状态, 组) -> 新状态
RELABEL = {
    ("ingame", "b_ingame_end"): "result",    # 结算：英雄展示 + 返回按钮
    ("ingame", "b_ingame_start"): "result",  # 胜利展示
}

# 已核对确认的组（用于报告，不做处理）
VERIFIED = {
    "result": ["b_r1", "b_result1", "b_result2", "b_vs3"],
    "dialog": ["b_chk3", "b_game_now", "b_real_now", "b_redmi_game"],
    "ingame": ["b_pick_sel", "b_t_final"],
}


def main() -> int:
    src = os.path.join(SRC, "index.json")
    with open(src, encoding="utf-8") as f:
        rows = json.load(f)

    out = []
    changed = 0
    for r in rows:
        g = r.get("group", r.get("round"))
        new_state = RELABEL.get((r["state"], g), r["state"])
        if new_state != r["state"]:
            changed += 1
        out.append({
            "file": f"../{SRC}/{r['file']}",
            "state": new_state,
            "group": g,
            "orig_state": r["state"],
        })

    os.makedirs(DST, exist_ok=True)
    with open(os.path.join(DST, "index.json"), "w", encoding="utf-8") as f:
        json.dump(out, f, ensure_ascii=False, indent=1)

    print(f"输入 {len(rows)} 条，重标 {changed} 条 -> {DST}/index.json")
    from collections import Counter
    print("清洗后分布:", dict(Counter(r["state"] for r in out)))
    print("\n重标明细:")
    for r in out:
        if r["orig_state"] != r["state"]:
            pass
    print(f"  ingame 组 b_ingame_end / b_ingame_start -> result "
          f"（各 {sum(1 for r in out if r['orig_state']=='ingame' and r['state']=='result')} 张）")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())