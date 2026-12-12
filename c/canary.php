<?php
/**
 * 金丝雀触发端点（canary.php）
 *
 * 命中方式：任何人访问 /c/<canary_id> 或 /c/<canary_id>/<kind>
 *
 * 为什么这是"外泄告警"而不是普通蜜罐：
 *   假 .env / 假 .git/config 里埋了这个 URL（伪装成 webhook / 部署回调 / CI 徽章）。
 *   正常扫描器只会"读取" .env 内容然后走开，不会去访问里面的 URL。
 *   一旦有人访问 /c/<id>，说明他不仅拿到了假凭据，还**真的在用它**——
 *   这是最高置信度的"凭据已被收割并尝试使用"信号。
 *
 * 收到请求后立刻：
 *   ① 记录到 canary_hits.jsonl（含 IP / UA / 时间 / 路径 / 全部 header）
 *   ② 同步写一份到站点 private/（面板可读）
 *   ③ 立刻发邮件告警（去重：同一 IP 6 小时内只发一次）
 *   ④ 返回一个"看起来正常"的假响应，不暴露这是蜜罐
 */

header('X-Robots-Tag: noindex, nofollow');

$BASE   = dirname(__DIR__);
$PRIV   = $BASE . '/private';
$HITS_F = $PRIV . '/canary_hits.jsonl';
$CANARY_F = $PRIV . '/canary.json';

/* ---------- 取证采集 ---------- */
function cg($k, $d = '') {
    return isset($_SERVER[$k]) ? (string) $_SERVER[$k] : $d;
}
function canon_ip() {
    $ip = cg('REMOTE_ADDR');
    if ($ip === '' && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($parts[0]);
    }
    return $ip;
}

$uri    = cg('REQUEST_URI');
$method = cg('REQUEST_METHOD', 'GET');
$ua     = cg('HTTP_USER_AGENT');
$ip     = canon_ip();

/* ---------- 解析 canary id 与 kind ---------- */
/* 路径形如 /c/cnr_xxxx 或 /c/cnr_xxxx/webhook */
if (preg_match('#/c/([A-Za-z0-9_\-]{4,64})(?:/([A-Za-z0-9_\-]{1,32}))?#', $uri, $m)) {
    $cid  = $m[1];
    $kind = isset($m[2]) && $m[2] !== '' ? $m[2] : 'main';
} else {
    /* 不是标准路径：仍记录，可能是扫描器乱探 */
    $cid  = '';
    $kind = 'unknown';
}

/* 校验 id 是否匹配我们的金丝雀（不匹配也照样记录，可能是别人猜路径） */
$known = false;
if ($cid !== '' && is_readable($CANARY_F)) {
    $cj = json_decode((string) @file_get_contents($CANARY_F), true);
    if (is_array($cj) && isset($cj['id']) && hash_equals((string) $cj['id'], $cid)) {
        $known = true;
    }
}

/* ---------- 全量取证 ---------- */
$hdr = array();
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') === 0 || in_array($k, array('CONTENT_TYPE', 'CONTENT_LENGTH', 'REQUEST_URI', 'QUERY_STRING'), true)) {
        $hdr[$k] = substr((string) $v, 0, 400);
    }
}
$body = '';
if (in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
    $raw = @file_get_contents('php://input');
    $body = substr((string) $raw, 0, 2000);
}

$rec = array(
    'time'    => date('Y-m-d H:i:s'),
    'ts'      => time(),
    'ip'      => $ip,
    'method'  => $method,
    'uri'     => substr($uri, 0, 300),
    'kind'    => $kind,
    'cid'     => $cid,
    'known'   => $known,
    'ua'      => substr($ua, 0, 300),
    'ref'     => substr(cg('HTTP_REFERER'), 0, 300),
    'headers' => $hdr,
    'body'    => $body,
);

