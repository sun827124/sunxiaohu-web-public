<?php
/**
 * collect.php —— 每分钟由 cron 跑一次：把 cache/state.json 落到 MySQL。
 *
 * 设计要点：
 *  1. 只在"推送还活着"（心跳 180 秒内）时写 metrics/device，
 *     否则隧道断了会把同一份旧数据重复灌进库里。
 *  2. 局边界靠 last_running.txt 的 0/1 跳变，ep_started.txt 记起点。
 *  3. 任何异常都吞掉并记日志 —— cron 里抛异常等于静默失败，更难查。
 *
 * 用法：php /www/wwwroot/sunxiaohu.top/ai/collect.php
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$now = date('Y-m-d H:i:s');
$snap = hok_read_json(HOK_CACHE . '/state.json');
$age = hok_push_age();

if ($snap === null) {
    hok_log('collect.log', "skip: state.json missing/unreadable (push_age={$age}s)");
    exit(0);
}

$st = is_array($snap['state'] ?? null) ? $snap['state'] : [];
$dev = is_array($snap['device'] ?? null) ? $snap['device'] : [];
$fresh = $age <= 180;

try {
    $db = hok_db();
} catch (Throwable $e) {
    hok_log('collect.log', 'db error: ' . $e->getMessage());
    exit(1);
}

$running = !empty($st['running']) ? 1 : 0;

/* ---------- 1. 分钟指标 ---------- */
if ($fresh && $st) {
    try {
        $q = $db->prepare(
            'INSERT INTO hok_metrics(ts,fps,step_ms,scene,action,step_no,running)
             VALUES(?,?,?,?,?,?,?)'
        );
        $fps  = (float)($st['fps'] ?? 0);
        $ms   = (float)($st['step_ms'] ?? 0);
        $sc   = mb_substr((string)($st['scene'] ?? ''), 0, 24);
        $ac   = mb_substr((string)($st['action'] ?? ''), 0, 64);
        $no   = (int)($st['step'] ?? 0);
        $q->bind_param('sddssii', $now, $fps, $ms, $sc, $ac, $no, $running);
        $q->execute();
        $q->close();
    } catch (Throwable $e) {
        hok_log('collect.log', 'metrics insert: ' . $e->getMessage());
    }
}

/* ---------- 2. 设备采样 ---------- */
if ($fresh && !empty($dev['ok'])) {
    try {
        $q = $db->prepare(
            'INSERT INTO hok_device(ts,level,charging,temp,voltage,cur_ma,pkg,ssid,rssi,storage_pct)
             VALUES(?,?,?,?,?,?,?,?,?,?)'
        );
        $lv  = (int)($dev['level'] ?? 0);
        $chg = !empty($dev['charging']) ? 1 : 0;
        $tp  = (float)($dev['temp'] ?? 0);
        $vo  = (float)($dev['voltage'] ?? 0);
        $cu  = (int)($dev['cur_ma'] ?? 0);
        $pk  = mb_substr((string)($dev['pkg'] ?? ''), 0, 64);
        $ss  = mb_substr((string)($dev['wifi']['ssid'] ?? ''), 0, 48);
        $rs  = (int)($dev['wifi']['rssi'] ?? 0);
        $sp  = (int)preg_replace('/\D/', '', (string)($dev['storage']['use_pct'] ?? '0'));
        $q->bind_param('siiddisssi', $now, $lv, $chg, $tp, $vo, $cu, $pk, $ss, $rs, $sp);
        $q->execute();
        $q->close();
    } catch (Throwable $e) {
        hok_log('collect.log', 'device insert: ' . $e->getMessage());
    }
}

/* ---------- 3. 局边界 ---------- */
$flagFile  = HOK_CACHE . '/last_running.txt';
$startFile = HOK_CACHE . '/ep_started.txt';
$prev = is_file($flagFile) ? (int)trim((string)@file_get_contents($flagFile)) : -1;

