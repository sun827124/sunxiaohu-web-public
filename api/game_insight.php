<?php
/**
 * 游戏 / 设备数据看板（2026-12-09，F1）
 *
 * 库里躺着 hok_device 3280 条、hok_metrics 6446 条没人用。
 * 这些是手机端每分钟上报的遥测：电量/温度/电压/电流/网络/存储 + 帧率/亮度/场景。
 * 做成看板比 games.html 那个"心跳在线"面板有价值得多。
 *
 * 端点（仅号主）：
 *   GET a=summary [hours=24]  → 设备最新状态 + 指标概览
 *   GET a=series  [hours=24]  → 时间序列（电量/温度/帧率/网络）
 *   GET a=scenes              → 场景分布
 *
 * 注意：这两个表还在被手机端每分钟写入，查询必须走索引（ts 上有索引），
 * 并且限行数，别把 2G 内存的机器拖住。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) { fstore_json(array('ok' => false, 'error' => '数据库连不上'), 500); }
$mysqli->set_charset('utf8mb4');

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_REQUEST[$k])) { $act = (string) $_REQUEST[$k]; break; }
}
if ($act === '') { $act = 'summary'; }

$hours = isset($_REQUEST['hours']) ? max(1, min(720, (int) $_REQUEST['hours'])) : 24;

function q_one($m, $sql) {
    $r = @$m->query($sql);
    if (!$r) { return null; }
    $row = $r->fetch_assoc();
    return $row;
}

/* ---------------- 概览 ---------------- */
if ($act === 'summary') {
    $dev = q_one($mysqli, "SELECT ts, level, charging, temp, voltage, cur_ma, pkg, ssid, rssi, storage_pct
        FROM hok_device ORDER BY ts DESC LIMIT 1");
    $met = q_one($mysqli, "SELECT ts, fps, step_ms, scene, action, step_no, running
        FROM hok_metrics ORDER BY ts DESC LIMIT 1");
    $cnt = array();
    foreach (array('hok_device' => 'device', 'hok_metrics' => 'metrics',
                   'hok_episodes' => 'episodes', 'hok_events' => 'events') as $t => $k) {
        $r = q_one($mysqli, "SELECT COUNT(*) n FROM $t");
        $cnt[$k] = $r ? (int) $r['n'] : 0;
    }
    /* 窗口内的统计 */
    $win = q_one($mysqli, "SELECT ROUND(AVG(fps),1) afps, ROUND(AVG(step_ms),1) astep,
                                 MAX(fps) mfps, COUNT(*) n
                          FROM hok_metrics WHERE ts >= DATE_SUB(NOW(), INTERVAL $hours HOUR)");
    fstore_json(array('ok' => true, 'hours' => $hours, 'counts' => $cnt,
        'device' => $dev, 'metrics' => $met, 'window' => $win));
}

/* ---------------- 时间序列 ---------------- */
if ($act === 'series') {
    /* 按 5 分钟粒度聚合，避免 1440 个点糊成一片 */
    $rows = array();
    $sql = "SELECT DATE_FORMAT(ts, '%Y-%m-%d %H:%i') t,
                   ROUND(AVG(fps),2) fps, ROUND(AVG(step_ms),1) step_ms, COUNT(*) n
            FROM hok_metrics
            WHERE ts >= DATE_SUB(NOW(), INTERVAL $hours HOUR)
            GROUP BY UNIX_TIMESTAMP(ts) DIV 300
            ORDER BY t ASC LIMIT 600";
    $r = @$mysqli->query($sql);
    if ($r) { while ($x = $r->fetch_assoc()) { $rows[] = $x; } }

    $dev = array();
    $sql2 = "SELECT DATE_FORMAT(ts, '%Y-%m-%d %H:%i') t,
                    ROUND(AVG(level),1) level, ROUND(AVG(temp),1) temp,
                    ROUND(AVG(rssi),0) rssi, ROUND(AVG(storage_pct),0) storage
             FROM hok_device
             WHERE ts >= DATE_SUB(NOW(), INTERVAL $hours HOUR)
             GROUP BY UNIX_TIMESTAMP(ts) DIV 300
             ORDER BY t ASC LIMIT 600";
    $r2 = @$mysqli->query($sql2);
    if ($r2) { while ($x = $r2->fetch_assoc()) { $dev[] = $x; } }

    fstore_json(array('ok' => true, 'hours' => $hours, 'metrics' => $rows, 'device' => $dev));
}

/* ---------------- 场景分布 ---------------- */
if ($act === 'scenes') {
    $rows = array();
    $r = @$mysqli->query("SELECT COALESCE(NULLIF(scene,''),'(空)') scene, COUNT(*) n,
                                 ROUND(AVG(fps),1) fps
                          FROM hok_metrics
                          WHERE ts >= DATE_SUB(NOW(), INTERVAL $hours HOUR)
                          GROUP BY scene ORDER BY n DESC LIMIT 30");
    if ($r) { while ($x = $r->fetch_assoc()) { $rows[] = $x; } }

    $acts = array();
    $r2 = @$mysqli->query("SELECT COALESCE(NULLIF(action,''),'(空)') action, COUNT(*) n
                          FROM hok_metrics
                          WHERE ts >= DATE_SUB(NOW(), INTERVAL $hours HOUR)
                          GROUP BY action ORDER BY n DESC LIMIT 30");
    if ($r2) { while ($x = $r2->fetch_assoc()) { $acts[] = $x; } }

    fstore_json(array('ok' => true, 'hours' => $hours, 'scenes' => $rows, 'actions' => $acts));
}

fstore_json(array('ok' => false, 'error' => 'a 必须是 summary/series/scenes'), 400);
