"""简化 MOBA 模拟环境 —— 提供真正的 状态→动作→奖励 闭环。

【为什么必须自己建环境】
训练"会打 MOBA"的模型，必须能反复试错并拿到奖励。
实测结论：
  · 真机：USB 坏、无线带宽 0.12MB/s、截图 20 秒 → 无法闭环
  · hok_env：需申请 license + Docker + WSL，且只有 1v1/3v3
  · 静态截图：只有画面没有奖励 → 只能做分类，学不会打

所以自建一个**保留 MOBA 核心决策结构**的简化环境：
  · 一条兵线（模仿王者对抗路）
  · 双方英雄：血量、位置、技能 CD
  · 小兵：会推进、会攻击
  · 防御塔：会打入侵者
  · 胜负：推掉对方水晶

【保留的核心决策难点】
  1. 补兵 vs 消耗敌方（经济 vs 换血）
  2. 兵线压力 vs 回城补给（进退取舍）
  3. 技能时机（CD 管理）
  4. 塔下强杀风险

【奖励设计】
  + 击杀小兵/英雄
  + 推塔
  - 死亡
  - 被塔打

这不是王者本体，但**决策结构与之一致**，训出来的策略可以迁移思路。
"""
from __future__ import annotations

import math
from dataclasses import dataclass, field

import numpy as np

MAX_STEPS = 600
LANE_LEN = 100.0          # 兵线长度（一维）
HERO_MAX_HP = 1000.0
MINION_HP = 100.0
TOWER_HP = 1500.0
CRYSTAL_HP = 3000.0
TOWER_RANGE = 18.0
TOWER_DPS = 120.0
HERO_ATTACK_RANGE = 12.0
HERO_ATTACK_DMG = 90.0
HERO_ATTACK_CD = 0.6      # 秒
SKILL_RANGE = 22.0
SKILL_DMG = 260.0
SKILL_CD = 6.0
MINION_ATTACK_RANGE = 5.0
MINION_ATTACK_DMG = 18.0
MINION_SPEED = 6.0
HERO_SPEED = 16.0
MINION_SPAWN_INTERVAL = 8.0


@dataclass
class Unit:
    x: float
    hp: float
    max_hp: float
    team: int              # +1 我方（向 -x 推进）, -1 敌方
    kind: str              # hero / minion / tower / crystal
    alive: bool = True

    def take(self, dmg: float):
        self.hp -= dmg
        if self.hp <= 0:
            self.hp = 0.0
            self.alive = False