if ($prev !== $running) {
    if ($running === 1) {
        /* 存 JSON：开始时间 + 开局时的 mode。
           如果只存时间，收尾时读到的是"停止后"的 mode（永远是 idle），
           这一局的 mode 就永远记错。 */
        @file_put_contents($startFile, json_encode([
            'at'   => $now,
            'mode' => mb_substr((string)($st['mode'] ?? ''), 0, 16),
            'scene' => mb_substr((string)($st['scene'] ?? ''), 0, 24),
        ], JSON_UNESCAPED_UNICODE));
        try {
            $q = $db->prepare("INSERT INTO hok_events(ts,kind,detail) VALUES(?,'start',?)");
            $d = 'scene=' . (string)($st['scene'] ?? '') . ' mode=' . (string)($st['mode'] ?? '');
            $q->bind_param('ss', $now, $d);
            $q->execute();
            $q->close();
        } catch (Throwable $e) {
            hok_log('collect.log', 'event start: ' . $e->getMessage());
        }
    } elseif ($running === 0 && $prev === 1) {
        $begin = $now;
        $startMode = '';
        $raw = is_file($startFile) ? trim((string)@file_get_contents($startFile)) : '';
        if ($raw !== '') {
            $j = json_decode($raw, true);
            if (is_array($j)) {
                $begin = (string)($j['at'] ?? $now);
                $startMode = (string)($j['mode'] ?? '');
            } elseif (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $raw)) {
                $begin = $raw;   /* 兼容旧格式 */
            }
        }
        try {
            /* 用该区间的 metrics 聚合出这一局的画像 */
            $q = $db->prepare(
                'SELECT COUNT(*) c, AVG(fps) af, AVG(step_ms) am,
                        MAX(step_no) steps
                 FROM hok_metrics WHERE ts >= ? AND ts <= ?'
            );
            $q->bind_param('ss', $begin, $now);
            $q->execute();
            $agg = $q->get_result()->fetch_assoc() ?: [];
            $q->close();

            $q2 = $db->prepare(
                'SELECT MIN(level) ml, MAX(temp) mt FROM hok_device WHERE ts >= ? AND ts <= ?'
            );
            $q2->bind_param('ss', $begin, $now);
            $q2->execute();
            $dagg = $q2->get_result()->fetch_assoc() ?: [];
            $q2->close();

            $ins = $db->prepare(
                'INSERT INTO hok_episodes(started_at,ended_at,mode,steps,ok,fail,
                    attacks,skills,moves,kills,deaths,avg_fps,avg_step_ms,min_level,max_temp,note)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );
            $mode  = $startMode !== '' ? $startMode : mb_substr((string)($st['mode'] ?? ''), 0, 16);
            $steps = (int)($agg['steps'] ?? ($st['step'] ?? 0));
            $ok    = (int)($st['ok'] ?? 0);
            $fail  = (int)($st['fail'] ?? 0);
            $atk   = (int)($st['attacks'] ?? 0);
            $sk    = (int)($st['skills'] ?? 0);
            $mv    = (int)($st['moves'] ?? 0);
            $k     = (int)($st['kills'] ?? 0);
            $d     = (int)($st['deaths'] ?? 0);
            $af    = (float)($agg['af'] ?? 0);
            $am    = (float)($agg['am'] ?? 0);
            $ml    = isset($dagg['ml']) ? (int)$dagg['ml'] : 0;
            $mt    = (float)($dagg['mt'] ?? 0);
            $note  = mb_substr('collected', 0, 255);
            $ins->bind_param(
                'sssiiiiiiiidddds',
                $begin, $now, $mode, $steps, $ok, $fail,
                $atk, $sk, $mv, $k, $d, $af, $am, $ml, $mt, $note
            );
            $ins->execute();
            $ins->close();

            $q3 = $db->prepare("INSERT INTO hok_events(ts,kind,detail) VALUES(?,'end',?)");
            $dd = sprintf('steps=%d ok=%d fail=%d', $steps, $ok, $fail);
            $q3->bind_param('ss', $now, $dd);
            $q3->execute();
            $q3->close();
        } catch (Throwable $e) {
            hok_log('collect.log', 'episode close: ' . $e->getMessage());
        }
    }
    @file_put_contents($flagFile, (string)$running);
}

/* ---------- 4. 心跳自身也记一笔，便于排查 cron 是否在跑 ---------- */
@file_put_contents(
    HOK_CACHE . '/collect_last.txt',
    json_encode(['at' => $now, 'push_age' => $age, 'fresh' => $fresh], JSON_UNESCAPED_UNICODE)
);

echo "ok push_age={$age} fresh=" . ($fresh ? '1' : '0') . "\n";
