<?php
/**
 * 数据导出 API（仅管理员）
 *
 * GET /api/export.php?secret=...&type=visits                 - 访客记录 CSV
 * GET /api/export.php?secret=...&type=visits&vq=&vf=         - 只导出筛选命中的那些 IP
 * GET /api/export.php?secret=...&type=comments               - 留言 CSV
 * GET /api/export.php?secret=...&type=all                    - 四张表全量 JSON（备份 / 迁移）
 *
 * 为什么需要它：四张表此前没有任何备份手段，虚拟主机面板虽然能导出 SQL，
 * 但手机上根本点不动。这里给一个「点一下就把文件存到自己电脑上」的口子。
 *
 * 两个实现要点：
 *   1. CSV 开头写 3 字节 UTF-8 BOM。中文 Windows 的 Excel 默认按 GBK 读 CSV，
 *      没有 BOM 的话「安徽阜阳」会变成一堆乱码。字段一律交给 fputcsv 处理，
 *      内容里带逗号 / 换行 / 引号也不会串列。
 *   2. 输出全程流式（一边查一边 echo / write），不把整张表堆进内存 ——
 *      JSON 那个分支也是逐行 json_encode，几千条访问记录也不会撑爆内存限制。
 */
require __DIR__ . '/bootstrap.php';

if (!is_admin()) json_err('需要管理员密钥', 403);

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) json_err('数据库连接失败', 500);
$mysqli->set_charset('utf8mb4');

$type  = isset($_GET['type']) ? (string)$_GET['type'] : '';
$stamp = date('Y-m-d_Hi');

/* 访客筛选条件 —— 语义与后台「访客记录」那一段保持一致：
   vq 模糊匹配 IP，vf 取 today / mobile / wechat / ref / all。 */
function ex_where(&$args) {
    $w = array();

    $q = isset($_GET['vq']) ? trim((string)$_GET['vq']) : '';
    if ($q !== '') {
        if (mb_strlen($q, 'UTF-8') > 45) $q = mb_substr($q, 0, 45, 'UTF-8');
        $w[]    = "ip LIKE ?";
        $args[] = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $q) . '%';
    }

    $f = isset($_GET['vf']) ? (string)$_GET['vf'] : 'all';
    if     ($f === 'today')  $w[] = "day = CURDATE()";
    elseif ($f === 'mobile') $w[] = "kind IN ('mobile','wechat','qq')";
    elseif ($f === 'wechat') $w[] = "kind = 'wechat'";
    elseif ($f === 'ref')    $w[] = "ref <> ''";

    return empty($w) ? '' : (' WHERE ' . implode(' AND ', $w));
}

/* 绑定 + 执行；返回可 get_result 的 stmt，失败返回 null */
function ex_run($mysqli, $sql, $args) {
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return null;
    if (!empty($args)) {
        $types = str_repeat('s', count($args));
        $bind  = array($types);
        foreach ($args as $k => $v) $bind[] = &$args[$k];
        call_user_func_array(array($stmt, 'bind_param'), $bind);
    }
    $stmt->execute();
    return $stmt;
}

function ex_csv_open($filename) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF";                 /* UTF-8 BOM */
    return fopen('php://output', 'w');
}

