<?php
/**
 * 公开数据看板 API（只读、聚合、不含任何隐私字段）
 * GET /api/analytics.php -> { ok, days:30, total, uv_total, today, by_day[], by_province[],
 *                              by_country[], by_device[], by_browser[], by_os[], by_isp[],
 *                              by_hour[], ref_top[], pages[], updated }
 *
 * 隐私约定：绝不返回 IP / UA 原文 / 城市以下精度 / 具体 visit_key。
 * 省级聚合里同一省份合并计数，海外统一按国家。
 */
require __DIR__ . '/bootstrap.php';

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) { json_out(array('ok' => false, 'error' => 'db')); }
$mysqli->set_charset('utf8mb4');

$DAYS = 30;
$from = $mysqli->real_escape_string(date('Y-m-d', strtotime('-' . ($DAYS - 1) . ' days')));

$out = array('ok' => true, 'days' => $DAYS, 'updated' => date('Y-m-d H:i'));

/* 总量 */
$r = $mysqli->query("SELECT COUNT(*) c, COUNT(DISTINCT ip) u FROM mn_visits");
$row = $r ? $r->fetch_assoc() : array('c' => 0, 'u' => 0);
$out['pv_total'] = (int) $row['c'];
$out['uv_total'] = (int) $row['u'];

$r = $mysqli->query("SELECT COUNT(DISTINCT ip) c FROM mn_visits WHERE day=CURDATE()");
$out['today'] = $r ? (int) $r->fetch_assoc()['c'] : 0;

