"""小 CNN 策略网络 —— 每动作独立坐标头（关键修正）。

【坐标头设计教训】
错误做法：一个 xy_head 输出 2 维坐标，所有动作共享。
  结果：推理时输出的是所有训练坐标的"平均值" (1532,685)，
        正确值应该是 (1344,308)。单一回归头在类别条件切换时会退化成均值。
正确做法：输出 n_actions × 2，每个动作有自己的坐标，
  推理时取 argmax 动作对应的那组坐标。这样坐标与动作语义绑定，不会串。

其余设计（沿用已验证结论）：
- GroupNorm（BatchNorm 在 batch=1 时统计量失真）
- 输入 72x160，4 个 stride-2 stage，约 10 万参数，单帧 1.9ms
"""
from __future__ import annotations

import torch
import torch.nn as nn

IN_W, IN_H = 160, 72


def gn(c: int) -> nn.GroupNorm:
    g = 8 if c % 8 == 0 else (4 if c % 4 == 0 else 1)
    return nn.GroupNorm(g, c)


class SmallPolicy(nn.Module):
    def __init__(self, n_actions: int = 6, feat: int = 192):
        super().__init__()
        self.n_actions = n_actions

        def stage(ci, co):
            return nn.Sequential(
                nn.Conv2d(ci, co, 3, stride=2, padding=1, bias=False),
                gn(co),
                nn.ReLU(inplace=True),
            )

        self.features = nn.Sequential(
            stage(3, 16),        # 72x160 -> 36x80
            stage(16, 32),       # -> 18x40
            stage(32, 64),       # -> 9x20
            stage(64, 96),       # -> 5x10
            nn.AdaptiveAvgPool2d((1, 1)),
        )
        self.head = nn.Sequential(
            nn.Flatten(),
            nn.Linear(96, feat),
            nn.ReLU(inplace=True),
            nn.Dropout(0.1),
        )
        self.act_head = nn.Linear(feat, n_actions)
        # 每动作 2 个坐标
        self.xy_head = nn.Linear(feat, n_actions * 2)
        with torch.no_grad():
            self.xy_head.bias.zero_()

    def forward(self, x):
        """返回 (action_logits[B,A], xy[B,A,2] in [0,1])。"""
        z = self.head(self.features(x))
        logits = self.act_head(z)
        raw = self.xy_head(z).view(-1, self.n_actions, 2)
        return logits, torch.sigmoid(raw)


def count_params(m) -> int:
    return sum(p.numel() for p in m.parameters())


if __name__ == "__main__":
    import time
    import torch.nn.functional as F
    m = SmallPolicy(n_actions=6)
    print(f"输入 {IN_H}x{IN_W}, 参数 {count_params(m):,} "
          f"({count_params(m)*4/1024/1024:.2f} MB fp32)")

    B = 48
    x = torch.randn(B, 3, IN_H, IN_W)
    y = torch.randint(0, 6, (B,))
    t = torch.rand(B, 6, 2)      # 每动作一个目标坐标
    opt = torch.optim.AdamW(m.parameters(), lr=3e-3)
    for _ in range(2):
        lo, xy = m(x)
        loss = F.cross_entropy(lo, y) + 3 * F.mse_loss(xy, t)
        opt.zero_grad(); loss.backward(); opt.step()

    t0 = time.perf_counter(); N = 10
    for _ in range(N):
        lo, xy = m(x)
        loss = F.cross_entropy(lo, y) + 3 * F.mse_loss(xy, t)
        opt.zero_grad(); loss.backward(); opt.step()
    dt = (time.perf_counter() - t0) / N
    print(f"单步(48样本) {dt*1000:.0f} ms -> 150ep ≈ {dt*150:.1f}s")

    m.eval()
    with torch.no_grad():
        t0 = time.perf_counter()
        for _ in range(50):
            m(x[:1])
        print(f"单帧推理 {(time.perf_counter()-t0)/50*1000:.2f} ms")