/* ---------- 访客记录 CSV ---------- */
if ($type === 'visits') {
    $out = ex_csv_open('visits-' . $stamp . '.csv');
    fputcsv($out, array(
        'ID', '时间', 'IP', '类型', '国家', '省份', '城市', '运营商',
        '设备', '浏览器', '系统', '页面', '停留(秒)', '来源',
        '语言', '屏幕', '时区', '首次访问', 'User-Agent',
    ));

    $args = array();
    $stmt = ex_run($mysqli,
        "SELECT id, created_at, ip, kind, country, region, city, isp,
                device, browser, os, path, duration, ref, lang, screen, tz, is_new, ua
         FROM mn_visits" . ex_where($args) . " ORDER BY id ASC", $args);
    if ($stmt) {
        $res = $stmt->get_result();
        while ($res && ($row = $res->fetch_assoc())) {
            fputcsv($out, array_values($row));   /* SELECT 的列顺序 = 表头顺序 */
        }
        $stmt->close();
    }
    fclose($out);
    exit;
}

/* ---------- 留言 CSV ---------- */
if ($type === 'comments') {
    $out = ex_csv_open('comments-' . $stamp . '.csv');
    fputcsv($out, array('ID', '昵称', '内容', '主人回复', '回复时间', '置顶', '隐藏', 'IP', 'User-Agent', '提交时间'));

    $res = $mysqli->query("SELECT id, nick, text, reply, reply_at, pinned, hidden, ip, ua, created_at
                           FROM mn_comments ORDER BY id ASC");
    while ($res && ($row = $res->fetch_assoc())) {
        fputcsv($out, array(
            $row['id'], $row['nick'], $row['text'], $row['reply'], $row['reply_at'],
            ((int)$row['pinned'] ? '是' : ''),
            ((int)$row['hidden'] ? '是' : ''),
            $row['ip'], $row['ua'], $row['created_at'],
        ));
    }
    fclose($out);
    exit;
}

/* ---------- 全库 JSON 备份 ---------- */
if ($type === 'all') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="mndb-' . $stamp . '.json"');
    header('Cache-Control: no-store');

    $tables = array('mn_visits', 'mn_comments', 'mn_settings', 'mn_games');

    echo '{"ok":true'
       . ',"exported_at":' . json_encode(date('c'))
       . ',"database":'    . json_encode($cfg['name'])
       . ',"php":'         . json_encode(PHP_VERSION)
       . ',"tables":{';

    foreach ($tables as $i => $t) {
        if ($i > 0) echo ',';
        echo json_encode($t) . ':[';
        $res   = $mysqli->query("SELECT * FROM `$t`");
        $first = true;
        while ($res && ($row = $res->fetch_assoc())) {
            if (!$first) echo ',';
            echo json_encode($row, JSON_UNESCAPED_UNICODE);
            $first = false;
        }
        echo ']';
    }
    echo '}}';
    exit;
}


/* ---------- type=ioc：威胁情报导出（防火墙可用清单 + JSON 明细） ---------- */
if ($type === 'ioc') {
    $base = dirname(__DIR__);
    $agg = array();   /* ip => {sigs, src, last, hits} */
    $absorb = function ($path, $src, $ipk = 'ip') use (&$agg) {
        if (!is_readable($path)) { return; }
        $raw = (string) @file_get_contents($path);
        $lines = array_slice(explode("\n", trim($raw)), -4000);
        foreach ($lines as $ln) {
            $ln = trim($ln);
            if ($ln === '' || $ln[0] !== '{') { continue; }
            $d = json_decode($ln, true);
            if (!is_array($d) || empty($d[$ipk])) { continue; }
            $ip = (string)$d[$ipk];
            if (!isset($agg[$ip])) { $agg[$ip] = array('sigs' => array(), 'src' => array(), 'last' => '', 'hits' => 0); }
            $agg[$ip]['hits']++;
            if (!empty($d['sigs']) && is_array($d['sigs'])) {
                foreach ($d['sigs'] as $sg) { $agg[$ip]['sigs'][$sg] = true; }
            }
            if (!empty($d['type'])) { $agg[$ip]['sigs'][$d['type']] = true; }
            $agg[$ip]['src'][$src] = true;
            if (!empty($d['time']) && $d['time'] > $agg[$ip]['last']) { $agg[$ip]['last'] = $d['time']; }
        }
    };
    $absorb($base . '/private/rs_attacks.jsonl', 'realsite-php');
    $absorb($base . '/private/hp_lures.jsonl', 'honeypot-lure');
    $absorb($base . '/private/hp_sessions.jsonl', 'manage-deep');
    $rwf = $base . '/private/rs_watch.json';
    if (is_readable($rwf)) {
        $rw = json_decode((string) @file_get_contents($rwf), true);
        foreach ((array)($rw['access'] ?? array()) as $a) {
            if (empty($a['ip'])) { continue; }
            $ip = (string)$a['ip'];
            if (!isset($agg[$ip])) { $agg[$ip] = array('sigs' => array(), 'src' => array(), 'last' => '', 'hits' => 0); }
            $agg[$ip]['src']['nginx-anomaly'] = true;
            if (!empty($a['shell_try'])) { $agg[$ip]['sigs']['shell_probe'] = true; }
            if (!empty($a['danger_q']))  { $agg[$ip]['sigs']['payload_param'] = true; }
        }
    }
    /* 剔除号主 IP 与回环/内网（本机测试流量不进情报清单） */
    $own = owner_ips_load($mysqli);
    foreach (array_keys($agg) as $ip) {
        if (owner_ip_is($own, $ip)) { unset($agg[$ip]); continue; }
        $n = @ip2long($ip);
        if ($n === false) { continue; }
        if (($n >= ip2long('127.0.0.0')     && $n <= ip2long('127.255.255.255')) ||
            ($n >= ip2long('10.0.0.0')      && $n <= ip2long('10.255.255.255'))  ||
            ($n >= ip2long('172.16.0.0')    && $n <= ip2long('172.31.255.255'))  ||
            ($n >= ip2long('192.168.0.0')   && $n <= ip2long('192.168.255.255'))) {
            unset($agg[$ip]);
        }
    }
    /* 高危排序：有载荷签名 或 蜜罐深度动作 */
    $hot = array();
    foreach ($agg as $ip => $a) {
        $score = $a['hits'] + count($a['sigs']) * 5;
        $hot[$ip] = array_merge(array('score' => $score), $a);
        $hot[$ip]['sigs'] = array_keys($a['sigs']);
        $hot[$ip]['src'] = array_keys($a['src']);
    }
    uasort($hot, function ($x, $y) { return $y['score'] <=> $x['score']; });

    $fmt = isset($_GET['fmt']) ? (string)$_GET['fmt'] : 'text';
    if ($fmt === 'json') {
        json_out(array('ok' => true, 'generated' => date('Y-m-d H:i:s'),
                      'count' => count($hot), 'ips' => $hot));
    }
    $out = "# sunxiaohu.top 威胁情报清单 " . date('Y-m-d H:i') . "（高危 IP，供 nft/ufw 使用）\n";
    foreach ($hot as $ip => $a) {
        $out .= $ip . "\t# score=" . (int)$a['score'] . " hits=" . (int)$a['hits']
              . " sigs=" . implode(',', (array)$a['sigs'])
              . " src=" . implode(',', (array)$a['src'])
              . " last=" . $a['last'] . "\n";
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="ioc-' . date('Ymd-Hi') . '.txt"');
    echo $out;
    exit;
}

json_err('type 必须是 visits / comments / all');
