"""selfcheck_startup.py —— 真执行式自检：把所有常驻脚本真正 import 一遍。

为什么需要它（血泪）：
  `python -m py_compile xxx.py` 只检查**语法**，不检查**名字是否存在**。
  实测踩过两次：
    ① 插入 HD 代码时把 capture_loop 的函数头吞了 → py_compile 通过，
       启动却 NameError；
    ② 给 push_agent 加 threading.Lock() 但忘了 import threading →
       py_compile 通过，启动却 NameError。
  两次都是"编译过了、跑不起来"。

  正确做法：真 import 一遍（模块级代码会全部执行），
  名字缺失、锁建不起来这类错误立刻暴露。

用法：
    python hok-bot/selfcheck_startup.py
"""
from __future__ import annotations

import importlib
import os
import sys
import traceback

try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
sys.path.insert(0, os.path.join(os.path.dirname(HERE), "server"))

# 只 import 不会自己跑起来的模块（不含 __main__ 逻辑的）
MODULES = [
    "push_agent",
    "hok_ssh",
    "nav",           # 不存在，跳过
    "upload_doc",
    "deploy",
    "verify",
]


def main() -> int:
    ok = bad = skip = 0
    for name in MODULES:
        path_py = os.path.join(HERE, name + ".py")
        path_srv = os.path.join(os.path.dirname(HERE), "server", name + ".py")
        if not (os.path.isfile(path_py) or os.path.isfile(path_srv)):
            print(f"[SKIP] {name}（文件不存在）")
            skip += 1
            continue
        try:
            importlib.import_module(name)
            print(f"[OK  ] {name} import 成功")
            ok += 1
        except Exception as e:
            print(f"[FAIL] {name}: {type(e).__name__}: {e}")
            tb = traceback.format_exc().splitlines()[-6:]
            for ln in tb:
                print("       " + ln)
            bad += 1
    print(f"\n===== import 自检：成功 {ok} / 失败 {bad} / 跳过 {skip} =====")
    return 0 if bad == 0 else 1


if __name__ == "__main__":
    raise SystemExit(main())
