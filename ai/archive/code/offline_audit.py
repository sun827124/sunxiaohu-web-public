"""离线审计 —— 在 socket 层强制阻断一切非本机连接，证明代码零外网依赖。

【为什么用 socket 层而不是关网卡】
关网卡会同时掐断 adb（它走 127.0.0.1:5037 的本地 socket），
结果是"分不清是代码依赖外网还是 adb 被掐"。
socket 层拦截能精确区分：
  - 127.0.0.1 / ::1 / localhost → 放行（adb、本地 IPC）
  - 任何外部 IP / 域名 → 抛异常并记录

跑通 = 证明这条链路（抓帧 → 模型推理 → 触控注入）完全不依赖网络。
"""
from __future__ import annotations

import socket
import sys
import time

BLOCKED: list[str] = []
ALLOWED: list[str] = []

_orig_connect = socket.socket.connect
_orig_connect_ex = socket.socket.connect_ex
_orig_getaddrinfo = socket.getaddrinfo


def _is_local(host) -> bool:
    if host is None:
        return True
    if isinstance(host, bytes):
        host = host.decode("utf-8", "replace")
    h = str(host)
    return (h.startswith("127.") or h in ("::1", "localhost", "0.0.0.0", "")
            or h.startswith("::ffff:127."))


def _guard_connect(self, address):
    if isinstance(address, tuple) and len(address) >= 2:
        host = address[0]
        if not _is_local(host):
            BLOCKED.append(f"connect→{host}:{address[1]}")
            raise OSError(
                f"[OFFLINE-AUDIT] 已阻断外网连接 {host}:{address[1]}"
            )
        ALLOWED.append(f"connect→{host}:{address[1]}")
    return _orig_connect(self, address)


def _guard_connect_ex(self, address):
    if isinstance(address, tuple) and len(address) >= 2:
        host = address[0]
        if not _is_local(host):
            BLOCKED.append(f"connect_ex→{host}:{address[1]}")
            return 111  # ECONNREFUSED，模拟无网
        ALLOWED.append(f"connect_ex→{host}:{address[1]}")
    return _orig_connect_ex(self, address)


def _guard_getaddrinfo(host, *a, **kw):
    if not _is_local(host):
        BLOCKED.append(f"dns→{host}")
        raise socket.gaierror(f"[OFFLINE-AUDIT] 已阻断 DNS 解析 {host}")
    return _orig_getaddrinfo(host, *a, **kw)


def install() -> None:
    socket.socket.connect = _guard_connect
    socket.socket.connect_ex = _guard_connect_ex
    socket.getaddrinfo = _guard_getaddrinfo


def report() -> None:
    print("\n" + "=" * 70)
    print("离线审计结果")
    print("=" * 70)
    print(f"  放行的本机连接: {len(ALLOWED)}")
    for a in sorted(set(ALLOWED))[:10]:
        print(f"    ✓ {a}")
    print(f"  被阻断的外网尝试: {len(BLOCKED)}")
    if BLOCKED:
        for b in sorted(set(BLOCKED))[:20]:
            print(f"    ✗ {b}")
        print("\n  ⚠ 存在外网依赖，需处理")
    else:
        print("    （无）")
        print("\n  ✅ 全程零外网请求，可完全离线运行")


if __name__ == "__main__":
    install()
    print("已启用离线审计（socket 层阻断外网）")
    print("-" * 70)

    # 1) 验证阻断本身有效（这一步的尝试不计入业务统计）
    try:
        socket.create_connection(("1.1.1.1", 80), timeout=2)
        print("✗ 阻断失效！能连外网")
    except Exception as e:
        print(f"✓ 阻断有效: {type(e).__name__}")
    # 清掉自测产生的记录，只保留业务代码的尝试
    ALLOWED.clear()
    BLOCKED.clear()

    # 2) 跑完整链路
    import cv2
    import numpy as np
    import torch

    import bot_base as b
    from model import SmallPolicy, IN_W, IN_H

    print("\n[1] 抓帧")
    t0 = time.time()
    f = b.screencap("offline_frame.png")
    print(f"    ✓ {f.shape} 耗时 {time.time()-t0:.2f}s")

    print("\n[2] 模型推理")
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
    dt = (time.time() - t0) * 1000
    import torch.nn.functional as F
    probs = F.softmax(logits, 1)[0]
    i = int(probs.argmax())
    print(f"    ✓ 推理 {dt:.2f}ms → {ck['states'][i]} conf={float(probs[i]):.3f}")

    print("\n[3] 触控注入")
    t0 = time.time()
    b.tap(1400, 1300)
    print(f"    ✓ 耗时 {time.time()-t0:.2f}s")

    report()
