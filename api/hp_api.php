<?php
/**
 * 蜜罐数据 API（只读出口，供外部看板 / 脚本 / 移动端拉取）
 *
 * GET /api/hp_api.php?secret=...&type=stats
 *     type=stats     汇总（命中/攻击源/分类/24h趋势）
 *     type=profiles  攻击者档案列表（可 limit）
 *     type=timeline  攻击会话时间线
 *     type=lures     最新战果
 *     type=map       攻击源国家分布
 *     type=cowrie    SSH 蜜罐统计
 *     type=stories   AI 叙事（摘要，不含全文）
 *     type=pipeline  管线健康
 *     type=alerts    IoC 高危 IP 清单（纯 IP 列表）
 *
 * 安全设计：
 *   · 必须带 secret（等效面板权限），且过 panel_guard 限速
 *   · 只读、只吐聚合数据，不含任何凭据/令牌/URL 明文细节
 *   · type=alerts 只给 IP+分值，不给攻击手法
 *   · 响应带 no-store + X-Content-Type-Options
 */
require __DIR__ . '/bootstrap.php';
panel_guard();
if (!is_admin()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => false, 'error' => '需要管理员密钥'), JSON_UNESCAPED_UNICODE);
    exit;
}

$type = isset($_GET['type']) ? (string)$_GET['type'] : 'stats';
$limit = isset($_GET['limit']) ? max(1, min(200, (int)$_GET['limit'])) : 50;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function hp_read($p) {
    if (!is_readable($p)) { return array(); }
    $j = json_decode((string) @file_get_contents($p), true);
    return is_array($j) ? $j : array();
}
function hp_lines($p, $tail = 200) {
    $out = array();
    if (!is_readable($p)) { return $out; }
    $lines = @file($p, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) { return $out; }
    foreach (array_slice($lines, -$tail) as $ln) {
        $ln = trim($ln);
        if ($ln === '' || $ln[0] !== '{') { continue; }
        $d = json_decode($ln, true);
        if (is_array($d)) { $out[] = $d; }
    }
    return $out;
}

$BASE = dirname(__DIR__);
$PRIV = $BASE . '/private';
$out = array('ok' => true, 'type' => $type, 'generated' => date('Y-m-d H:i:s'));