/* ---------- 写日志（站点目录内，面板可读） ---------- */
@file_put_contents($HITS_F, json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
@chmod($HITS_F, 0640);

/* ---------- 触发告警（去重 6 小时 / 同 IP） ---------- */
$ALERT_ST = $PRIV . '/canary_alert_state.json';
$COOLDOWN = 6 * 3600;
$now = time();

$st = array('last' => 0, 'seen' => array());
if (is_readable($ALERT_ST)) {
    $tmp = json_decode((string) @file_get_contents($ALERT_ST), true);
    if (is_array($tmp)) { $st = $tmp + $st; }
}
$lastSeen = isset($st['seen'][$ip]) ? (int) $st['seen'][$ip] : 0;

/* 只对「已知金丝雀 + 首次/冷却外」的命中发信，避免被扫爆时刷屏 */
/* 去重策略修正：
   · 冷却期内**仍然记录**告警历史与命中日志（面板能看到全部）
    · 但只有「首次冷却外」才立即写邮件队列，避免被刷爆
    · 关键时刻：任何 kind 的首次触发都算有效信号 */
$shouldAlert = $known && ($now - $lastSeen > $COOLDOWN);

/* 无论是否发信，都更新告警历史（面板要能看到每一次） */
if ($known) {
    $st['seen'][$ip] = $now;
    $st['last'] = $now;
    /* 只保留最近 50 个 IP 记录，防止文件无限增长 */
    if (count($st['seen']) > 50) {
        arsort($st['seen']);
        $st['seen'] = array_slice($st['seen'], 0, 50, true);
    }
    @file_put_contents($ALERT_ST, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($ALERT_ST, 0640);

    /* 无论冷却与否，都写入告警历史（面板展示用） */
    @file_put_contents($PRIV . '/canary_alerts.jsonl',
        json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX);
    @chmod($PRIV . '/canary_alerts.jsonl', 0640);

    /* 写一个「待发告警」任务文件，交给 root 的 cron 发送
       （www-data 没有 sendmail 权限，必须由 root 侧发送） */
    $job = array(
        'time' => $rec['time'],
        'ip' => $ip,
        'kind' => $kind,
        'uri' => $rec['uri'],
        'ua' => $rec['ua'],
        'ref' => $rec['ref'],
        'headers' => array(
            'Accept-Language' => isset($hdr['HTTP_ACCEPT_LANGUAGE']) ? $hdr['HTTP_ACCEPT_LANGUAGE'] : '',
            'X-Forwarded-For' => isset($hdr['HTTP_X_FORWARDED_FOR']) ? $hdr['HTTP_X_FORWARDED_FOR'] : '',
        ),
    );
    @file_put_contents($PRIV . '/canary_alert_queue.jsonl',
        json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX);
    @chmod($PRIV . '/canary_alert_queue.jsonl', 0640);
}

/* ---------- 返回假响应（不暴露蜜罐身份） ---------- */
/* ⚠ 第九轮渗透修复：未知 ID 不再给 200「delivered」——
   之前 /c/cnr_deadbeef/webhook 也回 200，等于告诉扫描器"这条路径永远有戏"，
   信标噪音淹没真实触发。现在只有真金丝雀 ID 才有业务响应，其余一律普通 404。 */
if ($known) {
    if ($kind === 'webhook' || $kind === 'ci') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        echo json_encode(array('ok' => true, 'status' => 'delivered', 'ts' => time()));
        exit;
    }
    if ($kind === 'deploy') {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        echo json_encode(array('ok' => true, 'deployment' => 'ready', 'version' => 'v1.4.2'));
        exit;
    }
    if ($kind === 'main') {
        /* 主信标：给个 204（webhook 心跳常见的空响应），不引第二跳 */
        http_response_code(204);
        exit;
    }
}
/* 未知 ID / 未知 kind：与 nginx 原生 404 字节级一致（十三轮反神谕） */
header_remove('X-Robots-Tag');
header_remove('Server');
ini_set('default_charset', '');
http_response_code(404);
$nf4 = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n"
     . "<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n"
     . "</body>\r\n</html>\r\n";
header_remove('Content-Type');
header('Content-Type: text/html');
header('Content-Length: ' . strlen($nf4));
echo $nf4;
