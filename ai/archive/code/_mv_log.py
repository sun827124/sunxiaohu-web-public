import io
import re

P = r"D:\王者荣耀AI训练\对接文档.md"
s = io.open(P, encoding="utf-8").read()
lines = s.splitlines(keepends=True)

START = "### 2026-11-28（第三轮：澄清离线定义）"
ANCHOR_INSERT = "### 2026-11-28（第五轮：服务器能力规划方案 → 修正 → 动工落地）"

si = next(i for i, l in enumerate(lines) if l.startswith(START))
ai = next(i for i, l in enumerate(lines) if l.startswith(ANCHOR_INSERT))

# 截取范围：从 START 到 "## 11. 下一步" 之前，去掉末尾的分隔线与空行
end = next(i for i, l in enumerate(lines) if l.startswith("## 11. 下一步"))
block = lines[si:end]
# 去掉尾部空行与 "---" 分隔
while block and block[-1].strip() in ("", "---"):
    block.pop()

assert block and block[0].startswith(START)
print("block lines:", len(block))

# 从原位置删除（连同一行多余空行）
rest = lines[:si] + lines[end:]
# 重新定位插入点
ai2 = next(i for i, l in enumerate(rest) if l.startswith(ANCHOR_INSERT))
out = rest[:ai2] + block + ["\n"] + rest[ai2:]

io.open(P, "w", encoding="utf-8").write("".join(out))
print("moved ok, lines:", len(out))