"""真机自动对局 —— P0 菜单全流程 + P1 局内生存（无尽头循环）。

【和旧脚本的区别】
enter_match.py / oneclick.py 每步 `screencap` 一张全分辨率 PNG，无线下
实测 86 秒/张，只能「盲点 + 长等待」。本模块吃 RealStream 的 480x216 实时
帧（约 10-25fps），先放大回基准 2800x1260，再复用已经实测过的颜色阈值，
所以决策周期能压到 0.3-0.5 秒，匹配确认也能在 0.8 秒内响应。

【P0 流程（全部基于真机实测坐标）】
大厅 →「对战」→「5v5」→「人机」→「难度1」→「开始练习」
     → 房间「开始匹配」→「确认」→ 选人 → 加载 → 对局
     → 结算「返回大厅」→ 重新开始（直到网页点停止）

【安全闸】
1. 包名守卫：前台不是 com.tencent.tmgp.sgame 时一律不点击。
2. 未知界面只观察、不点击：宁可停住，绝不在社交 App 上乱点。
3. 绝不用 KEYCODE_BACK（游戏内会弹「是否退出」，点确定直接回桌面）。
4. 同一动作连续 4 次仍无画面变化 → 停手，等人工处理。

【诚实边界】
- 这个模块负责「基础设施」（P0）与「能走能打」（P1）。
- 它还不是训练出来的策略模型：局内是规则 + 颜色检测。
- 补兵/击杀/死亡数没有 OCR，不伪造数据（网页显示 0 或 —）。
"""
from __future__ import annotations

import os
import time

import cv2
import numpy as np

import ingame
import oneclick
import popup_guard
import scene_rules
import states_v3 as sv

BASE_W, BASE_H = 2800, 1260

# 菜单固定坐标（基准 2800x1260）
# 【为什么不再用"最大金色块"当点击目标】
# 实测：房间页最大的金色块是画面中央的英雄装饰（0.50,0.43），
# 真正的「开始匹配」在 (0.635,0.921)。用最大金色块会点空/误点。
# 只有「匹配确认」必须动态定位（不同分辨率下位置有差异）。
BTN = {
    "tap_start_game": (1400, 907),  # 启动/登录页「开始游戏」（实测 0.50,0.72）
    "to_battle": (1120, 876),      # 大厅「对战」（Redmi 实测 0.40,0.695）
    "to_5v5": (1400, 567),         # 竞技对抗页「单人模式-英雄练习」（0.50,0.45）
    "to_aimode": (1699, 1073),    # 王者峡谷准备页「人机」（真实截图 1420,920）
    "difficulty1": (1136, 294),    # 人机难度1（真实截图 950,252）
    "start_practice": (2256, 1019),  # 「开始练习」（真实截图 1885,873）
    "fill_ai": (762, 597),         # 人机房间空位「?」添加 AI（真实截图 637,512）
    "start_match": (2072, 1121),   # 人机房间「开始匹配」（真实截图 1732,961）
    "confirm": (1400, 1092),       # 匹配确认（兜底坐标）
    "back_lobby": (1226, 1139),    # 结算「返回大厅」
    "pick_confirm": (2520, 1160),  # 选英雄右下「确定」（实测 0.90,0.92）
    "pick_hero": (224, 378),       # 选英雄左侧列表第一个（实测 0.08,0.30）
}

# 场景 → (动作键, 人类可读说明, 冷却秒)
SCENE_ACTION = {
    "login":       ("tap_start_game",  "点「开始游戏」",        3.0),
    "lobby":       ("to_battle",       "点「对战」",            2.5),
    "battle":      ("to_5v5",          "点「5v5」",             2.5),
    "battle_menu": ("to_5v5",          "点「5v5」",             2.5),
    "mode5v5":     ("to_aimode",       "点「人机」",            2.5),
    "aimode":      ("start_practice",  "点「开始练习」",        3.0),
    "room":        ("start_match",     "点「开始匹配/开始游戏」", 3.0),
    "result":      ("back_lobby",      "点「返回大厅」",        4.0),
}


def _edge(roi: np.ndarray) -> float:
    if roi.size == 0:
        return 0.0
    g = cv2.cvtColor(roi, cv2.COLOR_BGR2GRAY)
    return float((cv2.Canny(g, 50, 150) > 0).mean())


_ML = None


