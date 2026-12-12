"""synced_page.py —— 把本机 phone.html 推到服务器 /ai/index.html。

为什么不靠 push_agent 定时同步：
  push_agent 每 10 分钟才检查一次页面，改完样式要等 10 分钟才生效，
  测 UI 时极难受。这个脚本是"立即生效"的入口，改完页面手动跑一次。

用法：
    python synced_page.py
"""
from __future__ import annotations

import hashlib
import os
import sys

try:
    sys.stdout.reconfigure(encoding="utf-8", errors="replace")
except Exception:
    pass

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import hok_ssh  # noqa: E402

REMOTE = "/www/wwwroot/sunxiaohu.top/ai/index.html"


def main() -> int:
    local = os.path.join(HERE, "phone.html")
    if not os.path.isfile(local):
        print("phone.html missing")
        return 1
    with open(local, "rb") as f:
        data = f.read()
    want = hashlib.sha256(data).hexdigest()
    print(f"local  {len(data)} B  sha256={want}")

    cli, sftp = hok_ssh.connect()
    try:
        tmp = REMOTE + ".tmp"
        with sftp.open(tmp, "wb") as f:
            f.write(data)
        try:
            sftp.posix_rename(tmp, REMOTE)
        except IOError:
            try:
                sftp.remove(REMOTE)
            except IOError:
                pass
            sftp.rename(tmp, REMOTE)
        with sftp.open(REMOTE, "rb") as f:
            back = f.read()
        got = hashlib.sha256(back).hexdigest()
        print(f"remote {len(back)} B  sha256={got}")
        if got != want:
            print("!! 哈希不一致")
            return 2
        print("OK 已同步（无需 reload nginx，静态文件即时生效）")
        return 0
    finally:
        try:
            sftp.close()
            cli.close()
        except Exception:
            pass


if __name__ == "__main__":
    raise SystemExit(main())
