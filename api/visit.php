<?php
/**
 * 访客统计 API（v3，PHP 5.6 兼容）
 * POST /api/visit.php                      - 记录一次访问（可带 JSON body）
 * POST /api/visit.php  {action:'duration'} - 上报停留时长（sendBeacon）
 * GET  /api/visit.php                      - 返回统计
 *
 * 采集内容：IP / UA / 来源 / 浏览器 / 系统 / 设备 /
 *           归属地(省市·中文) / 运营商 / 访问页面 / 停留时长 /
 *           浏览器语言 / 屏幕分辨率 / 时区 / 是否首次访问
 *
 * 站主排除：命中 mn_settings.owner_ips 名单的 IP（站主自己）不计入统计，
 *           名单由后台登录自动记录 + 后台手动维护，见 db.php 的 owner_ips_* 。
 *
 * 归属地来源：ip-api.com 免费接口（lang=zh-CN），结果按 IP 缓存 30 天，避免超限。
 */
require __DIR__ . '/bootstrap.php';

/* ===== 工具函数（定义在最前） ===== */
function v_browser($ua) {
    if (preg_match('/MicroMessenger/i', $ua)) return '微信内置';
    if (preg_match('/QQBrowser|MQQBrowser/i', $ua)) return 'QQ浏览器';
    if (preg_match('/Edg\//i', $ua)) return 'Edge';
    if (preg_match('/OPR\/|Opera/i', $ua)) return 'Opera';
    if (preg_match('/Chrome\//i', $ua)) return 'Chrome';
    if (preg_match('/Safari/i', $ua)) return 'Safari';
    if (preg_match('/Firefox/i', $ua)) return 'Firefox';
    if (preg_match('/UCBrowser/i', $ua)) return 'UC浏览器';
    if (preg_match('/baiduboxapp|Baidu/i', $ua)) return '百度';
    if (preg_match('/Weibo/i', $ua)) return '微博';
    if (preg_match('/bot|spider|crawl/i', $ua)) return '爬虫';
    return '其他';
}
function v_os($ua) {
    if (preg_match('/Windows NT 10/i', $ua)) return 'Windows 10/11';
    if (preg_match('/Windows NT 6\.3/i', $ua)) return 'Windows 8.1';
    if (preg_match('/Windows NT 6\.1/i', $ua)) return 'Windows 7';
    if (preg_match('/Android ([0-9.]+)/i', $ua, $m)) return 'Android ' . $m[1];
    if (preg_match('/iPhone OS ([0-9_]+)/i', $ua, $m)) return 'iOS ' . str_replace('_', '.', $m[1]);
    if (preg_match('/CPU (?:iPhone )?OS ([0-9_]+)/i', $ua, $m)) return 'iOS ' . str_replace('_', '.', $m[1]);
    if (preg_match('/Mac OS X/i', $ua)) return 'macOS';
    if (preg_match('/HarmonyOS/i', $ua)) return 'HarmonyOS';
    if (preg_match('/Linux/i', $ua)) return 'Linux';
    return '其他';
}
function v_device($ua) {
    if (preg_match('/iPad/i', $ua)) return '平板';
    if (preg_match('/iPhone|iPod|Android/i', $ua)) return '手机';
    if (preg_match('/Windows|Macintosh|Linux/i', $ua)) return '电脑';
    if (preg_match('/bot|spider|crawl/i', $ua)) return '爬虫';
    return '其他';
}
function v_is_private($ip) {
    $n = ip2long($ip);
    if ($n === false) return true;
    return ($n >= ip2long('10.0.0.0')     && $n <= ip2long('10.255.255.255')) ||
           ($n >= ip2long('172.16.0.0')   && $n <= ip2long('172.31.255.255')) ||
           ($n >= ip2long('192.168.0.0')  && $n <= ip2long('192.168.255.255')) ||
           ($n >= ip2long('127.0.0.0')    && $n <= ip2long('127.255.255.255'));
}