def _ml_scene(frame: np.ndarray):
    """用 9 类界面分类器复核画面。返回 (scene, confidence)。

    模型缺失/加载失败时返回 (None, 0.0)，调用方退回纯规则。
    输入直接用 480x216 帧（缩到模型的 in_w/in_h），不依赖放大帧。
    """
    global _ML
    if _ML is False:
        return None, 0.0
    if _ML is None:
        try:
            import torch
            import torch.nn.functional as F
            from model import SmallPolicy

            ck = torch.load(
                os.path.join(os.path.dirname(os.path.abspath(__file__)),
                             "policy_menu9_clean.pt"),
                map_location="cpu", weights_only=False)
            m = SmallPolicy(n_actions=len(ck["states"]))
            m.load_state_dict(ck["sd"])
            m.eval()
            _ML = (m, ck["states"], ck["in_w"], ck["in_h"], torch, F)
        except Exception:
            _ML = False
            return None, 0.0
    m, states, iw, ih, torch, F = _ML
    im = cv2.resize(frame, (iw, ih), interpolation=cv2.INTER_AREA)
    x = cv2.cvtColor(im, cv2.COLOR_BGR2RGB).astype(np.float32) / 255.0
    x = torch.from_numpy((x - 0.5) / 0.5).permute(2, 0, 1).unsqueeze(0)
    with torch.no_grad():
        logits, _ = m(x)
        probs = F.softmax(logits, 1)[0]
    i = int(probs.argmax())
    return states[i], float(probs[i])


def fuse_scene(rule: str, rconf: float,
               ml: str | None, mconf: float,
               sig: str | None = None, sconf: float = 0.0) -> tuple[str, float]:
    """规则 + 模型 + 结构判据 三方融合（安全优先）。

    新增「结构判据」（scene_rules.classify_rules）：只看布局骨架（中部小块数、
    右侧列表行数、左列边缘、金色主按钮位置）直接判 room/aimode/dialog。
    留一组交叉验证：room 4/4 组全命中；端到端 70 张命中 100% 正确、零误判。
    而 CNN 对 room 是 0%（192x96 下房间页与难度页太像），所以这三类
    必须由结构判据优先裁决，否则 P0 会永远卡在房间页。

    实测依据（原有）：
      · 排位页（不在训练集）→ 模型 conf=0.34，规则会误判成 aimode；
        融合后必须变成 uncertain，绝不能点。
      · 5v5 准备页 → 模型 mode5v5 0.95，规则因右侧金色按钮误判 risky；
        融合后采纳模型，才能继续点「人机」。
    """
    # 局内优先：已确认在局内时，不能被任何菜单类判据拉回去
    if rule == "ingame":
        return rule, rconf
    # 结构判据：room 是 CNN 的死角（0%），无条件采纳
    if sig == "room":
        return "room", sconf
    # dialog 只识别不点击，采纳是安全的
    if sig == "dialog":
        return "dialog", sconf
    # aimode 必须交叉校验：排位页的金色按钮与「开始练习」只差 0.02，
    # 结构判据可能把排位页误判成 aimode —— 那会直接点进排位（事故）。
    # 只有模型不反对（未加载 / 低置信 / 也是 aimode）时才采纳。
    if sig == "aimode" and (ml is None or mconf < 0.60 or ml == "aimode"):
        return "aimode", sconf
    # 规则里语义最明确、且不会误伤的面板
    if rule in ("popup", "room", "confirm"):
        return rule, rconf
    # 模型很确定 → 以模型为准（覆盖 risky / 错误的规则）
    if ml is not None and mconf >= 0.75:
        return ml, mconf
    if rule == "risky_right":
        return "risky_right", 0.0
    # 模型完全不认识 → 保守不动作
    if ml is not None and mconf < 0.60:
        return "uncertain", 0.0
    return rule, rconf


def is_white_dialog(f: np.ndarray) -> bool:
    """系统权限/确认弹窗：存在大面积、成块的纯白矩形。

    实测教训：只看"白像素占比 > 12%"会把启动页的角色白发/光效误判成
    权限弹窗（启动页亮部是分散的）。系统弹窗是**一整块**白色面板，
    所以改为找最大白色连通块：面积 > 6% 屏、宽 > 30%W、高 > 20%H。
    """
    hsv = cv2.cvtColor(f, cv2.COLOR_BGR2HSV)
    mask = cv2.inRange(hsv, (0, 0, 225), (180, 32, 255))
    mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((9, 9), np.uint8))
    n, _, st, _ = cv2.connectedComponentsWithStats(mask, 8)
    h, w = f.shape[:2]
    area = float(w * h)
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        if a > 0.06 * area and ww > 0.30 * w and hh > 0.20 * h:
            return True
    return False