switch ($type) {
    case 'stats':
        $st = hp_read($PRIV . '/hp_stats.json');
        $cats = (array)($st['cats'] ?? array());
        arsort($cats);
        $out['summary'] = array(
            'total_hits' => (int)($st['total_hits'] ?? 0),
            'total_ips' => (int)($st['total_ips'] ?? 0),
            'last_24h' => (int)($st['last_24h'] ?? 0),
            'cats' => $cats,
            'methods' => (array)($st['methods'] ?? array()),
            'owner_excluded' => (int)($st['owner_count'] ?? 0),
        );
        $tl = array();
        foreach ((array)($st['timeline'] ?? array()) as $b) {
            $tl[] = array('t' => $b['t'] ?? '', 'c' => (int)($b['c'] ?? 0));
        }
        $out['timeline'] = $tl;
        break;

    case 'profiles':
        $pr = hp_read($PRIV . '/attacker_profiles.json');
        $rows = array();
        foreach (array_slice((array)($pr['profiles'] ?? array()), 0, $limit) as $p) {
            $rows[] = array(
                'ip' => $p['ip'],
                'score' => (int)($p['score'] ?? 0),
                'layers' => array_keys((array)($p['layers'] ?? array())),
                'tech' => array_keys((array)($p['tech'] ?? array())),
                'country' => (string)($p['geo']['country'] ?? ''),
                'ua_family' => (string)($p['ua_family'] ?? ''),
                'rhythm' => (string)($p['rhythm'] ?? ''),
                'first' => (string)($p['first'] ?? ''),
                'last' => (string)($p['last'] ?? ''),
            );
        }
        $out['profiles'] = $rows;
        $out['scanner_clusters'] = count((array)($pr['scanner_clusters'] ?? array()));
        break;

    case 'timeline':
        $rows = hp_lines($PRIV . '/hp_sessions.jsonl', $limit * 3);
        $tl = array();
        foreach (array_slice(array_reverse($rows), 0, $limit) as $d) {
            $tl[] = array(
                'time' => (string)($d['time'] ?? ''),
                'ip' => (string)($d['ip'] ?? ''),
                'stage' => (string)($d['stage'] ?? ''),
                'cmd' => mb_substr((string)($d['cmd'] ?? ''), 0, 120),
            );
        }
        $out['sessions'] = $tl;
        break;

    case 'lures':
        $rows = hp_lines($PRIV . '/hp_lures.jsonl', $limit * 3);
        $ls = array();
        foreach (array_slice(array_reverse($rows), 0, $limit) as $d) {
            $ls[] = array(
                'time' => (string)($d['time'] ?? ''),
                'ip' => (string)($d['ip'] ?? ''),
                'type' => (string)($d['type'] ?? ''),
                'path' => mb_substr((string)($d['path'] ?? $d['url'] ?? $d['file'] ?? ''), 0, 120),
            );
        }
        $out['lures'] = $ls;
        break;

    case 'map':
        $amap = array();
        foreach ((array)($st['countries'] ?? array()) as $k => $v) {
            $amap[$k] = (int)$v;
        }
        if (!$amap) {
            /* 从 stats 的 ips 里聚合 */
            foreach ((array)hp_read($PRIV . '/hp_stats.json')['ips'] ?? array() as $ip) {
                $c = trim((string)($ip['geo_country'] ?? ''));
                if ($c === '' || !empty($ip['is_owner'])) { continue; }
                $amap[$c] = ($amap[$c] ?? 0) + (int)($ip['hits'] ?? 0);
            }
        }
        arsort($amap);
        $out['countries'] = $amap;
        break;

    case 'cowrie':
        $cw = hp_read($PRIV . '/cowrie_stats.json');
        $out['cowrie'] = array(
            'port' => 2222,
            'ips' => (int)($cw['total_ips'] ?? 0),
            'success' => (int)($cw['total_success'] ?? 0),
            'commands' => (int)($cw['total_cmds'] ?? 0),
            'top' => array_slice((array)($cw['ips'] ?? array()), 0, $limit),
        );
        break;

    case 'stories':
        $sg = hp_read($PRIV . '/attacker_stories.json');
        $rows = array();
        foreach (array_slice((array)$sg, 0, $limit, true) as $ip => $s) {
            $rows[] = array(
                'ip' => $ip,
                'time' => (string)($s['time'] ?? ''),
                'events' => (int)($s['events'] ?? 0),
                'model' => (string)($s['model'] ?? ''),
                'summary' => mb_substr((string)($s['story'] ?? ''), 0, 300),
            );
        }
        $out['stories'] = $rows;
        break;

    case 'pipeline':
        $pl = hp_read($PRIV . '/pipeline.json');
        $out['pipeline'] = array(
            'healthy' => !empty($pl['healthy']),
            'ok_count' => (int)($pl['ok_count'] ?? 0),
            'total' => (int)($pl['total'] ?? 0),
            'fails' => array_slice((array)($pl['fails'] ?? array()), 0, 10),
        );
        break;

    case 'scan':
        $sb = hp_read($PRIV . '/scan_behavior.json');
        $out['analyzed'] = (int)($sb['ips_analyzed'] ?? 0);
        $out['verdicts'] = (array)($sb['verdicts'] ?? array());
        $out['risks'] = (array)($sb['risks'] ?? array());
        $rows = array();
        foreach (array_slice((array)($sb['profiles'] ?? array()), 0, $limit) as $p) {
            $rows[] = array('ip' => $p['ip'], 'verdict' => $p['verdict'], 'risk' => $p['risk'],
                            'hits' => (int)$p['hits'], 'focus' => $p['family_focus'],
                            'seq' => $p['seq_ratio'], 'ua_stable' => $p['ua_stability']);
        }
        $out['profiles'] = $rows;
        break;

    case 'decoy':
        $de = hp_read($PRIV . '/decoy_entropy.json');
        $out['total_hits'] = (int)($de['total_hits'] ?? 0);
        $out['matrix'] = (array)($de['matrix'] ?? array());
        $out['entropy_leaders'] = array_slice((array)($de['entropy_leaders'] ?? array()), 0, $limit);
        break;

    case 'paths':
        $pt = hp_read($PRIV . '/attacker_paths.json');
        $out['ips'] = (int)($pt['ips'] ?? 0);
        $out['playbooks'] = array_slice((array)($pt['playbooks'] ?? array()), 0, $limit);
        $out['pivots'] = array_slice((array)($pt['pivots'] ?? array()), 0, $limit);
        $out['journeys'] = array_slice((array)($pt['journeys'] ?? array()), 0, $limit);
        $out['depth_hist'] = (array)($pt['depth_hist'] ?? array());
        break;

    case 'cross':
        $cr = hp_read($PRIV . '/cross_layer.json');
        $out['web_ips'] = (int)($cr['web_ips'] ?? 0);
        $out['ssh_ips'] = (int)($cr['ssh_ips'] ?? 0);
        $out['chain_used_count'] = (int)($cr['chain_used_count'] ?? 0);
        $out['both'] = array_slice((array)($cr['both'] ?? array()), 0, $limit);
        break;

    case 'alerts':
        $pr = hp_read($PRIV . '/attacker_profiles.json');
        $ips = array();
        foreach ((array)($pr['profiles'] ?? array()) as $p) {
            if ((int)($p['score'] ?? 0) < 80) { continue; }
            if (!empty($p['owner'])) { continue; }
            $ips[] = array('ip' => $p['ip'], 'score' => (int)$p['score']);
        }
        $out['alerts'] = $ips;
        $out['count'] = count($ips);
        break;

    default:
        http_response_code(400);
        $out = array('ok' => false, 'error' => 'type 必须是 stats/profiles/timeline/lures/map/cowrie/stories/pipeline/alerts/scan/decoy/paths/cross');
        break;
}

echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