/* IP 归属地 + 运营商：缓存优先，未命中调 ip-api.com（中文，超时 3s 降级） */
function v_geo($mysqli, $ip) {
    $out = array('country' => '', 'region' => '', 'city' => '', 'isp' => '', 'lat' => null, 'lon' => null); /* GEO-LL */
    if ($ip === '' || $ip === '0.0.0.0') return $out;
    if (v_is_private($ip)) { $out['region'] = '本地/内网'; return $out; }

    /* 1. 查缓存：同 IP 30 天内有归属地结果的记录 */
    $stmt = $mysqli->prepare("SELECT country, region, city, isp, lat, lon FROM mn_visits WHERE ip=? AND (isp <> '' OR region <> '') AND created_at > DATE_SUB(NOW(), INTERVAL 30 DAY) ORDER BY id DESC LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $ip);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res && ($row = $res->fetch_assoc())) {
            $stmt->close();
            if ($row['isp'] !== '' || $row['region'] !== '') {
                return array('country' => $row['country'], 'region' => $row['region'], 'city' => $row['city'], 'isp' => $row['isp'],
                        'lat' => ($row['lat'] === null) ? null : (float)$row['lat'], 'lon' => ($row['lon'] === null) ? null : (float)$row['lon']);
            }
        } else {
            $stmt->close();
        }
    }

    /* 2. 调 ip-api.com 免费接口（lang=zh-CN） */
    $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?lang=zh-CN&fields=status,country,regionName,city,isp,lat,lon';
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'sunxiaohu-card/1.0',
    ));
    $body = curl_exec($ch);
    curl_close($ch);

    if ($body !== false) {
        $j = json_decode($body, true);
        if (is_array($j) && isset($j['status']) && $j['status'] === 'success') {
            $out['country'] = isset($j['country'])    ? mb_substr($j['country'], 0, 64, 'UTF-8') : '';
            $out['region']  = isset($j['regionName']) ? mb_substr($j['regionName'], 0, 64, 'UTF-8') : '';
            $out['city']    = isset($j['city'])       ? mb_substr($j['city'], 0, 64, 'UTF-8') : '';
            $out['isp']     = isset($j['isp'])        ? mb_substr($j['isp'], 0, 64, 'UTF-8') : '';
            if (isset($j['lat']) && is_numeric($j['lat']) && isset($j['lon']) && is_numeric($j['lon'])) {
                $out['lat'] = (float) $j['lat']; $out['lon'] = (float) $j['lon'];
            }
            return $out;
        }
    }
    /* 降级：仅标国家（不精确，下次访问会重试） */
    $out['country'] = '中国';
    return $out;
}

/* ===== 连接数据库 ===== */
$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => false, 'total' => 0, 'today' => 0));
    exit;
}
$mysqli->set_charset('utf8mb4');

/* 站主 IP 名单：命中则本次访问不进统计（趋势图才真实） */
$owner_ips = owner_ips_load($mysqli);
$is_owner  = false;   /* GET 分支也会用到 */

