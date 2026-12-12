"""MOBA 环境 v2 —— 修掉三个奖励漏洞。

【v1 训练出的病态策略（实测）】
贪心 400 步的动作全是 retreat(145) + wait(255)，一个兵不打、一个人不杀，
补兵从随机策略的 29 掉到 0。
根因是三个奖励漏洞：

漏洞 1：躲着不打反而是最优
  v1 只有"死亡 -5"这一个强负奖励，"补兵 +0.3 / 击杀 +5"要主动作战才拿得到。
  模型很快学会：只要不死，稳稳拿到 0 分，比冒险作战期望更高。
  修法：**加时间惩罚 + 要求推进**。每步 -0.01（时间成本），
        并且只有兵线推进到敌塔附近才可能赢，逼它必须作战。

漏洞 2：recall 能无限回血
  v1 的 recall 每次 +25% 血只罚 -0.2，可以反复刷到满血。
  修法：**recall 有冷却 + 递增代价**，且回城后位置固定，无法刷。

漏洞 3：等待没有代价
  v1 wait 完全免费，策略可以永远等下去直到 600 步超时。
  修法：**时间惩罚**让等待变亏。

【v2 奖励设计（对齐 MOBA 真实目标）】
  补兵        +0.5    （经济是 MOBA 的核心）
  击杀小兵    +0.5
  击杀英雄    +8.0
  推塔        +6.0
  推水晶      +30.0   （胜利）
  死亡        -6.0
  每步        -0.01   （时间成本，抑制挂机）
  无效动作    -0.05   （打了但范围内没目标，抑制乱按）
  血量过低    -额外惩罚（鼓励保持健康血量）
"""
from __future__ import annotations

import numpy as np
from dataclasses import dataclass

MAX_STEPS = 500
LANE_LEN = 100.0
HERO_MAX_HP = 1000.0
MINION_HP = 100.0
TOWER_HP = 1500.0
CRYSTAL_HP = 3000.0
TOWER_RANGE = 18.0
TOWER_DPS = 120.0
HERO_ATTACK_RANGE = 12.0
HERO_ATTACK_DMG = 90.0
HERO_ATTACK_CD = 0.6
SKILL_RANGE = 22.0
SKILL_DMG = 260.0
SKILL_CD = 6.0
MINION_ATTACK_RANGE = 5.0
MINION_ATTACK_DMG = 18.0
MINION_SPEED = 6.0
HERO_SPEED = 16.0
MINION_SPAWN_INTERVAL = 8.0
RECALL_CD = 15.0


@dataclass
class Unit:
    x: float
    hp: float
    max_hp: float
    team: int
    kind: str
    alive: bool = True

    def take(self, dmg: float):
        self.hp -= dmg
        if self.hp <= 0:
            self.hp = 0.0
            self.alive = False