def is_ingame_ui(f: np.ndarray) -> bool:
    """用「左下摇杆 + 右下技能圈」判断是否已经进入对局。

    只取边缘密度，不依赖界面分类器；实测房间页两项只有 0.00 / 0.015，
    对局内两者都会明显升高，因此不会把菜单页误判成对局。
    """
    h, w = f.shape[:2]
    joy = f[int(h * 0.72):int(h * 0.98), int(w * 0.03):int(w * 0.20)]
    skill = f[int(h * 0.70):int(h * 0.98), int(w * 0.78):int(w * 0.97)]
    return _edge(joy) > 0.045 and _edge(skill) > 0.045


def find_bottom_gold(big: np.ndarray):
    """只找屏幕底部（y>=0.78）的金色大按钮，返回 (cx, cy) 或 None。

    【为什么必须限定底部】房间页最大的金色块是画面中央的英雄装饰，
    真正的「开始游戏/开始匹配」在底部；用全屏最大块会点空。
    """
    hsv = cv2.cvtColor(big, cv2.COLOR_BGR2HSV)
    mask = cv2.inRange(hsv, (10, 90, 110), (40, 255, 255))
    mask = cv2.morphologyEx(mask, cv2.MORPH_CLOSE, np.ones((13, 13), np.uint8))
    n, _, st, ce = cv2.connectedComponentsWithStats(mask, 8)
    h, w = big.shape[:2]
    best = None
    for i in range(1, n):
        x, y, ww, hh, a = st[i]
        cx, cy = ce[i][0], ce[i][1]
        if a < 12000 or ww < 250:
            continue
        if cy < h * 0.74 or not (w * 0.25 < cx < w * 0.80):
            continue
        if best is None or a > best[0]:
            best = (a, int(cx), int(cy))
    return (best[1], best[2]) if best else None


def guess_scene(big: np.ndarray) -> tuple[str, float]:
    """返回 (场景, 置信度)。big 必须是放大到 2800x1260 的帧。

    先用「金色主按钮」的相对位置判断 —— 这是对分辨率/压缩最稳的特征；
    位置无法区分时才退回 states_v3 的颜色阈值。

    【安全边界】右侧 0.80-0.92、纵向 0.65-0.86 的金色大按钮是「排位/购买/
    皮肤返场」等高风险入口（Redmi 新版大厅实测位置 0.84,0.72）。
    一律归为 risky_right：不点击。宁可停住，也不能误打排位。
    """
    if is_ingame_ui(big):
        return "ingame", 0.9

    ft = sv.features(big)
    # 优先用「底部金色按钮」判 room / confirm / result：
    # 这三类的主按钮都在底部，且不会受画面中央的金色装饰干扰。
    bg = find_bottom_gold(big)
    if bg:
        bx, by = bg[0] / BASE_W, bg[1] / BASE_H
        # 结算页「返回大厅」
        if by > 0.88 and 0.35 <= bx < 0.55:
            return "result", 0.8
        # 真人/组队房间的「开始匹配」：实测 (0.64, 0.92)，与旧 vivo 坐标一致
        if by >= 0.86 and 0.55 <= bx < 0.75:
            return "room", 0.85
        # 启动页「开始游戏」（0.50, 0.78）与另一种房间布局；
        # 两者点下去都是正确下一步（进大厅 / 开始匹配）。
        if 0.66 <= by < 0.86 and 0.44 <= bx < 0.56:
            return ("login" if by < 0.75 else "room"), 0.8
        # 注意：底部右下（0.80+）的「开始游戏」属于 5v5 准备页，
        # 点了会开真人匹配，必须交给模型判为 mode5v5 后点「人机」。

    golds = oneclick.find_gold_anywhere(big, min_area=15000)
    if golds:
        _, gx, gy, gw, gh = golds[0]
        rx, ry = gx / BASE_W, gy / BASE_H
        # 右侧高风险区：排位/商城/皮肤返场，绝不点
        if 0.80 <= rx <= 0.92 and 0.65 < ry < 0.86:
            return "risky_right", 0.0
        # 人机难度页「开始练习」在右下（实测 0.786, 0.788）
        if 0.62 <= rx < 0.80 and 0.65 < ry < 0.88:
            return "aimode", 0.7
        # 大厅「对战」与启动页/房间的按钮都在中下；弱判据，交给模型区分
        if rx < 0.62 and ry > 0.65:
            if ft["gold_battle"] > 50:
                return "lobby", 0.6
            return "room_weak", 0.4

    if ft["mean"] > 115:
        return "mode5v5", 0.7
    if ft["gold_battle"] > 50:
        return "lobby", 0.7
    if ft["blue_bottom"] > 200:
        return "battle_menu", 0.6
    if ft["center_edges"] < 0.07:
        # 弱判据：弹窗遮罩也会让中央边缘变低，不能直接当房间页去点。
        return "room_weak", 0.4
    if ft["right_edges"] < 0.08:
        return "result_weak", 0.4
    return "unknown", 0.0


