<?php
/**
 * 游戏状态实时流（SSE）
 * GET /api/gs_stream.php
 *   · game_status.json 的 mtime 一变，立刻推 {providers, generated}
 *   · 无变化最长 25 秒发一行注释保活，之后由浏览器 EventSource 自动重连
 *   · 不启 session：长连接不锁会话表，多页同开互不阻塞
 */
ignore_user_abort(true);
set_time_limit(0);
$F = __DIR__ . '/game_status.json';

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');           // 关 nginx 缓冲，事件即时出
while (ob_get_level()) { ob_end_flush(); }

$last = 0;
$deadline = time() + 25;
$first = true;

while (true) {
    if (connection_aborted()) { break; }
    clearstatcache(true, $F);
    $m = is_file($F) ? (int) @filemtime($F) : 0;
    if ($m !== 0 && $m !== $last) {
        $last = $m;
        $d = json_decode((string) @file_get_contents($F), true);
        if (is_array($d)) {
            $payload = json_encode(array(
                'providers' => $d['providers'] ?? array(),
                'generated' => $d['generated'] ?? '',
            ), JSON_UNESCAPED_UNICODE);
            echo "data: " . $payload . "\n\n";
            flush();
            $deadline = time() + 25;
            $first = false;
        }
    } elseif ($first) {
        /* 首连先给一份当前数据，避免前端空等 */
        $d = is_file($F) ? json_decode((string) @file_get_contents($F), true) : null;
        if (is_array($d)) {
            echo "data: " . json_encode(array(
                'providers' => $d['providers'] ?? array(),
                'generated' => $d['generated'] ?? '',
            ), JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
            $first = false;
            $deadline = time() + 25;
        }
    }
    if (time() >= $deadline) {
        echo ": ka\n\n";                    // keepalive 注释
        @flush();
        $deadline = time() + 25;
    }
    usleep(500000);                         // 0.5 秒轮一次 mtime，开销可忽略
}