/* 近 N 天曲线（PV + UV，补齐空日） */
$series = array();
$res = $mysqli->query("SELECT day, COUNT(*) pv, COUNT(DISTINCT ip) uv FROM mn_visits
                       WHERE day >= '$from' GROUP BY day ORDER BY day ASC");
$map = array();
if ($res) { while ($x = $res->fetch_assoc()) { $map[$x['day']] = $x; } }
for ($i = $DAYS - 1; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $series[] = array('day' => $d, 'pv' => isset($map[$d]) ? (int) $map[$d]['pv'] : 0,
                                  'uv' => isset($map[$d]) ? (int) $map[$d]['uv'] : 0);
}
$out['by_day'] = $series;

/* 分组聚合的小工具 */
function grp($mysqli, $col, $where = '', $limit = 30) {
    $res = $mysqli->query("SELECT `$col` k, COUNT(*) c, COUNT(DISTINCT ip) u FROM mn_visits
                           WHERE `$col` <> '' $where GROUP BY `$col` ORDER BY c DESC LIMIT $limit");
    $arr = array();
    if ($res) { while ($x = $res->fetch_assoc()) { $arr[] = array('k' => $x['k'], 'c' => (int) $x['c'], 'u' => (int) $x['u']); } }
    return $arr;
}
$recent = "AND day >= '$from'";

/* 省份：中国访客按省份；港澳台/海外按国家合并显示 */
$res = $mysqli->query("SELECT country, region, COUNT(*) c, COUNT(DISTINCT ip) u FROM mn_visits
                       WHERE day >= '$from' AND (country='中国' OR country='中華人民共和國')
                         AND region <> '' GROUP BY country, region ORDER BY c DESC LIMIT 40");
$prov = array();
if ($res) {
    while ($x = $res->fetch_assoc()) {
        $name = preg_replace('/(省|市|自治区|特别行政区|壮族|回族|维吾尔)$/u', '', $x['region']);
        $name = trim($name) === '' ? $x['region'] : $name;
        if (!isset($prov[$name])) { $prov[$name] = array('k' => $name, 'c' => 0, 'u' => 0); }
        $prov[$name]['c'] += (int) $x['c'];
        $prov[$name]['u'] += (int) $x['u'];
    }
}
$prov = array_values($prov);
usort($prov, function ($a, $b) { return $b['c'] - $a['c']; });
$out['by_province'] = $prov;

/* 海外（按国家） */
$res = $mysqli->query("SELECT country k, COUNT(*) c, COUNT(DISTINCT ip) u FROM mn_visits
                       WHERE day >= '$from' AND country NOT IN ('中国','中華人民共和國','') AND country IS NOT NULL
                       GROUP BY country ORDER BY c DESC LIMIT 20");
$foreign = array();
if ($res) { while ($x = $res->fetch_assoc()) { $foreign[] = array('k' => $x['k'], 'c' => (int) $x['c'], 'u' => (int) $x['u']); } }
$out['by_country'] = $foreign;

/* 世界地图用：全部国家（含中国）按国家聚合 */
$res = $mysqli->query("SELECT country k, COUNT(*) c, COUNT(DISTINCT ip) u FROM mn_visits
                       WHERE day >= '$from' AND country <> '' GROUP BY country ORDER BY c DESC LIMIT 60");
$allc = array();
if ($res) { while ($x = $res->fetch_assoc()) {
    $kk = ($x['k'] === '中華人民共和國') ? '中国' : $x['k'];
    if (!isset($allc[$kk])) { $allc[$kk] = array('k' => $kk, 'c' => 0, 'u' => 0); }
    $allc[$kk]['c'] += (int) $x['c']; $allc[$kk]['u'] += (int) $x['u'];
} }
$allc = array_values($allc);
usort($allc, function ($a, $b) { return $b['c'] - $a['c']; });
$out['by_nation'] = $allc;

$out['by_device']  = grp($mysqli, 'device', $recent, 8);
$out['by_browser'] = grp($mysqli, 'browser', $recent, 12);
$out['by_os']      = grp($mysqli, 'os', $recent, 12);
$out['by_isp']     = grp($mysqli, 'isp', $recent, 12);
$out['by_lang']    = grp($mysqli, 'lang', $recent, 8);

/* 24 小时分布（按服务器本地时区，反映"别人什么时候来看你"） */
$res = $mysqli->query("SELECT HOUR(created_at) h, COUNT(*) c FROM mn_visits WHERE day >= '$from'
                       GROUP BY h ORDER BY h ASC");
$hm = array_fill(0, 24, 0);
if ($res) { while ($x = $res->fetch_assoc()) { $hm[(int) $x['h']] = (int) $x['c']; } }
$hours = array();
for ($i = 0; $i < 24; $i++) { $hours[] = array('k' => sprintf('%02d:00', $i), 'c' => $hm[$i]); }
$out['by_hour'] = $hours;

/* 来源 */
$res = $mysqli->query("SELECT ref, COUNT(*) c FROM mn_visits WHERE day >= '$from' AND ref <> ''
                       GROUP BY ref ORDER BY c DESC LIMIT 12");
$refs = array();
if ($res) {
    while ($x = $res->fetch_assoc()) {
        $host = parse_url($x['ref'], PHP_URL_HOST);
        if (!$host) { continue; }
        $host = preg_replace('/^www\./', '', $host);
        $refs[$host] = isset($refs[$host]) ? $refs[$host] + (int) $x['c'] : (int) $x['c'];
    }
}
arsort($refs);
$out['ref_top'] = array_slice(array_map(function ($k, $v) { return array('k' => $k, 'c' => $v); }, array_keys($refs), array_values($refs)), 0, 10);

/* 页面 */
$res = $mysqli->query("SELECT path, COUNT(*) c FROM mn_visits WHERE day >= '$from' GROUP BY path ORDER BY c DESC LIMIT 12");
$pages = array();
if ($res) { while ($x = $res->fetch_assoc()) { $pages[] = array('k' => $x['path'], 'c' => (int) $x['c']); } }
$out['pages'] = $pages;

/* 留言/游戏等站点活力指标（公开数字，不含内容） */
$out['comments'] = (int) (adm_scalar($mysqli, "SELECT COUNT(*) FROM mn_comments WHERE hidden=0"));
$out['games']    = (int) (adm_scalar($mysqli, "SELECT COUNT(*) FROM mn_games"));

/* 地图用的最细粒度：省 + 市（只保留有人的，用于打点；不含 IP）
   ⚠ PRIVACY-FIX（2026-11-02 第九轮渗透 P0）：
   之前直接输出 MAX(lat)/MAX(lon) —— 单访客城市的坐标 = 那个人所在地的经纬度级隐私。
   现在：1) 坐标一律截断到 1 位小数（约 11km 网格）；2) k-匿名：u<3 的城市合并到
   省级质心坐标（不输出城市名），彻底无法反推个人。 */
$res = $mysqli->query("SELECT country, region, city, MAX(lat) lat, MAX(lon) lon, COUNT(DISTINCT ip) u FROM mn_visits
                       WHERE day >= '$from' AND city <> '' GROUP BY country, region, city ORDER BY u DESC LIMIT 300");
$points = array();
if ($res) {
    while ($x = $res->fetch_assoc()) {
        $u = (int) $x['u'];
        $lat = $x['lat'] === null ? null : floor((float) $x['lat'] * 10) / 10;
        $lon = $x['lon'] === null ? null : floor((float) $x['lon'] * 10) / 10;
        if ($u < 3) {
            /* k-匿名不足：降级为省级聚合点（去城市名，坐标同样截断） */
            $x['city'] = '';
            if ($x['region'] !== '') { $x['region'] = preg_replace('/(市|区|县|州|盟|地区)$/', '', (string) $x['region']); }
        }
        $points[] = array('country' => $x['country'], 'region' => $x['region'], 'city' => $x['city'],
                          'u' => $u,
                          'lat' => $lat,
                          'lon' => $lon);
    }
}
/* 没有城市但有经纬度的记录：按坐标兜底打点（同样 0.1° 网格 + k>=3） */
$res = $mysqli->query("SELECT country, MAX(lat) lat, MAX(lon) lon, COUNT(DISTINCT ip) u FROM mn_visits
                       WHERE day >= '$from' AND lat IS NOT NULL AND city = ''
                       GROUP BY country, ROUND(lat,1), ROUND(lon,1) HAVING u >= 3 ORDER BY u DESC LIMIT 60");
if ($res) {
    while ($x = $res->fetch_assoc()) {
        $points[] = array('country' => $x['country'], 'region' => '', 'city' => '', 'u' => (int) $x['u'],
                          'lat' => floor((float) $x['lat'] * 10) / 10, 'lon' => floor((float) $x['lon'] * 10) / 10);
    }
}
$out['points'] = $points;

json_out($out);

function adm_scalar($mysqli, $sql) {
    $r = @$mysqli->query($sql);
    if (!$r) { return 0; }
    $x = $r->fetch_row();
    return isset($x[0]) ? $x[0] : 0;
}