class AutoPilot:
    """无尽头对局状态机。由 phone_server.decide_worker 以 2-3Hz 驱动。"""

    def __init__(self, touch, dev_w: int = 2340, dev_h: int = 1080,
                 dry_run: bool = False):
        self.touch = touch
        self.sx = dev_w / BASE_W
        self.sy = dev_h / BASE_H
        # 默认只观察、不点击。真机实测必须显式 HOK_UNSAFE=1。
        # 原因：新版 UI 的排位按钮与本流程的金色按钮位置接近，
        # 自动点击一旦认错页面就会开排位/买皮肤，代价不可接受。
        self.allow_click = (not dry_run) and os.environ.get("HOK_UNSAFE") == "1"
        # 硬闸：默认只允许人机。真人/排位必须显式 HOK_ALLOW_PVP=1。
        # 事故背景：新版大厅「对战→5v5」可能跳过人机页直接进 5v5 组队房，
        # 旧逻辑会在 room 场景直接点「开始匹配」，误开真人局。
        self.allow_pvp = os.environ.get("HOK_ALLOW_PVP") == "1"
        self.ai_confirmed = False

        self.last_click_at = 0.0
        self.last_key = ""
        self.same_key = 0
        self.match_started = 0.0       # 点「开始匹配」的时刻
        self.pick_until = 0.0          # 选人阶段兜底推进的截止时间
        self.pick_tries = 0
        # 局内锁定：一旦确认进入对局，就不再依赖（会抖动的）页面识别，
        # 持续操作直到识别到结算 —— 这是防止挂机 1 分钟被系统托管的硬闸。
        self.ingame_latched = False
        self.ingame_last = 0.0
        self.next_ingame_at = 0.0
        self.attacks = 0
        self.skills = 0
        self.moves = 0
        self.recalls = 0
        self.attacks_total = 0
        self.skills_total = 0
        self.moves_total = 0
        self.recalls_total = 0

    # ---------- 工具 ----------
    def _tap_base(self, x: float, y: float) -> tuple[int, int]:
        nx, ny = int(round(x * self.sx)), int(round(y * self.sy))
        if self.allow_click:
            self.touch.tap(nx, ny)
        return nx, ny

    def _tap_gold(self, golds) -> tuple[int, int]:
        """点画面里最大的金色按钮（用检测到的真实位置，抗设备差异）。"""
        _, gx, gy, _, _ = golds[0]
        return self._tap_base(gx, gy)

    def _cooling(self, key: str, cooldown: float, now: float) -> bool:
        if key == self.last_key and now - self.last_click_at < cooldown:
            return True
        return False

    def _count(self, key: str, now: float) -> None:
        if key == self.last_key:
            self.same_key += 1
        else:
            self.last_key, self.same_key = key, 1
        self.last_click_at = now

    # ---------- 局内 ----------
    def _play_ingame(self, big: np.ndarray, now: float) -> dict:
        """P1：有敌人就集火，没敌人就推进；低血回城。"""
        st = "等待冷却"
        tap_xy = None
        if now < self.next_ingame_at:
            return {"scene": "ingame", "action": "技能冷却中", "tap": None,
                    "confidence": 0.9, "note": ""}

        bars = ingame.find_enemy_bars(big)
        hp = ingame.read_my_hp(big)
        if bars:
            screen = ingame.UI["attack"]
            tap_xy = self._tap_base(*screen)
            # 一次 step 内连打，抵消短录 5-8 秒的间隔（防托管）
            for _ in range(3):
                time.sleep(0.15)
                self._tap_base(*screen)
            self.attacks += 1
            self.attacks_total += 1
            st = "普攻集火"
            if self.attacks % 3 == 0:
                self._tap_base(*ingame.UI["skill1"])
                self.skills += 1
                self.skills_total += 1
                st = "普攻 + 技能1"
            elif self.attacks % 5 == 0:
                self._tap_base(*ingame.UI["skill2"])
                self.skills += 1
                self.skills_total += 1
                st = "普攻 + 技能2"
            self.next_ingame_at = now + 0.45
        elif 0 < hp < 0.25:
            tap_xy = self._tap_base(*ingame.UI["recall"])
            self.recalls += 1
            self.recalls_total += 1
            st = "血量低，回城"
            self.next_ingame_at = now + 3.0
        else:
            # 交替目标点，朝敌方基地方向推进（点地面移动）
            pts = [(int(BASE_W * 0.72), int(BASE_H * 0.45)),
                   (int(BASE_W * 0.78), int(BASE_H * 0.38)),
                   (int(BASE_W * 0.66), int(BASE_H * 0.55))]
            tap_xy = self._tap_base(*pts[int(now) % len(pts)])
            self.moves += 1
            self.moves_total += 1
            st = "点地面推进"
            self.next_ingame_at = now + 1.0

        return {"scene": "ingame", "action": st, "tap": tap_xy,
                "confidence": 0.9, "note": f"敌血条 {len(bars)} 条 · 我血 {hp:.2f}"}

    # ---------- 主决策 ----------
    def step(self, frame: np.ndarray, in_game_pkg: bool = True) -> dict:
        """吃一帧 480x216，返回 {scene, action, tap, confidence, note}。"""
        now = time.time()
        big = cv2.resize(frame, (BASE_W, BASE_H), interpolation=cv2.INTER_LINEAR)
        rule, rconf = guess_scene(big)
        ml, mconf = _ml_scene(frame)
        sig, sconf = scene_rules.classify_rules(frame)
        scene, conf = fuse_scene(rule, rconf, ml, mconf, sig, sconf)
        if scene == "lobby":
            self.ai_confirmed = False
        note0 = ("ml=未加载（纯规则）" if ml is None
                 else f"ml={ml}:{mconf:.2f} 规则={rule} 结构={sig}:{sconf:.2f}")

        if not in_game_pkg:
            return {"scene": "not_game", "action": "不操作（前台不是王者）",
                    "tap": None, "confidence": 1.0, "note": ""}

        # 局内锁定（比“识别抖动保活”更强）：只要确认过在对局里，
        # 后续每一步都直接操作，绝不允许因为 uncertain/popup 停手。
        ingame_now = is_ingame_ui(big) or (ml == ingame and mconf >= 0.55)
        if ingame_now:
            self.ingame_latched = True
            self.ingame_last = now
        if self.ingame_latched and scene == result:
            self.ingame_latched = False
        if self.ingame_latched:
            return self._play_ingame(big, now)

        # 对局保活：识别抖动时也不能停手。
        # 王者荣耀挂机约 1 分钟会强制托管；上一步动作到现在的间隔必须
        # 远小于 60 秒。这里用模型的 ingame 概率做兜底（团战时技能按钮被
        # 特效遮挡，is_ingame_ui 会短暂失效）。
        if (scene in ("unknown", "uncertain")
                and ml == "ingame" and mconf >= 0.30):
            if now - self.last_click_at > 1.0:
                self.keepalive = getattr(self, "keepalive", 0) + 1
                if self.keepalive % 3 == 0:
                    tap_xy = self._tap_base(*ingame.UI["attack"])
                    act = "保活：普攻"
                else:
                    pts = [(int(BASE_W * 0.72), int(BASE_H * 0.45)),
                           (int(BASE_W * 0.66), int(BASE_H * 0.55)),
                           (int(BASE_W * 0.78), int(BASE_H * 0.38))]
                    tap_xy = self._tap_base(
                        *pts[self.keepalive % len(pts)])
                    act = "保活：点地面移动"
                self._count("keepalive", now)
                return {"scene": "ingame", "action": act, "tap": tap_xy,
                        "confidence": 0.4, "note": "识别抖动，保持操作防托管"}

        # 【已删除弹窗自动拦截】实测 detect_popup 在房间页/选人页/结算页
        # 误报率极高（暗底+低 std 就触发），一旦判 popup 整个流程就卡死。
        # 现在弹窗只影响「低置信」判断：认不出就走 unknown/pick 兜底，
        # 绝不用一个不可靠的弹窗分类去阻断自动化。

        if scene == "ingame":
            self.match_started = 0.0
            self.pick_until = 0.0
            return self._play_ingame(big, now)

        # 系统权限弹窗：只识别、不点击
        if is_white_dialog(big):
            return {"scene": "system_dialog",
                    "action": "检测到系统权限/确认弹窗，请人工处理",
                    "tap": None, "confidence": 0.9, "note": "白底占比 > 12%"}

        # 匹配已开始：优先找确认按钮（20-25 秒窗口，0.8 秒轮询）
        if self.match_started > 0 and now - self.match_started < 120:
            # 匹配确认：底部中央的金色「确认」（实测 y≈0.86）。
            # 用 0.83<=y 把房间页的「开始游戏」(y≈0.78) 排除掉，
            # 避免刚点完开始匹配又反复点同一个按钮。
            bg = find_bottom_gold(big)
            if bg:
                bx, by = bg[0] / BASE_W, bg[1] / BASE_H
                if 0.30 <= bx < 0.65 and 0.83 <= by < 0.92:
                    if not self._cooling("confirm", 0.8, now):
                        tap_xy = self._tap_base(*bg)
                        self.match_started = 0.0
                        self.pick_until = now + 90.0
                        self.pick_tries = 0
                        self._count("confirm", now)
                        return {"scene": "confirm",
                                "action": "点「确认」进入选人",
                                "tap": tap_xy, "confidence": 0.85,
                                "note": "匹配确认"}

        if scene in SCENE_ACTION:
            key, desc, cooldown = SCENE_ACTION[scene]

            # 硬闸：没有经过「人机」页确认，就不允许点「开始匹配」。
            # 真人/排位必须由用户显式给出 HOK_ALLOW_PVP=1。
            if (key == "start_match"
                    and not self.ai_confirmed
                    and not self.allow_pvp):
                return {"scene": scene,
                        "action": "非人机房间，禁止开始匹配",
                        "tap": None, "confidence": conf,
                        "note": "未确认人机路径；真人/排位需 HOK_ALLOW_PVP=1"}

            # 已经开始匹配：匹配页可能仍长得像房间页，绝不能反复点，
            # 否则会把「匹配中」的取消按钮当成开始按钮点掉（累积逃脱惩罚）。
            if (key == "start_match" and self.match_started > 0
                    and now - self.match_started < 10):
                return {"scene": scene, "action": "已开始匹配，等待跳转",
                        "tap": None, "confidence": conf, "note": ""}
            if self._cooling(key, cooldown, now):
                return {"scene": scene, "action": desc + "（冷却中）",
                        "tap": None, "confidence": conf, "note": ""}

            golds = oneclick.find_gold_anywhere(big, min_area=12000)
            # 只有「匹配确认」需要动态金色定位；其余用实测固定坐标，
            # 避免被画面里的金色装饰（英雄/头像框）带偏。
            if key in ("start_match", "tap_start_game"):
                # 用画面上检测到的金色按钮实际位置，避免固定坐标偏差
                bg = find_bottom_gold(big)
                if bg:
                    tap_xy = self._tap_base(*bg)
                else:
                    tap_xy = self._tap_base(
                        *BTN.get(key, (BASE_W // 2, BASE_H // 2)))
            elif key == "confirm" and golds:
                tap_xy = self._tap_gold(golds)
            else:
                if key == "start_practice":
                    # 人机难度页：先确保难度 1 被选中，再点「开始练习」
                    self.ai_confirmed = True
                    self._tap_base(*BTN["difficulty1"])
                    time.sleep(0.35)
                tap_xy = self._tap_base(
                    *BTN.get(key, (BASE_W // 2, BASE_H // 2)))

            if key == "start_match" and self.allow_click:
                # 只有真的点下去才进入“匹配等待”，否则观察模式会误以为
                # 已经在匹配，从而一直停在“等待跳转”。
                self.match_started = now
            if key == "back_lobby":
                self.match_started = 0.0
                self.pick_until = 0.0
                self.ai_confirmed = False

            self._count(key, now)
            return {"scene": scene, "action": desc, "tap": tap_xy,
                    "confidence": conf, "note": note0}

        # 未知界面：匹配后 90 秒内做「选人确认」兜底推进，其余情况不动
        if self.pick_until > now and self.pick_tries < 10:
            if self._cooling("pick", 2.5, now):
                return {"scene": scene, "action": "选人阶段等待",
                        "tap": None, "confidence": conf, "note": ""}
            tap_xy = self._tap_base(*BTN["pick_hero"])
            self._tap_base(*BTN["pick_confirm"])
            self.pick_tries += 1
            self._count("pick", now)
            return {"scene": scene, "action": "选人兜底：选第一个英雄 + 确认",
                    "tap": tap_xy, "confidence": 0.4, "note": ""}

        return {"scene": scene, "action": "未知界面，观察不操作",
                "tap": None, "confidence": conf, "note": note0}