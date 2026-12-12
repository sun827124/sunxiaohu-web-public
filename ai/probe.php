<?php
/**
 * probe.php —— 给 health.sh 用的探针，纯 CLI。
 *
 * 输出三行 key=value（shell 直接 source 或 grep）：
 *   tunnel=ok|down     隧道是否活着（curl 本机 9000）
 *   adb=ok|down        手机 adb 是否活着（device.ok）
 *   level=N            电量，未知 -1
 *   push_age=N         距离上次推送多少秒
 *   running=0|1        是否在跑
 *
 * 用 CLI：php /www/wwwroot/sunxiaohu.top/ai/probe.php --plain
 */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$snap = hok_read_json(HOK_CACHE . '/state.json');
$st = is_array($snap['state'] ?? null) ? $snap['state'] : [];
$dev = is_array($snap['device'] ?? null) ? $snap['device'] : [];

/* 隧道：直接打 9000（由 sshd 持有）。4 秒超时，别拖住 cron。 */
$tunnel = 'down';
$ch = curl_init('http://127.0.0.1:9000/api/state');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 4,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_NOBODY => false,
]);
$body = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($code === 200 && is_string($body) && strpos($body, 'running') !== false) {
    $tunnel = 'ok';
}

$age = hok_push_age();
$adb = !empty($dev['ok']) ? 'ok' : 'down';
$level = isset($dev['level']) ? (int)$dev['level'] : -1;
$running = !empty($st['running']) ? 1 : 0;

echo "tunnel={$tunnel}\n";
echo "adb={$adb}\n";
echo "level={$level}\n";
echo "push_age={$age}\n";
echo "running={$running}\n";
