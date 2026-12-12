<?php
/**
 * 页面访问明细（2026-12-10）
 *
 * 为什么要新做一个：
 *   nginx 的 access.log 只记"请求文件"，不知道：
 *     · 这是哪个页面、用户看到了哪些内容
 *     · 在页面上停了多久、滚到多深、有没有读完
 *     · 从哪个页面跳到哪个页面（站内流转）
 *     · 是首次来访还是回访
 *   而 mn_visits 只存"一次访问一行"，没有页面维度，也拿不到停留/滚动。
 *
 * 存储：private/page_views.jsonl（每行一个 JSON）
 *   · 追加写 + LOCK_EX，天然并发安全，不需要"读-改-写"（那会在高并发下丢数据）
 *   · 按天分文件滚动：page_views-2026-12-10.jsonl，超过 30 天自动清
 *   · 单文件超 32MB 就切分，避免一个文件几百 MB 打不开
 *
 * 端点（POST，均为 sendBeacon 友好，返回极小的 JSON 或 204）：
 *   a=view    页面进入         body: {p:path, t:title, r:referrer, ...}
 *   a=stay    离开/心跳        body: {v:visit_id, d:秒, s:滚动%, c:点击次数}
 *   a=click   站内点击         body: {v:visit_id, to:目标, tag:元素描述}
 *
 * 隐私：不存完整 UA（只留前 180 字）、不存 cookie、IP 存完整但后台只看前两段。
 *       访问统计本来就是站主自用，不做跨站追踪。
 */
require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

define('PV_DIR', dirname(__DIR__) . '/private');
define('PV_KEEP_DAYS', 30);
define('PV_MAX_BYTES', 33554432);   /* 单文件 32MB 就切 */

/* ---------- 工具 ---------- */

function pv_day_file($ts = null) {
    $ts = $ts === null ? time() : $ts;
    return PV_DIR . '/page_views-' . date('Y-m-d', $ts) . '.jsonl';
}

/** 追加一行；文件过大时另起 .1 .2 */
function pv_append($rec) {
    $f = pv_day_file();
    if (is_file($f) && @filesize($f) > PV_MAX_BYTES) {
        $n = 1;
        while (is_file($f . '.' . $n)) { $n++; }
        $f = $f . '.' . $n;
    }
    $line = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($line === false) { return false; }
    return @file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

/** 清理超过保留天数的日志（每次写时 1/50 概率触发，不做定时任务） */
function pv_gc() {
    if (mt_rand(1, 50) !== 1) { return; }
    $cut = time() - PV_KEEP_DAYS * 86400;
    foreach ((array) @glob(PV_DIR . '/page_views-*.jsonl*') as $f) {
        if (@filemtime($f) < $cut) { @unlink($f); }
    }
}

/** 客户端 IP（与 fstore 一致，只认 REMOTE_ADDR，防伪造） */
function pv_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}

/** 从 UA 里粗分设备/浏览器（够用就行，精确解析交给前端上报） */
function pv_ua_kind($ua) {
    $ua = (string) $ua;
    if (preg_match('/bot|spider|crawl|curl|wget|python|java\/|okhttp/i', $ua)) { return 'bot'; }
    if (preg_match('/iPad|Tablet/i', $ua)) { return 'tablet'; }
    if (preg_match('/Mobile|Android|iPhone/i', $ua)) { return 'mobile'; }
    return 'desktop';
}

/** 站内路径归一：去掉查询串与哈希，限制长度 */
function pv_path($raw) {
    $p = (string) $raw;
    /* 只取 pathname 部分（前端可能传完整 URL） */
    $u = @parse_url($p);
    if (is_array($u) && isset($u['path'])) { $p = $u['path']; }
    $p = preg_replace('/\?.*$/', '', $p);
    if ($p === '') { $p = '/'; }
    if (strlen($p) > 200) { $p = substr($p, 0, 200); }
    return $p;
}

/* ---------- 读 body ---------- */
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }

$act = isset($data['a']) ? (string) $data['a'] : (isset($_GET['a']) ? (string) $_GET['a'] : '');
if ($act === '') { $act = 'view'; }

$pvIp = pv_ip();
$pvUa = substr((string) (isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : ''), 0, 180);
$pvKind = pv_ua_kind($pvUa);

/* 号主自己不计入统计（与后台「统计排除」同一套名单） */
$isOwner = false;
try {
    if (function_exists('owner_ips_load') && function_exists('owner_ip_is')) {
        $cfg = db_config();
        $m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
        if ($m && !$m->connect_errno) {
            $own = owner_ips_load($m);
            $isOwner = owner_ip_is($own, $pvIp);
            $m->close();
        }
    }
} catch (Throwable $e) { $isOwner = false; }