/* ===== 记录访问 ===== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    /* ⚠ ORIGIN+RATE-FIX（2026-11-02 第九轮渗透 P0）：
       之前任何站点都能 POST 伪造访客（带 Origin: evil.example 照样入库）。
       1) Origin 存在时必须属于本站域名族（浏览器同源 POST 一定带 Origin；
          不带 Origin 的放行给 curl/老浏览器，但下面限速兜底）。
       2) 单 IP 写入限速：10 分钟窗口最多 30 次（正常访客远达不到）。 */
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
    if ($origin !== '') {
        $oh = strtolower((string) parse_url($origin, PHP_URL_HOST));
        if ($oh !== 'sunxiaohu.top' && !preg_match('/\.sunxiaohu\.top$/', $oh) && $oh !== 'localhost' && $oh !== '127.0.0.1') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            http_response_code(403);
            echo json_encode(array('ok' => false, 'error' => 'origin'));
            exit;
        }
    }
    $rip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '-';
    /* 站主自己不限速（多开标签页/频繁刷新是正常行为）；窗口阈值放宽到 60 次/10 分钟 */
    if (!owner_ip_is($owner_ips, $rip)) {
        $rlf = sys_get_temp_dir() . '/vrl_' . md5($rip) . '.json';
        $win = time() - 600;
        $hits = array();
        $rf = @file_get_contents($rlf);
        if (is_string($rf)) { foreach (explode(',', trim($rf)) as $tsv) { if ((int) $tsv > $win) { $hits[] = (int) $tsv; } } }
        if (count($hits) >= 60) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            http_response_code(429);
            echo json_encode(array('ok' => false, 'error' => 'rate'));
            exit;
        }
        $hits[] = time();
        @file_put_contents($rlf, implode(',', $hits));
    }

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = $_POST;

    $ip  = client_ip();
    $ua  = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 250, 'UTF-8') : '';
    $ref = isset($_SERVER['HTTP_REFERER']) ? mb_substr($_SERVER['HTTP_REFERER'], 0, 250, 'UTF-8') : '';
    $kind = client_kind();

    /* 站主自己的访问：不入库、不打点，但接口照常返回统计 */
    $is_owner = owner_ip_is($owner_ips, $ip);

    $path      = isset($data['path'])      ? clean_text($data['path'], 255) : '';
    $lang      = isset($data['lang'])      ? clean_text($data['lang'], 32)  : '';
    $screen    = isset($data['screen'])    ? clean_text($data['screen'], 32) : '';
    $tz        = isset($data['tz'])        ? clean_text($data['tz'], 64)    : '';
    $visit_key = isset($data['visit_key']) ? clean_text($data['visit_key'], 40) : '';

    /* 停留时长上报：与首次记录的 visit_key 关联 */
    if (isset($data['action']) && $data['action'] === 'duration') {
        $duration = isset($data['duration']) ? max(0, (int)$data['duration']) : 0;
        if ($visit_key !== '' && !$is_owner) {
            $stmt = $mysqli->prepare("UPDATE mn_visits SET duration=? WHERE visit_key=? ORDER BY id DESC LIMIT 1");
            $stmt->bind_param('is', $duration, $visit_key);
            $stmt->execute();
            $stmt->close();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(array('ok' => true, 'updated' => $is_owner ? 0 : 1));
        exit;
    }

    $browser = v_browser($ua);
    $os      = v_os($ua);
    $device  = v_device($ua);

    /* 是否首次访问该 IP */
    $is_new = 0;
    if (!$is_owner) {
        $stmt = $mysqli->prepare("SELECT COUNT(*) AS c FROM mn_visits WHERE ip=?");
        if ($stmt) {
            $stmt->bind_param('s', $ip);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && ($row = $res->fetch_assoc())) {
                $is_new = ((int)$row['c'] === 0) ? 1 : 0;
            }
            $stmt->close();
        }
    }

    if ($kind !== 'bot' && $ip !== '' && $ip !== '0.0.0.0' && !$is_owner) {
        $geo = v_geo($mysqli, $ip);
        /* ⚠ VISIT-DAY-FIX（2026-11-01）：必须显式写 created_at。
           mn_visits.day 是 STORED 生成列 cast(created_at as date)；MySQL 5.7 在
           STRICT_TRANS_TABLES + NO_ZERO_DATE 下，生成列会按「列默认值生效之前」的零日期求值，
           于是不写 created_at 的插入一律报 ERROR 1292 Incorrect date value: '0000-00-00' for column 'day'
           —— 表现为访客访问全部记录失败（整个接口 500）。实测：显式 NOW() 即可正常写入。 */
        $sql = "INSERT INTO mn_visits (ip, kind, ua, ref, browser, os, device, country, region, city, lat, lon, isp, path, duration, lang, screen, tz, visit_key, is_new, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, NOW())";
        $stmt = $mysqli->prepare($sql);
        if ($stmt) {
            $g_lat = isset($geo['lat']) ? (string) $geo['lat'] : null;
            $g_lon = isset($geo['lon']) ? (string) $geo['lon'] : null;
            $stmt->bind_param('ssssssssssssssssssi',
                $ip, $kind, $ua, $ref, $browser, $os, $device,
                $geo['country'], $geo['region'], $geo['city'],
                $g_lat, $g_lon, $geo['isp'],
                $path, $lang, $screen, $tz, $visit_key, $is_new);
            /* 记不上不该连累访客：插入失败只写日志，统计照常返回（此前会整请求 500） */
            try {
                $stmt->execute();
            } catch (Exception $e) {
                mn_log('visit insert failed: ' . $e->getMessage());
            }
            $stmt->close();
        }
    }
}

/* ===== 返回统计 ===== */
$total = 0;
$r = $mysqli->query("SELECT COUNT(*) AS c FROM mn_visits");
if ($r) { $row = $r->fetch_assoc(); $total = (int)$row['c']; }

$today = 0;
$d = date('Y-m-d');
$stmt = $mysqli->prepare("SELECT COUNT(DISTINCT ip) AS c FROM mn_visits WHERE day=?");
if ($stmt) {
    $stmt->bind_param('s', $d);
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res && ($row = $res->fetch_assoc())) $today = (int)$row['c'];
    $stmt->close();
}

/* 近 7 天 */
$last7 = array();
$res = $mysqli->query("SELECT day, COUNT(DISTINCT ip) AS c FROM mn_visits WHERE day >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY day ORDER BY day ASC");
$map = array();
if ($res) { while ($row = $res->fetch_assoc()) { $map[$row['day']] = (int)$row['c']; } }
for ($i = 6; $i >= 0; $i--) {
    $dd = date('Y-m-d', strtotime("-$i day"));
    $last7[] = array('day' => $dd, 'count' => isset($map[$dd]) ? $map[$dd] : 0);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(array(
    'ok' => true,
    'total' => $total,
    'today' => $today,
    'last7' => $last7,
    'owner_skipped' => $is_owner ? 1 : 0,   /* 本次访问是否因属站主而被跳过 */
), JSON_UNESCAPED_UNICODE);
