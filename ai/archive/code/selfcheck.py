"""离线自检 —— 一次性确认：依赖齐、模型能加载、链路能跑、零外网。

在断网机器上的第一条命令就该是它。任何一项失败都能立刻定位。

用法：
    .venv-offline\\Scripts\\python.exe selfcheck.py
"""
from __future__ import annotations

import os
import socket
import sys
import time

FAIL = []
OK = []


def check(name: str, fn):
    try:
        r = fn()
        OK.append((name, r))
        print(f"  [OK]   {name}: {r}")
        return True
    except Exception as e:
        FAIL.append((name, f"{type(e).__name__}: {e}"))
        print(f"  [FAIL] {name}: {type(e).__name__}: {e}")
        return False


def main():
    print("=" * 66)
    print("王者荣耀本地小模型 · 离线自检")
    print("=" * 66)
    print(f"Python: {sys.version.split()[0]}  ({sys.executable})")

    # ---------- 1. 依赖 ----------
    print("\n[1/5] 依赖检查")

    def dep_torch():
        import torch
        return f"{torch.__version__}  cuda={torch.cuda.is_available()}"

    def dep_cv2():
        import cv2
        return cv2.__version__

    def dep_av():
        import av
        return av.__version__

    def dep_np():
        import numpy
        return numpy.__version__

    check("torch", dep_torch)
    check("opencv", dep_cv2)
    check("PyAV", dep_av)
    check("numpy", dep_np)

    # ---------- 2. 模型文件 ----------
    print("\n[2/5] 模型检查")

    def model_load():
        import torch
        from model import SmallPolicy, count_params
        if not os.path.exists("policy_final.pt"):
            raise FileNotFoundError("policy_final.pt 不存在")
        ck = torch.load("policy_final.pt", map_location="cpu", weights_only=False)
        m = SmallPolicy(n_actions=len(ck["states"]))
        m.load_state_dict(ck["sd"])
        m.eval()
        return (f"{count_params(m):,} 参数, "
                f"{count_params(m)*4/1024/1024:.2f} MB, "
                f"{len(ck['states'])} 类 {ck['states']}")

    check("policy_final.pt", model_load)

    # ---------- 3. ADB ----------
    print("\n[3/5] ADB 检查")

    def adb_device():
        import bot_base as b
        out = b.sh("echo ok")
        if "ok" not in out:
            raise RuntimeError(f"adb shell 无响应: {out!r}")
        import re
        focus = b.focus()
        return f"adb 可用, 当前前台 {focus[:70]}"

    check("adb 连接", adb_device)

    # ---------- 4. 完整链路 ----------
    print("\n[4/5] 完整链路（抓帧 → 推理 → 注入）")

    def pipeline():
        import cv2
        import numpy as np
        import torch
        import torch.nn.functional as F
        import bot_base as b
        from model import SmallPolicy, IN_W, IN_H

        t0 = time.time()
        f = b.screencap()
        grab_ms = (time.time() - t0) * 1000

        ck = torch.load("policy_final.pt", map_location="cpu", weights_only=False)
        m = SmallPolicy(n_actions=len(ck["states"]))
        m.load_state_dict(ck["sd"])
        m.eval()
        im = cv2.resize(f, (IN_W, IN_H), interpolation=cv2.INTER_AREA)
        x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
        xt = torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)

        t0 = time.time()
        with torch.no_grad():
            logits, xy = m(xt)
        inf_ms = (time.time() - t0) * 1000
        probs = F.softmax(logits, 1)[0]
        i = int(probs.argmax())
        return (f"抓帧 {grab_ms:.0f}ms, 推理 {inf_ms:.1f}ms, "
                f"判定={ck['states'][i]} conf={float(probs[i]):.2f}")

    check("端到端", pipeline)

    # ---------- 5. 离线证明 ----------
    print("\n[5/5] 离线证明（socket 层阻断外网后跑完整链路）")
    print("      说明：机器能上网是正常的，这项证明的是「工具本身不需要网络」")

    def offline_proof():
        """在 socket 层阻断外网，再跑一遍抓帧+推理。能跑通 = 真离线。"""
        sock_mod = __import__("socket")
        orig_connect = sock_mod.socket.connect
        orig_gai = sock_mod.getaddrinfo

        def guard_connect(self, address):
            if isinstance(address, tuple) and len(address) >= 2:
                h = str(address[0])
                if not (h.startswith("127.") or h in ("::1", "localhost")
                        or h.startswith("::ffff:127.")):
                    raise OSError(f"[OFFLINE] 阻断 {h}")
            return orig_connect(self, address)

        def guard_gai(host, *a, **kw):
            h = str(host) if host is not None else ""
            if not (h.startswith("127.") or h in ("::1", "localhost", "")):
                raise sock_mod.gaierror(f"[OFFLINE] 阻断 DNS {h}")
            return orig_gai(host, *a, **kw)

        sock_mod.socket.connect = guard_connect
        sock_mod.getaddrinfo = guard_gai
        try:
            import cv2
            import torch
            import torch.nn.functional as F
            import numpy as np
            import bot_base as b
            from model import SmallPolicy, IN_W, IN_H

            f = b.screencap()
            ck = torch.load("policy_final.pt", map_location="cpu", weights_only=False)
            m = SmallPolicy(n_actions=len(ck["states"]))
            m.load_state_dict(ck["sd"])
            m.eval()
            im = cv2.resize(f, (IN_W, IN_H), interpolation=cv2.INTER_AREA)
            x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
            xt = torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)
            with torch.no_grad():
                lo, _ = m(xt)
            pr = F.softmax(lo, 1)[0]
            i = int(pr.argmax())
            return (f"断网状态下可用 → {ck['states'][i]} "
                    f"conf={float(pr[i]):.2f} ✓")
        finally:
            sock_mod.socket.connect = orig_connect
            sock_mod.getaddrinfo = orig_gai

    check("断网可用性", offline_proof)

    # ---------- 汇总 ----------
    print("\n" + "=" * 66)
    print(f"结果: {len(OK)} 项通过, {len(FAIL)} 项失败")
    if FAIL:
        print("\n失败项:")
        for n, e in FAIL:
            print(f"  - {n}: {e}")
        print("\n建议: 先跑 install_offline.bat 修复依赖")
        return 1
    print("\n✅ 全部通过，可完全离线运行")
    print("   下一步: 双击 run_offline.bat 选择功能")
    return 0


if __name__ == "__main__":
    sys.exit(main())