class MOBAEnv:
    """一维兵线 MOBA。动作空间 6 个离散动作。"""

    # 动作定义
    # 0 前进  1 后退  2 攻击（打到范围内最近敌人）
    # 3 放技能（范围内最痛的一击）  4 原地等待  5 回城（撤到底部泉水）
    N_ACTIONS = 6
    ACTION_NAMES = ["advance", "retreat", "attack", "skill", "wait", "recall"]

    def __init__(self, seed: int | None = None, opponent: str = "script"):
        self.rng = np.random.RandomState(seed)
        self.opponent = opponent
        self.reset()

    # ---------- 核心接口 ----------
    def reset(self) -> np.ndarray:
        self.t = 0.0
        self.steps = 0
        self.done = False
        self.episode_reward = 0.0

        # 我方在 x=20（靠近自家），敌方在 x=80
        self.hero = Unit(20.0, HERO_MAX_HP, HERO_MAX_HP, +1, "hero")
        self.enemy_hero = Unit(80.0, HERO_MAX_HP, HERO_MAX_HP, -1, "hero")
        # 塔：我方 x=8，敌方 x=92
        self.my_tower = Unit(8.0, TOWER_HP, TOWER_HP, +1, "tower")
        self.enemy_tower = Unit(92.0, TOWER_HP, TOWER_HP, -1, "tower")
        # 水晶
        self.my_crystal = Unit(2.0, CRYSTAL_HP, CRYSTAL_HP, +1, "crystal")
        self.enemy_crystal = Unit(98.0, CRYSTAL_HP, CRYSTAL_HP, -1, "crystal")

        self.minions: list[Unit] = []
        self.next_spawn = 2.0
        self.atk_cd = 0.0
        self.skill_cd = 0.0
        self.e_skill_cd = 0.0     # 敌方技能 CD
        self.e_atk_cd = 0.0
        self.kills = 0
        self.deaths = 0
        self.cs = 0               # 补兵数
        self.towers = 0
        return self.obs()

    def obs(self) -> np.ndarray:
        """状态向量（12 维），全部归一化到合理范围。"""
        h = self.hero
        e = self.enemy_hero
        # 距离最近的敌兵
        my_minions = [m for m in self.minions if m.alive and m.team > 0]
        en_minions = [m for m in self.minions if m.alive and m.team < 0]
        return np.array([
            h.hp / HERO_MAX_HP,
            e.hp / HERO_MAX_HP,
            h.x / LANE_LEN,
            e.x / LANE_LEN,
            (e.x - h.x) / LANE_LEN,
            len(my_minions) / 6.0,
            len(en_minions) / 6.0,
            self.atk_cd / HERO_ATTACK_CD,
            self.skill_cd / SKILL_CD,
            self.enemy_tower.hp / TOWER_HP,
            self.my_tower.hp / TOWER_HP,
            (self.enemy_crystal.x - h.x) / LANE_LEN,
        ], dtype=np.float32)

    def step(self, action: int):
        if self.done:
            return self.obs(), 0.0, True, {}
        dt = 0.1
        self.t += dt
        self.steps += 1
        reward = 0.0

        # ---- 冷却 ----
        self.atk_cd = max(0.0, self.atk_cd - dt)
        self.skill_cd = max(0.0, self.skill_cd - dt)
        self.e_atk_cd = max(0.0, self.e_atk_cd - dt)
        self.e_skill_cd = max(0.0, self.e_skill_cd - dt)

        # ---- 我方动作 ----
        h = self.hero
        if action == 0:      # 前进
            h.x = min(LANE_LEN - 1, h.x + HERO_SPEED * dt)
        elif action == 1:    # 后退
            h.x = max(0.5, h.x - HERO_SPEED * dt)
        elif action == 2:    # 攻击最近敌人
            if self.atk_cd <= 0:
                tgt = self._nearest_enemy(h.x, HERO_ATTACK_RANGE)
                if tgt is not None:
                    before = tgt.hp
                    tgt.take(HERO_ATTACK_DMG)
                    self.atk_cd = HERO_ATTACK_CD
                    if not tgt.alive:
                        reward += self._on_kill(tgt)
        elif action == 3:    # 技能
            if self.skill_cd <= 0:
                tgt = self._nearest_enemy(h.x, SKILL_RANGE)
                if tgt is not None:
                    tgt.take(SKILL_DMG)
                    self.skill_cd = SKILL_CD
                    if not tgt.alive:
                        reward += self._on_kill(tgt)
        elif action == 4:    # 等待
            pass
        elif action == 5:    # 回城
            h.x = 18.0
            h.hp = min(h.max_hp, h.hp + HERO_MAX_HP * 0.25)
            reward -= 0.2

        # ---- 小兵推进与攻击 ----
        self._spawn_minions(dt)
        for m in self.minions:
            if not m.alive:
                continue
            # 我方(team=+1) 向 x 增大推进；敌方(team=-1) 向 x 减小推进
            # 【踩过的 bug】原写法两行叠加互相抵消，小兵原地不动（cs 恒为 0）
            m.x += m.team * MINION_SPEED * dt
            tgt = self._nearest_enemy_of(m)
            if tgt is not None and abs(tgt.x - m.x) < MINION_ATTACK_RANGE:
                # 小兵攻击有节奏
                if self.rng.rand() < 0.25:
                    tgt.take(MINION_ATTACK_DMG)
                    if not tgt.alive:
                        if tgt is self.hero:
                            self.deaths += 1
                            reward -= 3.0
                        elif tgt.kind == "minion":
                            self.cs += 1
                            reward += 0.3

        # ---- 敌方英雄（脚本策略）----
        self._enemy_ai(dt)

        # ---- 防御塔 ----
        for tw, tgt_team in [(self.my_tower, -1), (self.enemy_tower, +1)]:
            if not tw.alive:
                continue
            if tgt_team == +1 and h.alive and abs(h.x - tw.x) < TOWER_RANGE:
                h.take(TOWER_DPS * dt)
            if tgt_team == -1 and self.enemy_hero.alive and \
               abs(self.enemy_hero.x - tw.x) < TOWER_RANGE:
                self.enemy_hero.take(TOWER_DPS * dt)

        # ---- 终结判定 ----
        if not h.alive:
            self.deaths += 1
            reward -= 5.0
            self.done = True
        if not self.enemy_hero.alive:
            self.kills += 1
            reward += 5.0
            self.enemy_hero.alive = True
            self.enemy_hero.hp = HERO_MAX_HP
            self.enemy_hero.x = 80.0
        if not self.enemy_crystal.alive:
            reward += 20.0
            self.win = True
            self.done = True
        if not self.my_crystal.alive:
            reward -= 20.0
            self.win = False
            self.done = True
        if self.steps >= MAX_STEPS:
            self.done = True
            # 时间到按经济/血量打分
            reward += (self.cs * 0.1 + self.kills * 0.5
                       - self.deaths * 1.0)

        self.episode_reward += reward
        info = {"cs": self.cs, "kills": self.kills, "deaths": self.deaths,
                "win": getattr(self, "win", None)}
        return self.obs(), float(reward), self.done, info

    # ---------- 辅助 ----------
    def _on_kill(self, unit: Unit) -> float:
        if unit.kind == "minion":
            self.cs += 1
            return 0.3
        if unit.kind == "tower":
            self.towers += 1
            return 5.0
        if unit.kind == "crystal":
            return 20.0
        return 0.0

    def _nearest_enemy(self, x: float, rng: float):
        cands = []
        for u in self.minions:
            if u.alive and u.team < 0 and abs(u.x - x) <= rng:
                cands.append(u)
        e = self.enemy_hero
        if e.alive and abs(e.x - x) <= rng:
            cands.append(e)
        if self.enemy_tower.alive and abs(self.enemy_tower.x - x) <= rng:
            cands.append(self.enemy_tower)
        if self.enemy_crystal.alive and abs(self.enemy_crystal.x - x) <= rng:
            cands.append(self.enemy_crystal)
        if not cands:
            return None
        return min(cands, key=lambda u: abs(u.x - x))

    def _nearest_enemy_of(self, m: Unit):
        best, bd = None, 1e9
        targets = []
        if m.team > 0:
            targets = [self.enemy_hero, self.enemy_tower] + \
                      [u for u in self.minions if u.alive and u.team < 0]
        else:
            targets = [self.hero, self.my_tower] + \
                      [u for u in self.minions if u.alive and u.team > 0]
        for u in targets:
            if u is None or not u.alive:
                continue
            d = abs(u.x - m.x)
            if d < bd:
                best, bd = u, d
        return best

    def _spawn_minions(self, dt: float):
        if self.t >= self.next_spawn:
            self.next_spawn = self.t + MINION_SPAWN_INTERVAL
            for _ in range(3):
                self.minions.append(
                    Unit(6.0, MINION_HP, MINION_HP, +1, "minion"))
                self.minions.append(
                    Unit(94.0, MINION_HP, MINION_HP, -1, "minion"))
        # 清理死亡
        self.minions = [m for m in self.minions if m.alive]

    def _enemy_ai(self, dt: float):
        """敌方脚本策略：血少撤退，血多进攻，能攻击就攻击。"""
        e = self.enemy_hero
        if not e.alive:
            return
        h = self.hero
        d = abs(e.x - h.x)
        hp_ratio = e.hp / e.max_hp
        my_hp_ratio = h.hp / h.max_hp

        # 血少或对面血多 → 撤
        if hp_ratio < 0.3 or (hp_ratio < 0.5 and my_hp_ratio > 0.7):
            e.x = min(LANE_LEN - 1, e.x + HERO_SPEED * dt)
        elif d > HERO_ATTACK_RANGE:
            e.x -= HERO_SPEED * dt * 0.9
        else:
            if self.e_atk_cd <= 0:
                h.take(HERO_ATTACK_DMG)
                self.e_atk_cd = HERO_ATTACK_CD
            if self.e_skill_cd <= 0 and d < SKILL_RANGE and self.rng.rand() < 0.05:
                h.take(SKILL_DMG)
                self.e_skill_cd = SKILL_CD


if __name__ == "__main__":
    # 自检：随机策略跑几局，确认环境能跑通
    env = MOBAEnv(seed=0)
    for ep in range(3):
        s = env.reset()
        total = 0.0
        while True:
            a = np.random.randint(env.N_ACTIONS)
            s, r, done, info = env.step(a)
            total += r
            if done:
                break
        print(f"随机策略 ep{ep}: reward={total:7.2f} cs={info['cs']} "
              f"kills={info['kills']} deaths={info['deaths']} win={info['win']}")