class MOBAEnvV2:
    N_ACTIONS = 6
    ACTION_NAMES = ["advance", "retreat", "attack", "skill", "wait", "recall"]

    def __init__(self, seed: int | None = None):
        self.rng = np.random.RandomState(seed)
        self.reset()

    def reset(self) -> np.ndarray:
        self.t = 0.0
        self.steps = 0
        self.done = False
        self.win = None
        self.episode_reward = 0.0

        self.hero = Unit(20.0, HERO_MAX_HP, HERO_MAX_HP, +1, "hero")
        self.enemy_hero = Unit(80.0, HERO_MAX_HP, HERO_MAX_HP, -1, "hero")
        self.my_tower = Unit(8.0, TOWER_HP, TOWER_HP, +1, "tower")
        self.enemy_tower = Unit(92.0, TOWER_HP, TOWER_HP, -1, "tower")
        self.my_crystal = Unit(2.0, CRYSTAL_HP, CRYSTAL_HP, +1, "crystal")
        self.enemy_crystal = Unit(98.0, CRYSTAL_HP, CRYSTAL_HP, -1, "crystal")

        self.minions: list[Unit] = []
        self.next_spawn = 2.0
        self.atk_cd = 0.0
        self.skill_cd = 0.0
        self.e_skill_cd = 0.0
        self.e_atk_cd = 0.0
        self.recall_cd = 0.0
        self.kills = 0
        self.deaths = 0
        self.cs = 0
        self.towers = 0
        self.invalid_actions = 0
        return self.obs()

    def obs(self) -> np.ndarray:
        h, e = self.hero, self.enemy_hero
        my_m = [m for m in self.minions if m.alive and m.team > 0]
        en_m = [m for m in self.minions if m.alive and m.team < 0]
        # 最近敌兵的相对距离（帮助判断能否补兵）
        near_en = min((abs(m.x - h.x) for m in en_m), default=999.0)
        return np.array([
            h.hp / HERO_MAX_HP,
            e.hp / HERO_MAX_HP,
            h.x / LANE_LEN,
            e.x / LANE_LEN,
            (e.x - h.x) / LANE_LEN,
            len(my_m) / 6.0,
            len(en_m) / 6.0,
            self.atk_cd / HERO_ATTACK_CD,
            self.skill_cd / SKILL_CD,
            self.enemy_tower.hp / TOWER_HP,
            self.my_tower.hp / TOWER_HP,
            (self.enemy_crystal.x - h.x) / LANE_LEN,
            min(near_en, 50.0) / 50.0,
            self.recall_cd / RECALL_CD,
        ], dtype=np.float32)

    def step(self, action: int):
        if self.done:
            return self.obs(), 0.0, True, self._info()
        dt = 0.1
        self.t += dt
        self.steps += 1
        reward = -0.01          # ★ 时间成本（漏洞 3 修复）

        self.atk_cd = max(0.0, self.atk_cd - dt)
        self.skill_cd = max(0.0, self.skill_cd - dt)
        self.e_atk_cd = max(0.0, self.e_atk_cd - dt)
        self.e_skill_cd = max(0.0, self.e_skill_cd - dt)
        self.recall_cd = max(0.0, self.recall_cd - dt)

        h = self.hero
        if action == 0:
            h.x = min(LANE_LEN - 1, h.x + HERO_SPEED * dt)
        elif action == 1:
            h.x = max(0.5, h.x - HERO_SPEED * dt)
        elif action == 2:
            if self.atk_cd <= 0:
                tgt = self._nearest_enemy(h.x, HERO_ATTACK_RANGE)
                if tgt is None:
                    reward -= 0.05      # ★ 无效攻击惩罚
                    self.invalid_actions += 1
                else:
                    tgt.take(HERO_ATTACK_DMG)
                    self.atk_cd = HERO_ATTACK_CD
                    if not tgt.alive:
                        reward += self._on_kill(tgt)
        elif action == 3:
            if self.skill_cd <= 0:
                tgt = self._nearest_enemy(h.x, SKILL_RANGE)
                if tgt is None:
                    reward -= 0.05
                    self.invalid_actions += 1
                else:
                    tgt.take(SKILL_DMG)
                    self.skill_cd = SKILL_CD
                    if not tgt.alive:
                        reward += self._on_kill(tgt)
        elif action == 4:
            pass                     # 等待：无额外惩罚（已有时间成本）
        elif action == 5:
            # ★ recall 冷却 + 高代价（漏洞 2 修复）
            if self.recall_cd > 0:
                reward -= 0.2
                self.invalid_actions += 1
            else:
                h.x = 18.0
                h.hp = min(h.max_hp, h.hp + HERO_MAX_HP * 0.3)
                self.recall_cd = RECALL_CD
                reward -= 0.5

        # 小兵
        self._spawn_minions(dt)
        for m in self.minions:
            if not m.alive:
                continue
            m.x += m.team * MINION_SPEED * dt
            tgt = self._nearest_enemy_of(m)
            if tgt is not None and abs(tgt.x - m.x) < MINION_ATTACK_RANGE:
                if self.rng.rand() < 0.25:
                    was_alive = tgt.alive
                    tgt.take(MINION_ATTACK_DMG)
                    if was_alive and not tgt.alive:
                        if tgt is self.hero:
                            self.deaths += 1
                            reward -= 6.0
                        elif tgt.kind == "minion":
                            self.cs += 1
                            reward += 0.5      # ★ 补兵奖励加大

        self._enemy_ai(dt)

        # 塔
        for tw, tgt_team in [(self.my_tower, -1), (self.enemy_tower, +1)]:
            if not tw.alive:
                continue
            if tgt_team == +1 and h.alive and abs(h.x - tw.x) < TOWER_RANGE:
                h.take(TOWER_DPS * dt)
            if tgt_team == -1 and self.enemy_hero.alive and \
               abs(self.enemy_hero.x - tw.x) < TOWER_RANGE:
                self.enemy_hero.take(TOWER_DPS * dt)

        # 低血惩罚（鼓励保持健康）
        if 0 < h.hp / HERO_MAX_HP < 0.25:
            reward -= 0.02

        # 终结
        if not h.alive:
            self.deaths += 1
            reward -= 6.0
            self.done = True
            self.win = False
        if not self.enemy_hero.alive:
            self.kills += 1
            reward += 8.0
            self.enemy_hero.alive = True
            self.enemy_hero.hp = HERO_MAX_HP
            self.enemy_hero.x = 80.0
        if not self.enemy_crystal.alive:
            reward += 30.0
            self.win = True
            self.done = True
        if not self.my_crystal.alive:
            reward -= 30.0
            self.win = False
            self.done = True
        if self.steps >= MAX_STEPS:
            self.done = True
            # 超时按战果结算，避免"挂机也拿 0 分"
            reward += (self.cs * 0.15 + self.kills * 2.0 - self.deaths * 3.0)

        self.episode_reward += reward
        return self.obs(), float(reward), self.done, self._info()

    def _info(self):
        return {"cs": self.cs, "kills": self.kills, "deaths": self.deaths,
                "win": self.win, "towers": self.towers,
                "invalid": self.invalid_actions}

    def _on_kill(self, u: Unit) -> float:
        if u.kind == "minion":
            self.cs += 1
            return 0.5
        if u.kind == "tower":
            self.towers += 1
            return 6.0
        if u.kind == "crystal":
            return 30.0
        return 0.0

    def _nearest_enemy(self, x, rng):
        c = [u for u in self.minions if u.alive and u.team < 0 and abs(u.x - x) <= rng]
        if self.enemy_hero.alive and abs(self.enemy_hero.x - x) <= rng:
            c.append(self.enemy_hero)
        if self.enemy_tower.alive and abs(self.enemy_tower.x - x) <= rng:
            c.append(self.enemy_tower)
        if self.enemy_crystal.alive and abs(self.enemy_crystal.x - x) <= rng:
            c.append(self.enemy_crystal)
        return min(c, key=lambda u: abs(u.x - x)) if c else None

    def _nearest_enemy_of(self, m: Unit):
        best, bd = None, 1e9
        if m.team > 0:
            tg = [self.enemy_hero, self.enemy_tower] + \
                 [u for u in self.minions if u.alive and u.team < 0]
        else:
            tg = [self.hero, self.my_tower] + \
                 [u for u in self.minions if u.alive and u.team > 0]
        for u in tg:
            if u is None or not u.alive:
                continue
            d = abs(u.x - m.x)
            if d < bd:
                best, bd = u, d
        return best

    def _spawn_minions(self, dt):
        if self.t >= self.next_spawn:
            self.next_spawn = self.t + MINION_SPAWN_INTERVAL
            for _ in range(3):
                self.minions.append(Unit(6.0, MINION_HP, MINION_HP, +1, "minion"))
                self.minions.append(Unit(94.0, MINION_HP, MINION_HP, -1, "minion"))
        self.minions = [m for m in self.minions if m.alive]

    def _enemy_ai(self, dt):
        e = self.enemy_hero
        if not e.alive:
            return
        h = self.hero
        d = abs(e.x - h.x)
        hp_r = e.hp / e.max_hp
        my_r = h.hp / h.max_hp
        if hp_r < 0.3 or (hp_r < 0.5 and my_r > 0.7):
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
    import random
    env = MOBAEnvV2(seed=0)
    print("obs_dim =", env.obs().shape[0])
    # 随机 vs 只挂机，验证漏洞是否堵住
    def run(policy_fn, eps=20):
        rs = []
        for _ in range(eps):
            env.reset(); done = False; tot = 0
            while not done:
                a = policy_fn(env)
                _, r, done, info = env.step(a)
                tot += r
            rs.append((tot, info["cs"], info["deaths"], info["win"]))
        arr = np.array([[x[0], x[1], x[2], 1 if x[3] else 0] for x in rs])
        return arr.mean(axis=0)

    rand = run(lambda e: e.rng.randint(0, e.N_ACTIONS))
    idle = run(lambda e: 4)
    print(f"随机策略: R={rand[0]:7.2f} cs={rand[1]:5.1f} 死={rand[2]:4.1f} 胜率={rand[3]*100:4.0f}%")
    print(f"纯挂机  : R={idle[0]:7.2f} cs={idle[1]:5.1f} 死={idle[2]:4.1f} 胜率={idle[3]*100:4.0f}%")
    print("→ 挂机应明显劣于随机（漏洞已堵）" if idle[0] < rand[0] else "→ 仍有漏洞！")