$pvNow = time();

/* ---------- a=view ---------- */
if ($act === 'view') {
    $rec = array(
        'k' => 'v',
        't' => $pvNow,
        'p' => pv_path(isset($data['p']) ? $data['p'] : (isset($_SERVER['HTTP_REFERER']) ? '' : '/')),
        'ti' => mb_substr((string) (isset($data['t']) ? $data['t'] : ''), 0, 120, 'UTF-8'),
        'r' => substr((string) (isset($data['r']) ? $data['r'] : ''), 0, 300),
        'id' => substr((string) (isset($data['v']) ? $data['v'] : ''), 0, 40),
        'ip' => $pvIp,
        'ua' => $pvUa,
        'kd' => $pvKind,
        /* 前端能拿到而服务端拿不到的：语言/时区/屏幕/像素比/视口 */
        'lg' => mb_substr((string) (isset($data['lg']) ? $data['lg'] : ''), 0, 20, 'UTF-8'),
        'tz' => mb_substr((string) (isset($data['tz']) ? $data['tz'] : ''), 0, 40, 'UTF-8'),
        'sc' => mb_substr((string) (isset($data['sc']) ? $data['sc'] : ''), 0, 20, 'UTF-8'),
        'dp' => (float) (isset($data['dp']) ? $data['dp'] : 0),
        'vw' => (int) (isset($data['vw']) ? $data['vw'] : 0),
        'vh' => (int) (isset($data['vh']) ? $data['vh'] : 0),
        /* 是否 PWA 独立窗口（装到桌面后打开） */
        'sa' => !empty($data['sa']) ? 1 : 0,
        'own' => $isOwner ? 1 : 0,
    );
    pv_append($rec);
    pv_gc();
    /* 返回 204：前端不等响应，省一个 RTT */
    http_response_code(204);
    exit;
}

/* ---------- a=stay（离开/心跳，可多次，取最大值） ---------- */
if ($act === 'stay') {
    $rec = array(
        'k' => 's',
        't' => $pvNow,
        'id' => substr((string) (isset($data['v']) ? $data['v'] : ''), 0, 40),
        'p' => pv_path(isset($data['p']) ? $data['p'] : '/'),
        'd' => max(0, min(86400, (int) (isset($data['d']) ? $data['d'] : 0))),
        'sy' => max(0, min(100, (int) (isset($data['s']) ? $data['s'] : 0))),
        'ck' => max(0, min(999, (int) (isset($data['c']) ? $data['c'] : 0))),
        'ip' => $pvIp,
        'own' => $isOwner ? 1 : 0,
    );
    pv_append($rec);
    http_response_code(204);
    exit;
}

/* ---------- a=click（站内点击流转） ---------- */
if ($act === 'click') {
    $rec = array(
        'k' => 'c',
        't' => $pvNow,
        'id' => substr((string) (isset($data['v']) ? $data['v'] : ''), 0, 40),
        'p' => pv_path(isset($data['p']) ? $data['p'] : '/'),
        'to' => substr((string) (isset($data['to']) ? $data['to'] : ''), 0, 300),
        'tag' => mb_substr((string) (isset($data['tag']) ? $data['tag'] : ''), 0, 60, 'UTF-8'),
        'ip' => $pvIp,
        'own' => $isOwner ? 1 : 0,
    );
    pv_append($rec);
    http_response_code(204);
    exit;
}

/* ---------- a=beat（心跳：只更新停留，防止用户长时间停留被记成 0） ---------- */
if ($act === 'beat') {
    $rec = array(
        'k' => 's',
        't' => $pvNow,
        'id' => substr((string) (isset($data['v']) ? $data['v'] : ''), 0, 40),
        'p' => pv_path(isset($data['p']) ? $data['p'] : '/'),
        'd' => max(0, min(86400, (int) (isset($data['d']) ? $data['d'] : 0))),
        'sy' => max(0, min(100, (int) (isset($data['s']) ? $data['s'] : 0))),
        'ck' => 0,
        'ip' => $pvIp,
        'hb' => 1,
        'own' => $isOwner ? 1 : 0,
    );
    pv_append($rec);
    http_response_code(204);
    exit;
}

http_response_code(400);
echo json_encode(array('ok' => false, 'error' => 'a 必须是 view/stay/click/beat'), JSON_UNESCAPED_UNICODE);
