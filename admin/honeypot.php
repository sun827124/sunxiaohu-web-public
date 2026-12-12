<?php
/**
 * 后台 · 蜜罐与扫描监控 v2
 * 三层信息：① AI 中文解读报告 ② 逐 IP 意图画像（知识库） ③ 取证级原始日志检索
 *
 * HP-AI-MULTI v2（2026-11-01）：AI 供应商可切换（阿里云百炼 / DeepSeek），
 * 模型清单与 /opt/honeypot/ai_report.py 的 PROVIDERS 同源 —— 由
 * `python3 ai_report.py --dump-providers` 生成 private/ai_providers.json，本页只读它，
 * 避免两处各写一份模型名导致后台选了个实际调不通的模型。
 */
require __DIR__ . '/page_head.php';

$BASE = dirname(__DIR__);
$CFG  = $BASE . '/private/hp_config.json';
$AIC  = $BASE . '/private/ai_config.json';
$PROV_F = $BASE . '/private/ai_providers.json';
$MODELS_F = $BASE . '/private/ai_models_state.json';
$KEY_DIR = $BASE . '/private';

/* 兜底表：ai_providers.json 缺失/损坏时后台仍可用（真值以 Python 那份为准） */
$PROV_FALLBACK = array(
    'aliyun'   => array('cn' => '阿里云百炼', 'default_model' => 'qwen-plus',
                        'key_file' => 'ai_key_aliyun.txt',
                        'models' => array('qwen-plus' => 'qwen-plus（均衡·推荐）')),
    'deepseek' => array('cn' => 'DeepSeek', 'default_model' => 'deepseek-chat',
                        'key_file' => 'ai_key_deepseek.txt',
                        'models' => array('deepseek-chat' => 'deepseek-chat（快·推荐）')),
);
$PROV = $PROV_FALLBACK;
if (is_readable($PROV_F)) {
    $j = json_decode((string) @file_get_contents($PROV_F), true);
    if (is_array($j) && !empty($j)) { $PROV = $j; }
}

$cfg = array('ban_enabled' => false, 'ban_min_hits' => 8, 'ban_window_min' => 10, 'ban_hours' => 24,
             'alert_enabled' => true, 'alert_min_unique_paths' => 6, 'alert_cooldown_hours' => 6, 'keep_days' => 30);
if (is_readable($CFG)) { $j = json_decode((string) @file_get_contents($CFG), true); if (is_array($j)) { $cfg = array_merge($cfg, $j); } }
$aic = array('enabled' => true, 'provider' => 'aliyun', 'model' => 'qwen-plus', 'min_interval_h' => 6, 'max_tokens' => 1100);
if (is_readable($AIC)) { $j = json_decode((string) @file_get_contents($AIC), true); if (is_array($j)) { $aic = array_merge($aic, $j); } }
if (!isset($PROV[$aic['provider']])) { $aic['provider'] = 'aliyun'; }
$cur_prov = $PROV[$aic['provider']];
if (!isset($cur_prov['models'][$aic['model']])) { $aic['model'] = $cur_prov['default_model']; }

/** 密钥文件：只回显掩码，绝不把明文写进 HTML。key_files 与 ai_report.py 的 PROVIDERS 一致 */
function ai_key_mask($dir, $prov) {
    $files = !empty($prov['key_files']) ? (array) $prov['key_files'] : array($prov['key_file']);
    foreach ($files as $fn) {
        $fp = $dir . '/' . $fn;
        if (!is_readable($fp)) { continue; }
        $k = trim((string) @file_get_contents($fp));
        if ($k === '') { continue; }
        $len = strlen($k);
        $shown = $len <= 12 ? substr($k, 0, 3) . '***' : substr($k, 0, 6) . '…' . substr($k, -4);
        return array('set' => true, 'mask' => $shown, 'len' => $len, 'file' => $fn);
    }
    return array('set' => false, 'mask' => '', 'len' => 0, 'file' => $files[0]);
}

$flash = '';
$aik = ai_key_mask($KEY_DIR, $cur_prov);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $a = $_POST['a'] ?? '';
    if ($a === 'config') {
        $cfg['ban_enabled'] = !empty($_POST['ban_enabled']);
        $cfg['ban_min_hits'] = max(2, (int) ($_POST['ban_min_hits'] ?? 8));
        $cfg['ban_window_min'] = max(1, (int) ($_POST['ban_window_min'] ?? 10));
        $cfg['ban_hours'] = max(1, (int) ($_POST['ban_hours'] ?? 24));
        $cfg['alert_enabled'] = !empty($_POST['alert_enabled']);
        $cfg['alert_min_unique_paths'] = max(2, (int) ($_POST['alert_min_unique_paths'] ?? 6));
        $cfg['keep_days'] = max(7, (int) ($_POST['keep_days'] ?? 30));
        @file_put_contents($CFG, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($CFG, 0640);
        $flash = '设置已保存';
    } elseif ($a === 'aiconfig') {
        $pn = (string) ($_POST['ai_provider'] ?? '');
        if (!isset($PROV[$pn])) { $pn = 'aliyun'; }
        $aic['provider'] = $pn;
        $allowed = array_keys($PROV[$pn]['models']);
        $want = (string) ($_POST['ai_model'] ?? '');
        $aic['model'] = in_array($want, $allowed, true) ? $want : $PROV[$pn]['default_model'];
        $aic['enabled'] = !empty($_POST['ai_enabled']);
        $aic['min_interval_h'] = max(1, (int) ($_POST['ai_interval'] ?? 6));
        $aic['max_tokens'] = max(300, min(3000, (int) ($_POST['ai_tokens'] ?? 1100)));
        @file_put_contents($AIC, json_encode($aic, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($AIC, 0640);
        $flash = 'AI 设置已保存：' . $PROV[$pn]['cn'] . ' / ' . $aic['model'];
    } elseif ($a === 'aikey') {
        $pn = (string) ($_POST['ai_provider'] ?? '');
        if (!isset($PROV[$pn])) { $pn = 'aliyun'; }
        $k = trim((string) ($_POST['ai_key'] ?? ''));
        if ($k === '') {
            $flash = '密钥为空，未做任何修改';
        } elseif (strlen($k) < 12 || !preg_match('/^[A-Za-z0-9._\-]+$/', $k)) {
            $flash = '密钥格式不对（应为 sk- 开头的 API-KEY，不含空格换行）';
        } else {
            $fp = $KEY_DIR . '/' . $PROV[$pn]['key_file'];
            @file_put_contents($fp, $k . "\n");
            @chmod($fp, 0660);          // www:www-data 组可写：本页面要能改，公网被 nginx 拒绝
            @chown($fp, 'www'); @chgrp($fp, 'www-data');
            $flash = $PROV[$pn]['cn'] . ' 密钥已保存（' . strlen($k) . ' 位）';
        }
    } elseif ($a === 'aitest') {
        $pn = (string) ($_POST['ai_provider'] ?? $aic['provider']);
        if (!isset($PROV[$pn])) { $pn = $aic['provider']; }
        $md = (string) ($_POST['ai_model'] ?? $aic['model']);
        $out = array(); $rc = 1;
        exec('cd /opt/honeypot && timeout 60 /usr/bin/python3 ai_report.py --test --provider '
             . escapeshellarg($pn) . ' --model ' . escapeshellarg($md) . ' 2>&1', $out, $rc);
        $txt = trim(implode("\n", $out));
        $flash = (strpos($txt, 'TEST OK') === 0) ? ('✓ ' . mb_substr($txt, 9)) : ('✗ ' . (mb_substr($txt, 9) ?: '自检无输出（rc=' . $rc . '）'));
    } elseif ($a === 'aiprobe') {
        $pn = (string) ($_POST['ai_provider'] ?? $aic['provider']);
        if (!isset($PROV[$pn])) { $pn = $aic['provider']; }
        $out = array(); $rc = 1;
        exec('cd /opt/honeypot && timeout 90 /usr/bin/python3 ai_report.py --probe --all --provider '
             . escapeshellarg($pn) . ' 2>&1', $out, $rc);
        $txt = trim(implode("\n", $out));
        $flash = '模型体检完成（' . $PROV[$pn]['cn'] . '）：' . preg_replace('/\s+/', ' ', mb_substr($txt, 0, 300));
    } elseif ($a === 'aigen') {
        $out = array(); $rc = 1;
        exec('cd /opt/honeypot && timeout 180 /usr/bin/python3 ai_report.py --force 2>&1', $out, $rc);
        $txt = trim(implode("\n", $out));
        $flash = (strpos($txt, '执行: True') !== false || strpos($txt, '执行: true') !== false)
               ? ('AI 报告已重新生成' . (mb_strpos($txt, '（已回退模型') !== false ? '（主模型不可用，已自动回退）' : ''))
               : ('AI 生成未成功：' . mb_substr($txt, 0, 200));
    } elseif ($a === 'ban') {
        $ip = trim((string) ($_POST['ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $f = $BASE . '/private/hp_banq.jsonl';
            @file_put_contents($f, json_encode(array('op' => 'add', 'ip' => $ip, 'hours' => max(1, (int) ($_POST['hours'] ?? 24))), JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            @chmod($f, 0660);
            $flash = "已提交封禁 {$ip}（约 1 分钟内生效，仅影响 80/443）";
        } else { $flash = 'IP 格式不正确（仅支持 IPv4）'; }
    } elseif ($a === 'unban') {
        $ip = trim((string) ($_POST['ip'] ?? ''));
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $f = $BASE . '/private/hp_banq.jsonl';
            @file_put_contents($f, json_encode(array('op' => 'del', 'ip' => $ip), JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            @chmod($f, 0660);
            $flash = "已提交解封 {$ip}";
        }
    }
}

$stats = array();
if (is_readable($BASE . '/private/hp_stats.json')) {
    $stats = json_decode((string) @file_get_contents($BASE . '/private/hp_stats.json'), true) ?: array();
}
$ai = array();
if (is_readable($BASE . '/private/hp_ai_report.json')) {
    $ai = json_decode((string) @file_get_contents($BASE . '/private/hp_ai_report.json'), true) ?: array();
}
/* 模型体检状态（每次生成前由 ai_report.py 自动刷新） */
$mstate = array();
if (is_readable($MODELS_F)) {
    $mstate = json_decode((string) @file_get_contents($MODELS_F), true) ?: array();
}
$probe_meta = isset($mstate['_last_probe']) && is_array($mstate['_last_probe']) ? $mstate['_last_probe'] : array();
$probe_rows = array();
foreach ($cur_prov['models'] as $mk => $mv) {
    $r = isset($mstate[$aic['provider'] . '/' . $mk]) && is_array($mstate[$aic['provider'] . '/' . $mk])
        ? $mstate[$aic['provider'] . '/' . $mk] : array();
    $probe_rows[] = array('model' => $mk, 'label' => $mv, 'status' => $r['status'] ?? '',
        'ms' => $r['ms'] ?? 0, 'note' => $r['note'] ?? '', 'at' => $r['at'] ?? '', 'skipped' => !empty($r['skipped']));
}
$PROBE_CN = array('ok' => array('可用', '#15803d', '#f0fdf4'), 'rate_limit' => array('限流', '#b45309', '#fffbeb'),
    'empty' => array('正文为空', '#6b7280', '#f3f4f6'), 'not_found' => array('模型不存在', '#6b7280', '#f3f4f6'),
    'auth' => array('密钥无效', '#b91c1c', '#fef2f2'), 'server_error' => array('对端故障', '#b45309', '#fffbeb'),
    'network' => array('网络异常', '#b45309', '#fffbeb'));
$CAT_CN = array('wordpress' => 'WordPress', 'admin_panel' => '后台面板', 'secret' => '密钥泄露', 'repo' => '代码仓库',
    'backup' => '备份文件', 'webshell' => 'Webshell', 'phpinfo' => 'phpinfo', 'app_vuln' => '应用漏洞',
    'install' => '安装页', 'server_enum' => '服务探测', 'probe' => '其它探测', 'exchange' => 'Exchange邮箱',
    'infra_panel' => '运维面板', 'cn_oa' => '国产OA', 'iot' => '路由器/IoT', 'upload_vuln' => '上传组件');

/* ===== 蜜罐增强数据（2026-11-02）：规则外扫描 / 攻击链 / 金丝雀 ===== */
$SCAN404_F = $BASE . '/private/scan404.json';
$CHAIN_F   = $BASE . '/private/hp_chain.json';
$CANARY_F  = $BASE . '/private/canary.json';
/* ===== 金丝雀外泄告警（2026-11-02）===== */
$CANARY_HIST_F = $BASE . '/private/canary_alerts.json';
$canaryAlerts  = is_readable($CANARY_HIST_F) ? (json_decode((string) @file_get_contents($CANARY_HIST_F), true) ?: array()) : array();
if (!is_array($canaryAlerts)) { $canaryAlerts = array(); }
$canaryHits = count($canaryAlerts);
/* ===== 攻击会话时间线（2026-11-02，借鉴 Cowrie 会话视图）===== */
$SESSLOG_F = $BASE . '/private/hp_sessions.jsonl';
$sessions = array();
if (is_readable($SESSLOG_F)) {
    $raw = (string) @file_get_contents($SESSLOG_F);
    $lines = array_slice(explode("\n", trim($raw)), -3000);   /* 只取最近 3000 条动作 */
    foreach ($lines as $ln) {
        $ln = trim($ln);
        if ($ln === '' || $ln[0] !== '{') { continue; }
        $d = json_decode($ln, true);
        if (!is_array($d) || empty($d['session'])) { continue; }
        $sid = $d['session'];
        if (!isset($sessions[$sid])) {
            $sessions[$sid] = array('session' => $sid, 'ip' => $d['ip'], 'ua' => $d['ua'],
                                    'first' => $d['time'], 'last' => $d['time'],
                                    'n' => 0, 'stages' => array(), 'steps' => array());
        }
        $s = &$sessions[$sid];
        $s['n']++;
        $s['last'] = $d['time'];
        $stg = (string) $d['stage'];
        $s['stages'][$stg] = isset($s['stages'][$stg]) ? $s['stages'][$stg] + 1 : 1;
        /* 提取该动作最有情报价值的一个字段做摘要 */
        $detail = '';
        foreach (array('cmd', 'query', 'password', 'injected', 'file', 'filename', 'q', 'sql', 'host', 'id') as $fk) {
            if (!empty($d[$fk]) && is_string($d[$fk])) { $detail = $fk . '=' . mb_substr($d[$fk], 0, 60); break; }
        }
        if (count($s['steps']) < 40) {
            $s['steps'][] = array('t' => $d['time'], 'stage' => $stg, 'uri' => $d['uri'], 'detail' => $detail);
        }
        unset($s);
    }
    uasort($sessions, function ($a, $b) { return strcmp($b['last'], $a['last']); });
    $sessions = array_slice($sessions, 0, 15, true);
}
/* 高危险 stage（渗透成功类） */
/* ===== 诱饵战果（v5 引擎的 hp_lures.jsonl 聚合）===== */
$LURES_F = $BASE . '/private/hp_lures.jsonl';
$lures = array('n' => 0, 'types' => array(), 'pwds' => array(), 'cmds' => array(),
               'urls' => array(), 'recent' => array(), 'ips' => array());
if (is_readable($LURES_F)) {
    $rawl = (string) @file_get_contents($LURES_F);
    $llines = array_slice(explode("\n", trim($rawl)), -2000);
    foreach ($llines as $ll) {
        $ll = trim($ll);
        if ($ll === '' || $ll[0] !== '{') { continue; }
        $d = json_decode($ll, true);
        if (!is_array($d)) { continue; }
        $lures['n']++;
        $ty = (string) ($d['type'] ?? '?');
        $lures['types'][$ty] = isset($lures['types'][$ty]) ? $lures['types'][$ty] + 1 : 1;
        if (!empty($d['ip'])) { $lures['ips'][$d['ip']] = true; }
        if (!empty($d['password']) && in_array($ty, array('wp_brute','panel_brute','shell_login'), true)) {
            $key = $ty . '|' . $d['password'];
            $lures['pwds'][$key] = isset($lures['pwds'][$key]) ? $lures['pwds'][$key] + 1 : 1;
        }
        if (!empty($d['cmd'])) { $lures['cmds'][] = $d; }
        foreach ((array) ($d['attacker_urls'] ?? array()) as $au) { $lures['urls'][$au] = true; }
        if (count($lures['recent']) < 14) { array_unshift($lures['recent'], $d); }
    }
    arsort($lures['pwds']);
}
/* ===== 抓到的攻击者样本（sample_fetcher.py 输出）===== */
$SMP_F = $BASE . '/private/samples.json';
$smp = is_readable($SMP_F) ? (json_decode((string) @file_get_contents($SMP_F), true) ?: array()) : array();
if (!is_array($smp)) { $smp = array(); }

/* ===== 新面孔/持续盯梢（attacker_trend.py 输出）===== */
$TRD_F = $BASE . '/private/attacker_trend.json';
$trd = is_readable($TRD_F) ? (json_decode((string) @file_get_contents($TRD_F), true) ?: array()) : array();
if (!is_array($trd)) { $trd = array(); }

/* ===== Web↔SSH 跨层联动（cross_layer.py 输出）===== */
$CRS_F = $BASE . '/private/cross_layer.json';
$crs = is_readable($CRS_F) ? (json_decode((string) @file_get_contents($CRS_F), true) ?: array()) : array();
if (!is_array($crs)) { $crs = array(); }

/* ===== 攻击者路径画像（attacker_paths.py 输出）===== */
$PTH_F = $BASE . '/private/attacker_paths.json';
$pth = is_readable($PTH_F) ? (json_decode((string) @file_get_contents($PTH_F), true) ?: array()) : array();
if (!is_array($pth)) { $pth = array(); }

/* ===== 扫描策略画像（scan_behavior.py 输出）===== */
$SBH_F = $BASE . '/private/scan_behavior.json';
$sbh = is_readable($SBH_F) ? (json_decode((string) @file_get_contents($SBH_F), true) ?: array()) : array();
if (!is_array($sbh)) { $sbh = array(); }
/* ===== 诱饵暴露熵（decoy_random.py 输出）===== */
$DCE_F = $BASE . '/private/decoy_entropy.json';
$dce = is_readable($DCE_F) ? (json_decode((string) @file_get_contents($DCE_F), true) ?: array()) : array();
if (!is_array($dce)) { $dce = array(); }

/* ===== 访客 vs 攻击者（visitor_split.py 输出）===== */
$VIS_F = $BASE . '/private/visitor_split.json';
$vis = is_readable($VIS_F) ? (json_decode((string) @file_get_contents($VIS_F), true) ?: array()) : array();
if (!is_array($vis)) { $vis = array(); }

/* ===== 访客 vs 攻击者（visitor_split.py 输出）===== */
$VIS_F = $BASE . '/private/visitor_split.json';
$vis = is_readable($VIS_F) ? (json_decode((string) @file_get_contents($VIS_F), true) ?: array()) : array();
if (!is_array($vis)) { $vis = array(); }

/* ===== 攻击者档案（attacker_profile.py 输出）===== */
$PRF_F = $BASE . '/private/attacker_profiles.json';
$prf = is_readable($PRF_F) ? (json_decode((string) @file_get_contents($PRF_F), true) ?: array()) : array();
if (!is_array($prf)) { $prf = array(); }

/* ===== 攻击者档案（attacker_profile.py 输出）===== */

$prf = is_readable($PRF_F) ? (json_decode((string) @file_get_contents($PRF_F), true) ?: array()) : array();
if (!is_array($prf)) { $prf = array(); }

/* ===== Cowrie SSH 蜜罐（2222/tcp）===== */
$CW_F = $BASE . '/private/cowrie_stats.json';
$cw = is_readable($CW_F) ? (json_decode((string) @file_get_contents($CW_F), true) ?: array()) : array();
$SSHINTENT_F = $BASE . '/private/ssh_intent.json';
$sshint = is_readable($SSHINTENT_F) ? (json_decode((string) @file_get_contents($SSHINTENT_F), true) ?: array()) : array();
if (!is_array($sshint)) { $sshint = array(); }
/* ===== AI 审核 + 受控执行（hp_exec_stats.py，cron 每2分钟）===== */
$HPEXEC_F = $BASE . '/private/hp_exec_stats.json';
$hpexec = is_readable($HPEXEC_F) ? (json_decode((string) @file_get_contents($HPEXEC_F), true) ?: array()) : array();
if (!is_array($hpexec)) { $hpexec = array(); }

/* ===== 高交互态势（honeypot_rich.py 只读全量重建，cron 每5分钟）===== */
$RICH_F = $BASE . '/private/honeypot_rich.json';
$rich = is_readable($RICH_F) ? (json_decode((string) @file_get_contents($RICH_F), true) ?: array()) : array();
if (!is_array($rich)) { $rich = array(); }
$CWSAMPLE_F = $BASE . '/private/cowrie_samples.json';
$cwsamp = is_readable($CWSAMPLE_F) ? (json_decode((string) @file_get_contents($CWSAMPLE_F), true) ?: array()) : array();
if (!is_array($cwsamp)) { $cwsamp = array(); }

/* ===== Cowrie tty 会话回放（cowrie_tty.py 输出）===== */
$TTY_F = $BASE . '/private/cowrie_tty.json';
$tty = is_readable($TTY_F) ? (json_decode((string) @file_get_contents($TTY_F), true) ?: array()) : array();
if (!is_array($tty)) { $tty = array(); }
if (isset($_GET['ttyplay'])) {
    $want = preg_replace('/[^a-f0-9]/', '', (string)$_GET['ttyplay']);
    $found = array('ok' => false);
    if ($want !== '') {
        foreach ((array)($tty['sessions'] ?? array()) as $ss) {
            if (strpos((string)($ss['sid'] ?? ''), $want) === 0) { $found = $ss; break; }
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($found, JSON_UNESCAPED_UNICODE);
    exit;
}


/* ===== 攻击者 AI 叙事（attacker_story.py 输出）===== */
$STORIES_F = $BASE . '/private/attacker_stories.json';
$stories = is_readable($STORIES_F) ? (json_decode((string) @file_get_contents($STORIES_F), true) ?: array()) : array();
if (!is_array($stories)) { $stories = array(); }

/* ===== 攻击源地图数据（按国家聚合 hits）===== */
$amap = array();
foreach (($stats['ips'] ?? array()) as $s) {
    $ct = trim((string) ($s['geo_country'] ?? ''));
    if ($ct === '' || !empty($s['is_owner'])) { continue; }
    if (!isset($amap[$ct])) { $amap[$ct] = 0; }
    $amap[$ct] += (int) ($s['hits'] ?? 0);
}
/* 国名规范化：ip-api 英文 → world.json 的 name */
$GEO_ALIAS = array(
    'United States' => 'United States of America',
    'Hong Kong' => 'China', 'Macau' => 'China', 'Macao' => 'China',
    /* world.json 里朝鲜半岛是 South Korea / North Korea 两个独立多边形，保持原名 */
    'Russia' => 'Russian Federation', 'Vietnam' => 'Vietnam',
    'Iran' => 'Iran (Islamic Republic of)', 'Syria' => 'Syrian Arab Republic',
    'Tanzania' => 'United Republic of Tanzania',
    'Czech Republic' => 'Czechia', 'Bolivia' => 'Bolivia (Plurinational State of)',
    'Venezuela' => 'Venezuela (Bolivarian Republic of)',
    'Dominican Republic' => 'Dominican Rep.',
    'Timor-Leste' => 'Timor Leste', 'Brunei' => 'Brunei Darussalam',
);
$amap2 = array();
foreach ($amap as $ct => $n) {
    $fix = isset($GEO_ALIAS[$ct]) ? $GEO_ALIAS[$ct] : preg_replace('/^The /', '', $ct);
    if (!isset($amap2[$fix])) { $amap2[$fix] = 0; }
    $amap2[$fix] += $n;
}
arsort($amap2);
$amap = $amap2;
$amapJson = json_encode($amap, JSON_UNESCAPED_UNICODE);
$amapTotal = array_sum($amap);
$amapCountries = count($amap);

/* ===== 真实站点攻击取证（rs_logwatch 输出）===== */
$RSW_F = $BASE . '/private/rs_watch.json';
$rsw = is_readable($RSW_F) ? (json_decode((string) @file_get_contents($RSW_F), true) ?: array()) : array();

$DANGER_STAGES = array('login_success', 'sql_exec', 'shell_exec', 'cmdi_exec', 'file_upload',
                       'lateral_ssh', 'lateral_mysql', 'lateral_redis', 'lateral_scan', 'file_read');

$scan404 = is_readable($SCAN404_F) ? (json_decode((string) @file_get_contents($SCAN404_F), true) ?: array()) : array();
$chain   = is_readable($CHAIN_F)   ? (json_decode((string) @file_get_contents($CHAIN_F), true) ?: array()) : array();
$canary  = is_readable($CANARY_F)  ? (json_decode((string) @file_get_contents($CANARY_F), true) ?: array()) : array();

/* 超过封禁阈值但当前未封的 IP（ban_enabled=false 时用于标红提示） */
$overThr = array();
if (empty($cfg['ban_enabled'])) {
    $thr = (int) ($cfg['ban_min_hits'] ?? 8);
    foreach (($stats['ips'] ?? array()) as $s) {
        if (!empty($s['is_owner'])) { continue; }
        if ((int) ($s['hits'] ?? 0) >= $thr) { $overThr[] = $s; }
    }
}


/** 简易 Markdown → HTML（只处理报告用到的子集） */
function hp_md($t) {
    $t = htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
    $t = preg_replace('/^### (.*)$/m', '<h4>\1</h4>', $t);
    $t = preg_replace('/^## (.*)$/m', '<h4>\1</h4>', $t);
    $t = preg_replace('/^# (.*)$/m', '<h3>\1</h3>', $t);
    $t = preg_replace('/\*\*(.+?)\*\*/s', '<b>\1</b>', $t);
    $t = preg_replace('/`([^`\n]+)`/', '<code>\1</code>', $t);
    $t = preg_replace('/^[-*] (.*)$/m', '<li>\1</li>', $t);
    $t = preg_replace('/(<li>.*<\/li>)/s', '<ul>$1</ul>', $t);
    $t = preg_replace('/\n{2,}/', '</p><p>', $t);
    $t = preg_replace('/\n/', '<br>', $t);
    return '<p>' . $t . '</p>';
}
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('蜜罐监控 · 数字名片后台', adm_style_honeypot()); ?>
<p><a class="back" href="index.php">← 返回后台</a> · <a class="back" href="system.php">🖥️ 服务器状态</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'honeypot'; include __DIR__ . '/nav.php'; ?>
<h1>🍯 蜜罐 · 扫描监控</h1>
<p class="sub">假路径诱捕（wp-admin / phpmyadmin / .env / .git / 备份包 / webshell / Exchange / 运维面板…）：
扫描器命中后收到<b>仿真假页面</b>，绝不说破；真实访客完全不受影响。<br>
日志为<b>取证级</b>：完整记录请求方法、路径、查询串、请求头、POST 正文、TLS、我们返回的状态码与耗时。</p>

<?php if ($flash !== ''): ?><div class="flash"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
<?php if (empty($cfg['ban_enabled'])): ?><div class="warn">⚠ <b>自动封禁当前为关闭状态</b>（只记录不拦截）。建议观察 2~3 天，确认统计里没有误伤你自己的记录，再打开开关。</div><?php endif; ?>

<?php if (!empty($ai['text'])): ?>
<div class="ai" data-rt="ai">
  <h2>🤖 AI 威胁解读 <span class="pill"><?= htmlspecialchars(!empty($ai['provider_cn']) ? $ai['provider_cn'] : $cur_prov['cn']) ?></span>
      <span class="pill" style="opacity:.75"><?= htmlspecialchars(!empty($ai['model']) ? $ai['model'] : $aic['model']) ?></span></h2>
  <div class="body"><?php echo hp_md($ai['text']); ?></div>
  <?php if (!empty($ai['switched'])): ?>
  <div class="warn" style="margin-top:8px">↪ 本次发生过模型回退：<?= htmlspecialchars(implode('；', (array) $ai['switched'])) ?></div>
  <?php endif; ?>
  <div class="meta">
    生成于 <?= htmlspecialchars($ai['at']) ?> · 模型 <?= htmlspecialchars($ai['model']) ?>
    · 触发原因：<?= htmlspecialchars($ai['trigger']) ?>
    <?php if (!empty($ai['usage']['total_tokens'])): ?> · tokens <?= (int) $ai['usage']['total_tokens'] ?><?php endif; ?>
    · 覆盖 <?= (int) $ai['coverage']['ips'] ?> 个扫描源 / <?= (int) $ai['coverage']['hits'] ?> 次命中
  </div>
  <?php if (!empty($ai['last_error'])): ?>
  <div class="warn" style="margin-top:8px">⚠ 最近一次生成失败（<?= htmlspecialchars($ai['last_try']) ?>），上面是旧报告：<?= htmlspecialchars($ai['last_error']) ?></div>
  <?php endif; ?>
  <form method="post" class="row">
    <input type="hidden" name="a" value="aigen">
    <button class="am" type="submit">🔄 立即重新生成</button>
    <span class="mut" style="font-size:11.5px">（发现新扫描源时会自动生成；也可手动点，约 10 秒）</span>
  </form>
</div>
<?php else: $aik = ai_key_mask($KEY_DIR, $cur_prov); ?>
<div class="sec" data-keep="1"><h2>🤖 AI 威胁解读</h2>
  <?php if (empty($aik['set'])): ?>
  <p class="empty">还没有配置 <?= htmlspecialchars($cur_prov['cn']) ?> 的 API 密钥，无法生成。请在下方「AI 分析设置」里填入密钥。</p>
  <?php else: ?>
  <p class="empty">尚未生成。首次分析后自动生成，或手动触发：</p>
  <form method="post"><input type="hidden" name="a" value="aigen"><button class="am">立即生成</button></form>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="sec" data-keep="1"><h2>总览</h2>
<div class="grid" data-rt="kpi">
  <div class="kpi"><b><?= (int) ($stats['total_hits'] ?? 0) ?></b><span>累计探测次数</span></div>
  <div class="kpi"><b><?= (int) ($stats['last_24h'] ?? 0) ?></b><span>近 24 小时</span></div>
  <div class="kpi"><b><?= (int) ($stats['total_ips'] ?? 0) ?></b><span>来源 IP 数</span></div>
  <div class="kpi"><b><?= count($stats['banned'] ?? array()) ?></b><span>当前封禁中</span></div>
  <div class="kpi"><b><?= (int) ($stats['owner_count'] ?? 0) ?></b><span>号主白名单 IP</span></div>
</div>
<?php if (!empty($stats['methods'])): ?>
<p class="mut" style="margin:10px 0 0;font-size:12px">请求方法分布：<?php foreach ($stats['methods'] as $k => $v) echo '<span class="tag gray">' . htmlspecialchars($k) . ' ×' . (int) $v . '</span> '; ?></p>
<?php endif; ?>
<?php if (!empty($stats['timeline'])): ?><h2 style="margin-top:14px">近 48 小时探测次数</h2><canvas id="tl"></canvas><?php endif; ?>

<?php if (!empty($overThr) && empty($cfg['ban_enabled'])): ?>
<div class="warn" style="margin-bottom:12px">
  ⚠ <b>有 <?= count($overThr) ?> 个扫描 IP 已达封禁阈值（≥<?= (int) ($cfg['ban_min_hits'] ?? 8) ?> 次命中），但自动封禁当前关闭</b>。
  它们只在记录、没有被拦截：<?php
    $names = array();
    foreach (array_slice($overThr, 0, 6) as $s) { $names[] = $s['ip'] . '（' . (int) $s['hits'] . '次）'; }
    echo htmlspecialchars(implode('、', $names));
  ?><?= count($overThr) > 6 ? ' 等' : '' ?>。
  如需封禁，到下方「设置」里打开自动封禁。
</div>
<?php endif; ?>

<?php if (!empty($scan404['ips'])): ?>
<div class="sec" data-keep="1">
  <h2>🛰 规则外扫描 <span class="pill"><?= (int) $scan404['total_suspect'] ?> 个 IP · <?= (int) $scan404['total_probes'] ?> 次探测</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    这些 IP 探测的是<b>不在诱捕规则里</b>的路径（404/403），蜜罐原本看不到它们。
    生成于 <?= htmlspecialchars($scan404['generated'] ?? '—') ?>，窗口 <?= (int) ($scan404['window_hours'] ?? 24) ?> 小时，
    只统计探测 ≥ <?= (int) ($scan404['suspect_min'] ?? 5) ?> 次的来源。
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12.5px">
    <tr style="color:var(--m);text-align:left">
      <th style="padding:4px 6px">IP</th><th style="padding:4px 6px">探测</th>
      <th style="padding:4px 6px">404</th><th style="padding:4px 6px">路径数</th>
      <th style="padding:4px 6px">UA</th><th style="padding:4px 6px">最近</th>
    </tr>
    <?php foreach (array_slice($scan404['ips'], 0, 15) as $r): ?>
    <tr style="border-top:1px solid var(--l)">
      <td style="padding:4px 6px"><code><?= htmlspecialchars($r['ip']) ?></code></td>
      <td style="padding:4px 6px"><b><?= (int) $r['probes'] ?></b></td>
      <td style="padding:4px 6px"><?= (int) $r['p404'] ?></td>
      <td style="padding:4px 6px"><?= (int) $r['distinct'] ?></td>
      <td style="padding:4px 6px" class="mut"><?= htmlspecialchars(mb_substr((string) ($r['ua'] ?? ''), 0, 40)) ?></td>
      <td style="padding:4px 6px" class="mut"><?= htmlspecialchars($r['last'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php if (!empty($chain['chains'])): ?>
<div class="sec" data-keep="1">
  <h2>⛓ 攻击链还原 <span class="pill"><?= (int) $chain['total_ips'] ?> 个 IP · 深度攻击 <?= (int) $chain['deep_attacks'] ?> 个</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    把同一 IP 的请求按时间串成「路径枚举 → 资产指纹 → 敏感文件 → 认证爆破 → Webshell → 利用投递」的推进过程。
    <b>深度攻击</b>指已推进到 Webshell 或利用投递阶段的来源。
  </p>
  <?php foreach (array_slice($chain['chains'], 0, 6) as $c): ?>
  <div style="border:1px solid var(--l);border-radius:10px;padding:10px;margin-bottom:8px;background:var(--s)">
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:6px">
      <code style="font-size:12.5px"><?= htmlspecialchars($c['ip']) ?></code>
      <span class="pill <?= $c['danger'] == 1 ? 'stale' : '' ?>" style="<?= $c['danger'] == 1 ? 'background:#fef2f2;color:#b91c1c' : '' ?>">
        最深：<?= htmlspecialchars($c['max_stage']) ?>
      </span>
      <span class="mut" style="font-size:11.5px"><?= (int) $c['hits'] ?> 次 · <?= (int) $c['distinct_paths'] ?> 条路径</span>
      <?php foreach (array_slice((array) $c['fingerprints'], 0, 3) as $fp): ?>
      <span class="pill" style="font-size:11px"><?= htmlspecialchars($fp) ?></span>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:4px;flex-wrap:wrap">
      <?php foreach (array_slice((array) $c['steps'], 0, 10) as $st): ?>
      <span style="font-size:11px;padding:1px 7px;border-radius:6px;background:var(--s2);color:var(--ink2)">
        <span class="mut"><?= htmlspecialchars(mb_substr($st['t'], 11, 8)) ?></span>
        <?= htmlspecialchars($st['m']) ?>
        <code style="font-size:10.5px"><?= htmlspecialchars(mb_substr($st['p'], 0, 26)) ?></code>
        → <?= htmlspecialchars($st['stage']) ?>
      </span>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($canary['id'])): ?>
<div class="sec" data-keep="1">
  <h2>🐦 金丝雀令牌</summary></h2>
  <p class="mut" style="font-size:12px;margin:0">
    假 <code class="inl">.env</code> / <code class="inl">.git/config</code> 里埋了唯一标识的假凭据。
    任何扫描器「拿走」这些凭据都不会带来真实风险，但能证明它确实在收割密钥。<br>
    标识：<code class="inl"><?= htmlspecialchars($canary['id']) ?></code>
    · 生成于 <?= htmlspecialchars($canary['created'] ?? '') ?>
    · 假 AWS Key <code class="inl"><?= htmlspecialchars(mb_substr($canary['aws_key'] ?? '', 0, 8)) ?>…</code>
  </p>
</div>
<?php endif; ?>






<?php if (!empty($tty['sessions'])): ?>
<div class="sec" data-keep="1" id="tty">
  <h2>🎬 SSH 会话回放 <span class="pill"><?= count((array)($tty['sessions'] ?? array())) ?> 段录像</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    Cowrie 按键级录下攻击者登录成功后的每一步终端操作。点「▶ 回放」按原始节奏重演（长会话自动压缩到 30 秒内），可变速或直接看全文。
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">时间</th><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">用户</th><th style="padding:3px 6px">时长</th><th style="padding:3px 6px">命令</th><th style="padding:3px 6px"></th></tr>
    <?php foreach (array_slice($tty['sessions'], 0, 10) as $ts): ?>
    <tr style="border-top:1px solid #f3f4f6">
      <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string)($ts['start'] ?? ''), 5, 14)) ?></td>
      <td style="padding:3px 6px"><code><?= htmlspecialchars((string)($ts['ip'] ?? '?')) ?></code></td>
      <td style="padding:3px 6px"><?= htmlspecialchars((string)($ts['user'] ?? '')) ?></td>
      <td style="padding:3px 6px"><?= (int)($ts['dur'] ?? 0) ?>s</td>
      <td style="padding:3px 6px"><?= (int)($ts['cmds'] ?? 0) ?></td>
      <td style="padding:3px 6px"><button class="adm-btn" style="padding:2px 10px;font-size:11.5px" onclick="ttyPlay('<?= htmlspecialchars((string)($ts['sid'] ?? ''), ENT_QUOTES) ?>','<?= htmlspecialchars(($ts['ip'] ?? '?') . ' → ' . ($ts['user'] ?? ''), ENT_QUOTES) ?>')">▶ 回放</button></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <div id="ttyplayer" style="display:none;margin-top:10px">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;flex-wrap:wrap">
      <b id="ttytitle" style="font-size:12.5px"></b>
      <span id="ttystat" class="mut" style="font-size:11px"></span>
      <span style="margin-left:auto;display:flex;gap:6px">
        <button class="adm-btn ghost" style="padding:2px 9px;font-size:11.5px" onclick="ttySetSpeed(1)">×1</button>
        <button class="adm-btn ghost" style="padding:2px 9px;font-size:11.5px" onclick="ttySetSpeed(2)">×2</button>
        <button class="adm-btn ghost" style="padding:2px 9px;font-size:11.5px" onclick="ttySetSpeed(4)">×4</button>
        <button class="adm-btn ghost" style="padding:2px 9px;font-size:11.5px" onclick="ttyFull()">全文</button>
        <button class="adm-btn ghost" style="padding:2px 9px;font-size:11.5px" onclick="ttyRestart()">重播</button>
      </span>
    </div>
    <pre id="ttyscrn" style="margin:0;background:#0f172a;color:#a7f3d0;border-radius:10px;padding:12px 14px;height:340px;overflow:auto;font:12px/1.55 ui-monospace,Consolas,monospace;white-space:pre-wrap;word-break:break-all"></pre>
  </div>
</div>
<script>
(function(){
  var SEC = <?php echo json_encode((string)get_secret()); ?>;
  var cur = null, timers = [], speed = 1;
  function clr(){ timers.forEach(clearTimeout); timers = []; }
  window.ttyPlay = function(sid, label){
    clr();
    var box = document.getElementById('ttyplayer');
    box.style.display = '';
    document.getElementById('ttytitle').textContent = '▶ ' + label;
    document.getElementById('ttyscrn').textContent = '加载中…';
    box.scrollIntoView({behavior:'smooth', block:'nearest'});
    fetch('honeypot.php?secret=' + encodeURIComponent(SEC) + '&ttyplay=' + encodeURIComponent(sid))
      .then(function(r){ return r.json(); })
      .then(function(d){
        if (!d || !d.events) { document.getElementById('ttyscrn').textContent = '（无事件数据）'; return; }
        cur = d; ttyStart();
      }).catch(function(){ document.getElementById('ttyscrn').textContent = '加载失败'; });
  };
  function ttyStart(){
    if (!cur) return;
    clr();
    var scrn = document.getElementById('ttyscrn');
    scrn.textContent = '';
    var evs = cur.events, last = evs.length ? evs[evs.length-1][0] : 0;
    var scale = last > 30 ? 30 / last : 1;
    var acc = 0, prev = 0;
    for (var i = 0; i < evs.length; i++) {
      var gap = Math.max(0, evs[i][0] - prev); prev = evs[i][0];
      acc += Math.min(900, Math.max(12, gap * 1000 * scale)) / speed;
      (function(txt, when, idx){
        timers.push(setTimeout(function(){
          var s = document.getElementById('ttyscrn');
          s.textContent += txt; s.scrollTop = s.scrollHeight;
          if (idx === evs.length - 1)
            document.getElementById('ttystat').textContent = '回放完毕（真实时长 ' + cur.dur + 's）';
        }, when));
      })(evs[i][1], acc, i);
    }
    document.getElementById('ttystat').textContent = '回放中…（压缩到约 ' + Math.round(acc/1000) + 's）';
  }
  window.ttySetSpeed = function(v){ speed = v; ttyStart(); };
  window.ttyRestart = function(){ ttyStart(); };
  window.ttyFull = function(){ clr(); if (cur) document.getElementById('ttyscrn').textContent = cur.transcript || '（无文本）'; };
})();
</script>
<?php endif; ?>

<?php if (!empty($stories)): ?>
<?php if (!empty($cw['ips']) || !empty($rich['generated'])): ?>
<div class="sec" data-keep="1" id="ssh">
  <h2>🔑 SSH 蜜罐（Cowrie · 2222端口） <span class="pill"><?= (int)($cw['total_ips'] ?? 0) ?> 个爆破源 · 成功登录 <?= (int)($cw['total_success'] ?? 0) ?> · 命令 <?= (int)($cw['total_cmds'] ?? 0) ?> 条</span></h2>
  <?php if (!empty($hpexec['generated'])): ?>
  <div class="sec" data-keep="1" style="margin-bottom:12px">
    <h2>🛡️ AI 审核 · 受控执行
      <span class="pill" style="background:<?= !empty($hpexec['enabled']) ? '#065f46' : '#374151' ?>;color:#d1fae5">已启用</span>
      <span class="pill" style="opacity:.7"><?= htmlspecialchars($hpexec['generated']) ?></span>
    </h2>
    <p class="mut" style="font-size:11.5px;line-height:1.7;margin:2px 0 10px">
      攻击者敲的每条命令先经 <b>本地硬规则 + AI 语义</b> 双重审核：
      <b>审核不过 → AI 模拟</b>（让攻击者以为得手）；<b>审核通过 → 隔离沙箱真执行</b>。
      沙箱为 <code style="font-size:10.5px">nobody 降权 + 6 个 namespace + 64MB 内存 + 3 秒硬超时 + 无网络</code>，
      判定失败一律 <b>fail-closed 转模拟</b>，绝不在生产环境裸跑。
    </p>
    <div style="display:flex;gap:7px;flex-wrap:wrap;margin-bottom:10px">
      <span class="pill" style="background:#1e3a5f;color:#93c5fd">审核 <?= (int)($hpexec['total_decisions'] ?? 0) ?> 次</span>
      <span class="pill" style="background:#064e3b;color:#6ee7b7">放行 <?= (int)($hpexec['verdict']['allow'] ?? 0) ?></span>
      <span class="pill" style="background:#7f1d1d;color:#fca5a5">拒绝 <?= (int)($hpexec['verdict']['deny'] ?? 0) ?></span>
      <span class="pill" style="background:#1e3a8a;color:#bfdbfe">真沙箱 <?= (int)($hpexec['mode']['sandbox'] ?? 0) ?></span>
      <span class="pill" style="background:#4c1d95;color:#ddd6fe">AI 模拟 <?= (int)($hpexec['mode']['simulated'] ?? 0) ?></span>
    </div>
    <?php if (!empty($hpexec['paths'])): ?>
    <div style="font-size:11.5px;margin-bottom:9px">
      <b>判定路径</b>
      <?php foreach ($hpexec['paths'] as $pk => $pv): ?>
      <span class="pill" style="background:var(--s2);border:1px solid var(--l);margin-left:5px"><?= htmlspecialchars($pk) ?> ×<?= (int)$pv ?></span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($hpexec['recent'])): ?>
    <details style="margin-top:6px">
      <summary style="cursor:pointer;font-size:12px;color:var(--m)">最近命令的审核决策（<?= count($hpexec['recent']) ?> 条）</summary>
      <div style="overflow-x:auto;margin-top:8px">
        <table style="width:100%;font-size:11.5px;border-collapse:collapse">
          <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">命令</th><th style="padding:3px 6px">判定</th><th style="padding:3px 6px">模式</th><th style="padding:3px 6px">理由</th></tr>
          <?php foreach ($hpexec['recent'] as $rr): ?>
          <tr style="border-top:1px solid var(--l)">
            <td style="padding:4px 6px"><code style="font-size:10.5px"><?= htmlspecialchars(mb_substr($rr['cmd'],0,64)) ?></code></td>
            <td style="padding:4px 6px;color:<?= $rr['verdict']==='allow'?'#0a7d3b':'#b42318' ?>"><?= htmlspecialchars($rr['verdict']) ?></td>
            <td style="padding:4px 6px"><?= htmlspecialchars($rr['mode']) ?></td>
            <td style="padding:4px 6px;color:var(--m)"><?= htmlspecialchars($rr['reason']) ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
      </div>
    </details>
    <?php endif; ?>
    <div style="font-size:10.5px;color:var(--m);margin-top:7px">
      沙箱：<?= htmlspecialchars($hpexec['sandbox_runtime']['engine'] ?? 'n/a') ?> ·
      <?= htmlspecialchars($hpexec['sandbox_runtime']['limits'] ?? '') ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($rich['generated'])): ?>
  <div style="background:linear-gradient(135deg,#0f172a,#1e293b);color:#cbd5e1;border-radius:8px;padding:10px 12px;margin:8px 0 10px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:6px">
      <b style="font-size:12.5px;color:#67e8f9">🛰 高交互态势</b>
      <span style="font-size:10.5px;opacity:.65">全量重建 · <?= htmlspecialchars($rich['generated']) ?></span>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">
      <span class="pill" style="background:#064e3b;color:#6ee7b7">引流命中 <?= htmlspecialchars((string)($rich['redirect']['nat_hits'] ?? '0')) ?> 包 · 集合 <?= htmlspecialchars((string)($rich['redirect']['ipset'] ?? '0')) ?> IP</span>
      <span class="pill" style="background:#1e3a5f;color:#7dd3fc">持久化快照 <?= (int)($rich['persist']['count'] ?? 0) ?> 个 IP</span>
      <span class="pill" style="background:#4c1d95;color:#c4b5fd">运行剧本 <?= (int)($rich['playbooks'] ?? 0) ?> 份</span>
      <span class="pill" style="background:#7c2d12;color:#fdba74">样本 <?= (int)($rich['samples']['count'] ?? 0) ?> 个 / <?= htmlspecialchars((string)($rich['samples']['total_mb'] ?? 0)) ?> MB</span>
      <span class="pill" style="background:#0f172a;color:#94a3b8">全量事件 <?= (int)($rich['events'] ?? 0) ?> · IP <?= (int)($rich['total_ips'] ?? 0) ?> · 放行 <?= (int)($rich['total_success'] ?? 0) ?></span>
    </div>
    <?php if (!empty($rich['samples']['families'])): ?>
    <div style="margin-top:8px;font-size:11.5px">
      <b>🧬 样本同族（前4MB指纹归并）</b>
      <?php foreach (array_slice((array)$rich['samples']['families'], 0, 4) as $fm): ?>
      <span class="pill" style="background:#312e81;color:#a5b4fc;margin-left:5px"><?= htmlspecialchars($fm['head']) ?> ×<?= (int)$fm['count'] ?></span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($rich['top_cmds'])): ?>
    <div style="margin-top:8px;font-size:11.5px">
      <b>🎯 高价值命令（按情报价值排序，通用探测沉底）</b>
      <div style="margin-top:4px;font:11px ui-monospace,Consolas,monospace;white-space:pre-wrap;max-height:90px;overflow:auto">
        <?php foreach (array_slice((array)$rich['top_cmds'], 0, 6) as $tc): ?>
[<?= (int)$tc['score'] ?>分 <?= htmlspecialchars($tc['label']) ?> ×<?= (int)$tc['n'] ?>] <?= htmlspecialchars($tc['cmd']) ?>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($rich['persist']['items'])): ?>
    <div style="margin-top:8px;font-size:11.5px">
      <b>💾 跨会话持久化（攻击者改动留在罐里）</b>
      <?php foreach (array_slice((array)$rich['persist']['items'], 0, 5) as $pi): ?>
      <span class="pill" style="background:#134e4a;color:#99f6e4;margin-left:5px"><?= htmlspecialchars($pi['ip']) ?> · <?= round($pi['size']/1048576,2) ?>MB · <?= htmlspecialchars($pi['mtime']) ?></span>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    2222/tcp 假主机 <code class="inl">web-prod-01</code>（真 SSH 仍在 22 端口，互不影响）。
    撞库字典、登录后敲的每条命令、传的文件全部录制；登录成功与恶意样本自动进诱饵战果与 IoC 清单。
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">尝试</th><th style="padding:3px 6px">成功</th><th style="padding:3px 6px">命令</th><th style="padding:3px 6px">热门用户名</th><th style="padding:3px 6px">最近</th></tr>
    <?php foreach (array_slice($cw['ips'], 0, 8) as $ci): ?>
    <tr style="border-top:1px solid #f3f4f6">
      <td style="padding:3px 6px"><code><?= htmlspecialchars($ci['ip']) ?></code><?= !empty($ci['uploads']) ? ' <span class="pill" style="background:#fee2e2;color:#b91c1c;font-size:10px">样本×' . count($ci['uploads']) . '</span>' : '' ?></td>
      <td style="padding:3px 6px"><?= (int)$ci['tries'] ?></td>
      <td style="padding:3px 6px"><?= !empty($ci['succ']) ? '<b style="color:#b91c1c">' . (int)$ci['succ'] . '</b>' : 0 ?></td>
      <td style="padding:3px 6px"><?= (int)$ci['cmds'] ?></td>
      <td style="padding:3px 6px" class="mut"><?php $us = array_slice(array_keys((array)($ci['users'] ?? array())), 0, 3); echo htmlspecialchars(implode(' ', $us)); ?></td>
      <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string)($ci['last'] ?? ''), 5, 14)) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php $withcmds = array_values(array_filter($cw['ips'], function ($x) { return !empty($x['cmds']); })); ?>
  <?php if ($withcmds): ?>
  <div style="margin-top:8px">
    <b style="font-size:12.5px"> 进来后敲的命令（成功登录者）</b>
    <?php foreach (array_slice($withcmds, 0, 3) as $wc): ?>
    <div style="background:#0f172a;color:#a7f3d0;border-radius:8px;padding:8px 10px;margin-top:5px;font:11.5px ui-monospace,Consolas,monospace;white-space:pre-wrap;overflow-x:auto"><span style="color:#64748b"><?= htmlspecialchars($wc['ip']) ?> $ </span><?= htmlspecialchars(implode("\n", array_slice((array)($wc['cmd_sample'] ?? array()), 0, 8))) ?></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <?php if (!empty($cwsamp['samples'])): ?>
  <?php
    $cwfam = array();
    foreach ((array)$cwsamp['samples'] as $cx) {
      $ck = (string)($cx['head_sha256'] ?? '');
      if ($ck !== '') { $cwfam[$ck] = isset($cwfam[$ck]) ? $cwfam[$ck] + 1 : 1; }
    }
  ?>
  <div style="margin-top:10px">
    <b style="font-size:12.5px">🧪 攻击者上传进罐的样本</b>
    <span class="pill"><?= (int)($cwsamp['count'] ?? 0) ?> 个 · 共 <?= htmlspecialchars((string)($cwsamp['total_mb'] ?? 0)) ?> MB</span>
    <p class="mut" style="font-size:11.5px;margin:4px 0 6px">
      攻击者在假 shell 里用 SFTP 传进来的文件，Cowrie 按整文件 sha256 落盘存档。
      <b>只存档不执行</b>；「同族」列取文件前 4MB 指纹，指纹相同即为同一程序换皮。
    </p>
    <table style="width:100%;border-collapse:collapse;font-size:12px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">落地时间</th><th style="padding:3px 6px">大小</th><th style="padding:3px 6px">sha256（落盘名）</th><th style="padding:3px 6px">前4MB指纹</th><th style="padding:3px 6px">同族</th></tr>
      <?php foreach (array_slice((array)$cwsamp['samples'], 0, 8) as $cs): ?>
      <?php $chk = (string)($cs['head_sha256'] ?? ''); ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string)($cs['landed'] ?? ''), 5, 14)) ?></td>
        <td style="padding:3px 6px"><?= htmlspecialchars((string)($cs['size_h'] ?? (($cs['size_mb'] ?? 0) . ' MB'))) ?></td>
        <td style="padding:3px 6px"><code style="font-size:11px"><?= htmlspecialchars(substr((string)($cs['stored_sha256'] ?? ''), 0, 16)) ?></code></td>
        <td style="padding:3px 6px"><code style="font-size:11px"><?= htmlspecialchars(substr($chk, 0, 12)) ?></code></td>
        <td style="padding:3px 6px"><?php $cn = $cwfam[$chk] ?? 1; echo $cn > 1 ? '<span class="pill" style="background:#fef3c7;color:#92400e;font-size:10px">×' . (int)$cn . ' 同族</span>' : '<span class="mut">独立</span>'; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <p class="mut" style="font-size:11px;margin:6px 0 0">清单由 /root/bin/cowrie_samples.py 每日 05:20 生成（只清点不删除，样本属证据）。</p>
  </div>
  <?php endif; ?>
  <?php if (!empty($sshint['ips'])): ?>
  <div style="margin-top:12px">
    <b style="font-size:12.5px">🧠 他为什么敲这些命令（意图解读）</b>
    <span class="pill"><?= (int)($sshint['total_ips'] ?? 0) ?> 个来源 · 规则库 + AI</span>
    <p class="mut" style="font-size:11.5px;margin:4px 0 6px">
      蜜罐不执行任何命令，所以攻击者敲的每条都是他<b>真实想做</b>的事。
      本地规则库先逐条判定目的与所需情报，深度会话再交 AI 合成画像；
      AI 同时生成「运行剧本」，让上传的载荷在罐里表现出进程/端口/日志/计划任务，
      使他相信植入成功、留得更久、敲出更多命令（<b>只渲染文本，绝不执行</b>）。
    </p>
    <?php foreach (array_slice((array)$sshint['ips'], 0, 3) as $si): ?>
    <div style="border:1px solid var(--l);border-radius:8px;padding:8px 10px;margin-top:7px">
      <div style="font-size:12px">
        <code><?= htmlspecialchars($si['ip']) ?></code>
        <span class="pill">风险 <?= (int)($si['risk'] ?? 0) ?>/5</span>
        <span class="pill">命令 <?= (int)($si['cmd_count'] ?? 0) ?> 条</span>
        <span class="pill">成功登录 <?= (int)($si['succ'] ?? 0) ?></span>
        <?php if (!empty($si['model'])): ?><span class="pill" style="background:#ede9fe;color:#5b21b6">AI · <?= htmlspecialchars($si['model']) ?></span><?php endif; ?>
      </div>
      <?php if (!empty($si['want'])): ?>
      <div style="margin-top:6px;font-size:11.5px">
        <b>想要什么</b>
        <?php foreach (array_slice((array)$si['want'], 0, 4) as $w): ?>
        <div style="color:#374151;margin-left:10px">· <?= htmlspecialchars($w) ?></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <?php if (!empty($si['narrative'])): ?>
      <div style="background:#0f172a;color:#cbd5e1;border-radius:8px;padding:8px 10px;margin-top:6px;font:11.5px ui-monospace,Consolas,monospace;white-space:pre-wrap;max-height:230px;overflow:auto"><?= htmlspecialchars($si['narrative']) ?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <p class="mut" style="font-size:11px;margin:6px 0 0">由 /root/bin/ssh_intent.py 每 10 分钟生成；剧本落在 /opt/realsite/hp_playbooks/，cowrie 的 top/ss/systemctl/df/ip/journalctl/lsof/ps 按来源 IP 读取渲染。</p>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($prf['profiles'])): ?>
<?php if (!empty($trd['daily_new'])): ?>
<?php if (!empty($smp)): ?>
<div class="sec" data-keep="1" id="samples">
  <h2>📦 抓到的攻击者样本 <span class="pill"><?= count((array)$smp) ?> 个</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    主动回访攻击者留下的基础设施 URL，把他们的工具本体抓下来存档。
    <b>只抓不执行</b>：只做哈希与静态特征识别，绝不运行；内置内网/环回/云元数据地址拦截（SSRF 防护）。
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">时间</th><th style="padding:3px 6px">来源 IP</th><th style="padding:3px 6px">大小</th><th style="padding:3px 6px">特征</th><th style="padding:3px 6px">sha256</th></tr>
    <?php foreach (array_slice((array)$smp, 0, 10) as $sm): ?>
    <tr style="border-top:1px solid #f3f4f6">
      <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string)($sm['fetched_at'] ?? ''), 5, 14)) ?></td>
      <td style="padding:3px 6px"><code><?= htmlspecialchars((string)($sm['source_ip'] ?? '?')) ?></code></td>
      <td style="padding:3px 6px"><?= number_format(((int)($sm['size'] ?? 0)) / 1024, 1) ?>KB</td>
      <td style="padding:3px 6px"><?php foreach ((array)($sm['features'] ?? array()) as $ft): ?>
        <span class="pill red" style="font-size:10px"><?= htmlspecialchars((string)$ft) ?></span>
      <?php endforeach; ?></td>
      <td style="padding:3px 6px"><code style="font-size:10.5px"><?= htmlspecialchars(mb_substr((string)($sm['sha256'] ?? ''), 0, 16)) ?></code></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<div class="sec" data-keep="1" id="newface">
  <h2>🕵️ 新面孔与持续盯梢 <span class="pill">独立IP <?= (int)($trd['unique_ips'] ?? 0) ?> · 盯梢IP <?= (int)($trd['total_persistent_ips'] ?? 0) ?> · 僵尸簇 <?= (int)($trd['total_persistent_fp'] ?? 0) ?></span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    <b>新面孔率</b> = 当天首次出现的 IP 占当天活跃 IP 的比例（越低说明老面孔在反复回来）。
    <b>持续盯梢</b> = 同一 IP 或同一指纹跨 ≥2 天出现、相邻间隔中位数 ≤24h —— 他没走。
  </p>

  <div style="display:flex;gap:12px;align-items:flex-end;height:70px;flex-wrap:wrap">
    <?php
    $dn = (array)($trd['daily_new'] ?? array());
    $da = (array)($trd['daily_active'] ?? array());
    $nv = (array)($trd['novelty_pct'] ?? array());
    $dmax = max($da ?: [1]) ?: 1;
    foreach ($dn as $day => $newcnt):
      $act = (int)($da[$day] ?? 0);
      $h = max(4, (int)round($act / $dmax * 70));
      $hp = max(4, (int)round((int)$newcnt / $dmax * 70));
      $nov = (float)($nv[$day] ?? 0);
    ?>
    <div style="text-align:center">
      <div style="display:flex;gap:1px;align-items:flex-end;height:70px">
        <i title="<?= htmlspecialchars((string)$day) ?> 活跃 <?= $act ?>" style="width:11px;height:<?= $h ?>px;background:#f6c177;border-radius:2px 2px 0 0"></i>
        <i title="<?= htmlspecialchars((string)$day) ?> 新增 <?= (int)$newcnt ?>" style="width:11px;height:<?= $hp ?>px;background:#dc2626;border-radius:2px 2px 0 0"></i>
      </div>
      <div style="font-size:10px;color:var(--m);margin-top:2px"><?= htmlspecialchars(mb_substr((string)$day, 5)) ?></div>
      <div style="font-size:10px;color:var(--m)">新<?= (int)$newcnt ?>/活<?= $act ?></div>
      <div style="font-size:10px;color:<?= $nov > 90 ? '#b91c1c' : '#0a7d3b' ?>"><?= (int)$nov ?>%</div>
    </div>
    <?php endforeach; ?>
    <div style="margin-left:10px;font-size:11px;color:var(--m)">
      <span style="color:#dc2626">■</span> 新增 IP　<span style="color:#f6c177">■</span> 活跃 IP
    </div>
  </div>

  <?php if (!empty($trd['persistent_fingerprints'])): ?>
  <div style="margin-top:11px;border:1px solid #fecaca;background:var(--s)5f5;border-radius:9px;padding:9px 12px">
    <b style="color:#b91c1c;font-size:12.5px">🕸 僵尸集群（同一指纹跨天持续扫）</b>
    <?php foreach (array_slice((array)$trd['persistent_fingerprints'], 0, 5) as $fp): ?>
    <div style="margin-top:5px;font-size:12px">
      <b><?= (int)$fp['days'] ?> 天</b> · <b><?= (int)$fp['ip_count'] ?> 个 IP</b> 共用路径
      <code class="inl"><?= htmlspecialchars(mb_substr((string)$fp['top_path'], 0, 50)) ?></code>
      <div class="mut" style="font-size:11px">UA: <?= htmlspecialchars(mb_substr((string)$fp['ua'], 0, 46)) ?></div>
      <div style="margin-top:2px"><?php foreach (array_slice((array)$fp['ips'], 0, 8) as $x): ?><code class="inl"><?= htmlspecialchars((string)$x) ?></code> <?php endforeach; ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php if (!empty($trd['persistent_ips'])): ?>
  <div style="margin-top:10px">
    <b style="font-size:12.5px">🎯 持续盯梢的 IP（跨天未走）</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">天数</th><th style="padding:3px 6px">间隔中位</th><th style="padding:3px 6px">事件</th><th style="padding:3px 6px">首次 → 最近</th></tr>
      <?php foreach (array_slice((array)$trd['persistent_ips'], 0, 8) as $pi): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 6px"><code><?= htmlspecialchars((string)$pi['ip']) ?></code></td>
        <td style="padding:3px 6px"><b><?= (int)$pi['days'] ?></b> 天</td>
        <td style="padding:3px 6px"><?= (float)$pi['median_gap_h'] ?>h</td>
        <td style="padding:3px 6px"><?= (int)$pi['total_events'] ?></td>
        <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(mb_substr((string)$pi['first'], 5, 11)) ?> → <?= htmlspecialchars(mb_substr((string)$pi['last'], 5, 11)) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($vis['visitors']) || !empty($vis['suspect_list'])): ?>
<?php if (!empty($sbh['profiles']) || !empty($dce['matrix'])): ?>
<?php if (!empty($pth['playbooks']) || !empty($pth['journeys'])): ?>
<?php if (!empty($crs['web_ips']) || !empty($crs['both'])): ?>
<div class="sec" id="crosslayer">
  <h2>🔗 Web ↔ SSH 跨层联动 <span class="pill">Web <?= (int)($crs['web_ips'] ?? 0) ?> · SSH <?= (int)($crs['ssh_ips'] ?? 0) ?> · 交集 <?= count((array)($crs['both'] ?? array())) ?></span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    假 .env 里埋了 SSH 凭据（端口 2222）。同一个 IP 先读 .env、再真的登录 SSH →
    <b>链路生效</b>，说明他在按线索走、是定向的。
  </p>
  <?php if (!empty($crs['both'])): ?>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left">
      <th style="padding:3px 5px">IP</th><th style="padding:3px 5px">Web命中</th><th style="padding:3px 5px">读过 .env</th>
      <th style="padding:3px 5px">SSH尝试</th><th style="padding:3px 5px">登录成功</th><th style="padding:3px 5px">命令</th><th style="padding:3px 5px">链路</th>
    </tr>
    <?php foreach (array_slice((array)$crs['both'], 0, 10) as $cb): ?>
    <tr style="border-top:1px solid #f3f4f6<?= !empty($cb['chain_used']) ? ';background:#f0fdf4' : '' ?>">
      <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$cb['ip']) ?></code></td>
      <td style="padding:3px 5px"><?= (int)$cb['web_hits'] ?></td>
      <td style="padding:3px 5px"><?= !empty($cb['read_env']) ? '✓' : '—' ?></td>
      <td style="padding:3px 5px"><?= (int)$cb['ssh_attempts'] ?></td>
      <td style="padding:3px 5px"><b><?= (int)$cb['ssh_success'] ?></b></td>
      <td style="padding:3px 5px"><?= (int)$cb['ssh_cmds'] ?></td>
      <td style="padding:3px 5px"><?= !empty($cb['chain_used']) ? '<span class="pill" style="background:#0a7d3b;color:#fff;font-size:10px">生效</span>' : '—' ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php else: ?>
  <div class="mut" style="font-size:12px;background:#f9fafb;border:1px dashed #e5e7eb;border-radius:8px;padding:10px 12px">
    暂未捕获跨层 IP（需要真实攻击者先读 .env 再打 2222）。链路已就绪：`.env` 里有
    <code class="inl">SSH_PORT=2222</code> / <code class="inl">SSH_USER=deploy</code> /
    <code class="inl">SSH_PASSWORD=Deploy#Corp2025</code>。
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="sec" id="paths">
  <h2>🧭 攻击者路径画像 <span class="pill"><?= (int)($pth['ips'] ?? 0) ?> 个 IP · <?= count((array)($pth['playbooks'] ?? array())) ?> 种 playbook</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    <b>Playbook</b> = 最常见的三步家族序列（他先摸什么、再摸什么）。
    <b>强转移</b> = 从某家族高概率跳到另一家族 —— 可以用来预判下一步、提前布诱饵。
  </p>

  <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
    <div>
      <b style="font-size:12.5px">📖 常见 Playbook</b>
      <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
        <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">序列</th><th style="padding:3px 5px">次数</th><th style="padding:3px 5px">IP</th></tr>
        <?php foreach (array_slice((array)($pth['playbooks'] ?? array()), 0, 7) as $pb): ?>
        <tr style="border-top:1px solid #f3f4f6">
          <td style="padding:3px 5px"><?php foreach ((array)$pb['steps'] as $si => $sv): ?><code style="font-size:10.5px"><?= htmlspecialchars((string)$sv) ?></code><?= $si < count($pb['steps']) - 1 ? ' → ' : '' ?><?php endforeach; ?></td>
          <td style="padding:3px 5px"><?= (int)$pb['count'] ?></td>
          <td style="padding:3px 5px"><?= (int)$pb['ips'] ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
    <div>
      <b style="font-size:12.5px">⚡ 强转移（可预判）</b>
      <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
        <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">从</th><th style="padding:3px 5px">到</th><th style="padding:3px 5px">概率</th></tr>
        <?php foreach (array_slice((array)($pth['pivots'] ?? array()), 0, 7) as $pv): ?>
        <tr style="border-top:1px solid #f3f4f6">
          <td style="padding:3px 5px"><code style="font-size:10.5px"><?= htmlspecialchars((string)$pv['from']) ?></code></td>
          <td style="padding:3px 5px"><code style="font-size:10.5px"><?= htmlspecialchars((string)$pv['to']) ?></code></td>
          <td style="padding:3px 5px"><b style="color:<?= (float)$pv['prob'] >= 0.8 ? '#b91c1c' : '#c2410c' ?>"><?= (int)round((float)$pv['prob'] * 100) ?>%</b></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <div class="mut" style="font-size:11px;margin-top:5px">
        广度分布（触及家族数 → IP 数）：<?php foreach ((array)($pth['depth_hist'] ?? array()) as $dk => $dv): ?><code class="inl"><?= (int)$dk ?>族:<?= (int)$dv ?></code> <?php endforeach; ?>
      </div>
    </div>
  </div>

  <?php if (!empty($pth['journeys'])): ?>
  <div style="margin-top:10px">
    <b style="font-size:12.5px">🚶 最深探索者的旅程</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">IP</th><th style="padding:3px 5px">家族数</th><th style="padding:3px 5px">路径</th></tr>
      <?php foreach (array_slice((array)$pth['journeys'], 0, 5) as $jj): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$jj['ip']) ?></code></td>
        <td style="padding:3px 5px"><?= (int)$jj['families'] ?></td>
        <td style="padding:3px 5px" class="mut" style="font-size:10.5px"><?= htmlspecialchars(implode(' → ', array_slice((array)$jj['path'], 0, 7))) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="sec" id="scanbeh">
  <h2>🎯 扫描策略画像 <span class="pill"><?= (int)($sbh['ips_analyzed'] ?? 0) ?> 个 IP 已分析</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    不只看"谁在扫"，更看<b>怎么扫的</b>：定向打击（死磕一个家族）最危险；字典序枚举=拿着 wordlist 顺序扫；
    蠕虫=固定 payload 反复播；随机乱扫=背景噪声。
  </p>
  <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:9px">
    <?php
    $vmap = (array)($sbh['verdicts'] ?? array());
    $colors = array('定向打击' => '#b91c1c', '字典序枚举' => '#c2410c', '人工踩点' => '#92400e',
                    '蠕虫传播' => '#4b5563', '定时脚本' => '#1d4ed8', '随机乱扫' => '#6b7280');
    foreach ($vmap as $v => $n):
    ?>
    <div style="border:1px solid var(--l);border-radius:9px;padding:7px 12px;background:var(--s)">
      <div style="font-size:11px;color:var(--m)"><?= htmlspecialchars((string)$v) ?></div>
      <div style="font-size:18px;font-weight:600;color:<?= $colors[$v] ?? '#111' ?>"><?= (int)$n ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left">
      <th style="padding:3px 5px">IP</th><th style="padding:3px 5px">判定</th><th style="padding:3px 5px">家族集中度</th>
      <th style="padding:3px 5px">顺序性</th><th style="padding:3px 5px">UA恒定</th><th style="padding:3px 5px">间隔CV</th><th style="padding:3px 5px">命中</th>
    </tr>
    <?php foreach (array_slice((array)($sbh['profiles'] ?? array()), 0, 10) as $sp):
      $rc = array('critical' => '#b91c1c', 'high' => '#c2410c', 'medium' => '#92400e', 'low' => '#6b7280');
      $cv = $sp['timing_cv'];
    ?>
    <tr style="border-top:1px solid #f3f4f6">
      <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$sp['ip']) ?></code></td>
      <td style="padding:3px 5px"><span class="pill" style="background:<?= $rc[$sp['risk']] ?? '#6b7280' ?>;color:#fff;font-size:10px"><?= htmlspecialchars((string)$sp['verdict']) ?></span></td>
      <td style="padding:3px 5px"><?= (float)$sp['family_focus'] ?> <span class="mut"><?= htmlspecialchars((string)$sp['top_family']) ?></span></td>
      <td style="padding:3px 5px"><?= (float)$sp['seq_ratio'] ?></td>
      <td style="padding:3px 5px"><?= (float)$sp['ua_stability'] ?></td>
      <td style="padding:3px 5px"><?= $cv === null ? '—' : (float)$cv ?></td>
      <td style="padding:3px 5px"><?= (int)$sp['hits'] ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="sec" id="decoyent">
  <h2>🎲 诱饵暴露熵 <span class="pill"><?= (int)($dce['total_hits'] ?? 0) ?> 次命中 · <?= count((array)($dce['matrix'] ?? array())) ?> 家族</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    变体覆盖率 = 该家族有多少个诱饵路径被扫到。覆盖率越高说明攻击者越了解这块（.git 曾达 100%）。
    <b>熵</b> = 唯一路径 ÷ 总命中，熵越低 = 在反复摸同一目标、试图建立资产清单。
  </p>
  <div style="display:flex;gap:10px;flex-wrap:wrap">
    <?php foreach ((array)($dce['matrix'] ?? array()) as $fam => $m): ?>
    <div style="border:1px solid var(--l);border-radius:9px;padding:8px 11px;background:var(--s);min-width:132px">
      <div style="font-size:11.5px;font-weight:600"><?= htmlspecialchars((string)$fam) ?></div>
      <div style="font-size:10.5px;color:var(--m)">覆盖 <?= (float)$m['coverage'] ?>%</div>
      <div style="height:5px;background:#f3f4f6;border-radius:3px;margin-top:4px;overflow:hidden">
        <div style="height:5px;width:<?= min(100, (float)$m['coverage']) ?>%;background:<?= (float)$m['coverage'] > 70 ? '#dc2626' : '#0a7d3b' ?>"></div>
      </div>
      <div style="font-size:10px;color:var(--m);margin-top:3px"><?= (int)$m['variants_seen'] ?>/<?= (int)$m['variants_total'] ?> 变体 · <?= (int)$m['hits'] ?> 命中</div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if (!empty($dce['entropy_leaders'])): ?>
  <div style="margin-top:10px">
    <b style="font-size:12.5px">🕳 熵最低（最像在摸资产清单）</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">IP</th><th style="padding:3px 5px">命中</th><th style="padding:3px 5px">唯一路径</th><th style="padding:3px 5px">熵</th><th style="padding:3px 5px">判定</th></tr>
      <?php foreach (array_slice((array)$dce['entropy_leaders'], 0, 6) as $e): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$e['ip']) ?></code></td>
        <td style="padding:3px 5px"><?= (int)$e['hits'] ?></td>
        <td style="padding:3px 5px"><?= (int)$e['unique_paths'] ?></td>
        <td style="padding:3px 5px"><?= (float)$e['entropy'] ?></td>
        <td style="padding:3px 5px" class="mut"><?= htmlspecialchars((string)$e['verdict']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="sec" id="visitors">
  <h2>👥 访客 vs 攻击者 <span class="pill">真实访客 <?= (int)($vis['real_visitors'] ?? 0) ?> · 可疑 <?= (int)($vis['suspects'] ?? 0) ?></span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    把真实站点的访问记录与蜜罐/取证层交叉：<b>同时出现在两边的 IP</b> = 边正常浏览边试探的可疑访客；
    UA 是工具（curl/python/爬虫框架）即使没打蜜罐也计入可疑。
  </p>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
    <div>
      <b style="font-size:12.5px;color:#b91c1c">⚠ 可疑访客（<?= (int)($vis['suspects'] ?? 0) ?>）</b>
      <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
        <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">IP</th><th style="padding:3px 5px">次数</th><th style="padding:3px 5px">依据</th><th style="padding:3px 5px">UA</th></tr>
        <?php foreach (array_slice((array)($vis['suspect_list'] ?? array()), 0, 8) as $sv): ?>
        <tr style="border-top:1px solid #f3f4f6">
          <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$sv['ip']) ?></code></td>
          <td style="padding:3px 5px"><?= (int)$sv['hits'] ?></td>
          <td style="padding:3px 5px"><?php foreach ((array)($sv['layers'] ?? array()) as $ll): ?><span class="pill red" style="font-size:10px"><?= htmlspecialchars((string)$ll) ?></span> <?php endforeach; ?></td>
          <td style="padding:3px 5px" class="mut"><?= htmlspecialchars(mb_substr((string)$sv['ua'], 0, 30)) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($vis['suspect_list'])): ?><tr><td colspan="4" class="mut">暂无可疑访客 ✓</td></tr><?php endif; ?>
      </table>
    </div>
    <div>
      <b style="font-size:12.5px;color:#0a7d3b">✓ 真实访客 TOP（<?= (int)($vis['real_visitors'] ?? 0) ?>）</b>
      <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
        <tr style="color:var(--m);text-align:left"><th style="padding:3px 5px">IP</th><th style="padding:3px 5px">次数</th><th style="padding:3px 5px">最近</th><th style="padding:3px 5px">UA</th></tr>
        <?php foreach (array_slice((array)($vis['visitors'] ?? array()), 0, 8) as $vv): ?>
        <tr style="border-top:1px solid #f3f4f6">
          <td style="padding:3px 5px"><code><?= htmlspecialchars((string)$vv['ip']) ?></code></td>
          <td style="padding:3px 5px"><?= (int)$vv['hits'] ?></td>
          <td style="padding:3px 5px" class="mut"><?= htmlspecialchars(mb_substr((string)($vv['last'] ?? ''), 5, 11)) ?></td>
          <td style="padding:3px 5px" class="mut"><?= htmlspecialchars(mb_substr((string)$vv['ua'], 0, 28)) ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (empty($vis['visitors'])): ?><tr><td colspan="4" class="mut">暂无访客数据</td></tr><?php endif; ?>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="sec" data-keep="1" id="atkprof">
  <h2>🎯 攻击者档案 <span class="pill"><?= count((array)($prf['profiles'] ?? array())) ?> 个攻击者 · 跨 <?= count(array_unique(array_merge(...array_map(function($p){ return array_keys((array)($p['layers'] ?? array())); }, (array)($prf['profiles'] ?? array()))))) ?: 0 ?> 层</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    把散在蜜罐、纵深后台、真实 API 取证、SSH 蜜罐、录像回放里的同一个 IP 聚成一张档案。
    跨层越多 = 越值得看；技术阶段链（侦察→凭据→利用→持久化）揭示他走到哪一步。
  </p>

  <?php if (!empty($prf['clusters']) || !empty($prf['scanner_clusters'])): ?>
  <div style="border:1px solid #f59e0b;background:var(--s)beb;border-radius:9px;padding:8px 12px;margin-bottom:10px;font-size:12.5px">
    <b style="color:#92400e">🕸 僵尸网络 / 扫描器集群</b>
    <?php foreach (array_slice((array)($prf['scanner_clusters'] ?? array()), 0, 4) as $sc): ?>
    <div style="margin-top:3px">同源集群 <b><?= (int)$sc['n'] ?> 个 IP</b> 共用 UA <code class="inl"><?= htmlspecialchars(mb_substr((string)$sc['ua'], 0, 40)) ?></code> 与相同路径组合
      <div style="margin-top:2px"><?php foreach (array_slice((array)$sc['ips'], 0, 8) as $x): ?><code class="inl"><?= htmlspecialchars((string)$x) ?></code> <?php endforeach; ?></div></div>
    <?php endforeach; ?>
    <?php foreach (array_slice((array)($prf['clusters'] ?? array()), 0, 4) as $cl): ?>
    <div style="margin-top:3px">共用凭据 <code class="inl"><?= htmlspecialchars((string)$cl['cred']) ?></code> →
      <?php foreach ((array)$cl['ips'] as $x): ?><code class="inl"><?= htmlspecialchars((string)$x) ?></code> <?php endforeach; ?>
      <span class="mut">（撞库同源）</span></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">足迹层</th><th style="padding:3px 6px">技术阶段</th><th style="padding:3px 6px">UA 家族</th><th style="padding:3px 6px">作息</th><th style="padding:3px 6px">分</th><th style="padding:3px 6px"></th></tr>
    <?php foreach (array_slice((array)($prf['profiles'] ?? array()), 0, 12) as $ap): ?>
    <tr style="border-top:1px solid #f3f4f6">
      <td style="padding:3px 6px"><code><?= htmlspecialchars((string)$ap['ip']) ?></code>
        <?php if (!empty($ap['geo']['country'])): ?><div class="mut" style="font-size:10.5px"><?= htmlspecialchars((string)$ap['geo']['country']) ?></div><?php endif; ?></td>
      <td style="padding:3px 6px"><?php foreach ((array)($ap['layers'] ?? array()) as $ln => $lc): ?>
        <span class="pill" style="font-size:10px;<?= $ln === '真实站载荷' ? 'background:#fee2e2;color:#b91c1c' : '' ?>"><?= htmlspecialchars((string)$ln) ?>×<?= (int)$lc ?></span>
      <?php endforeach; ?></td>
      <td style="padding:3px 6px"><?php foreach (array_slice((array)($ap['tech'] ?? array()), 0, 4) as $tn => $tc): ?>
        <span class="pill amber" style="font-size:10px"><?= htmlspecialchars((string)$tn) ?></span>
      <?php endforeach; ?></td>
      <td style="padding:3px 6px" class="mut"><?= htmlspecialchars((string)($ap['ua_family'] ?? '')) ?></td>
      <td style="padding:3px 6px" class="mut"><?= htmlspecialchars((string)($ap['rhythm'] ?? '')) ?></td>
      <td style="padding:3px 6px"><b><?= (int)($ap['score'] ?? 0) ?></b></td>
      <td style="padding:3px 6px"><button class="adm-btn" style="padding:2px 9px;font-size:11px" onclick="profToggle(this,'<?= htmlspecialchars((string)$ap['ip'], ENT_QUOTES) ?>')">详情</button></td>
    </tr>
    <tr class="prow-<?= htmlspecialchars((string)$ap['ip'], ENT_QUOTES) ?>" style="display:none;border-top:1px solid #f3f4f6;background:#fafaf8">
      <td colspan="7" style="padding:8px 12px;font-size:12px;line-height:1.8">
        <b>路径 TOP</b>: <?php foreach ((array)($ap['top_paths'] ?? array()) as $pp): ?><code class="inl"><?= htmlspecialchars((string)$pp['p']) ?></code>(<?= (int)$pp['n'] ?>) <?php endforeach; ?><br>
        <?php if (!empty($ap['creds'])): ?><b>凭据</b>: <?php foreach ((array)$ap['creds'] as $cd): ?><code class="inl"><?= htmlspecialchars((string)$cd['c']) ?></code> <?php endforeach; ?><br><?php endif; ?>
        <?php if (!empty($ap['cmds'])): ?><b>命令</b>: <code class="inl" style="background:#0f172a;color:#a7f3d0"><?= htmlspecialchars(implode(' ; ', array_slice((array)$ap['cmds'], 0, 5))) ?></code><br><?php endif; ?>
        <?php if (!empty($ap['payloads'])): ?><b>载荷</b>: <code class="inl" style="max-width:100%;display:inline-block;word-break:break-all"><?= htmlspecialchars(mb_substr((string)$ap['payloads'][0], 0, 220)) ?></code><br><?php endif; ?>
        <?php if (!empty($ap['infra_urls'])): ?><b>其基础设施</b>: <?php foreach ((array)$ap['infra_urls'] as $iu): ?><code class="inl"><?= htmlspecialchars((string)$iu) ?></code> <?php endforeach; ?><br><?php endif; ?>
        <span class="mut">首次 <?= htmlspecialchars((string)($ap['first'] ?? '')) ?> · 最近 <?= htmlspecialchars((string)($ap['last'] ?? '')) ?></span>
        <div style="margin-top:5px"><?php
          $hrs = (array)($ap['hours'] ?? array());
          $mx = max(array_map('intval', $hrs ?: [0])) ?: 1;
          echo '<div style="display:flex;gap:1.5px;align-items:flex-end;height:26px">';
          for ($h = 0; $h < 24; $h++) {
            $k = str_pad((string)$h, 2, '0', STR_PAD_LEFT);
            $v = (int)($hrs[$k] ?? 0);
            $hh = $v ? max(3, (int)round($v / $mx * 26)) : 2;
            echo '<i title="' . $k . '时 ' . $v . '次" style="flex:1;height:' . $hh . 'px;border-radius:1px;background:' . ($v ? '#dc2626' : '#e5e7eb') . '"></i>';
          }
          echo '</div><div class="mut" style="font-size:10px">0时 → 23时 攻击分布</div>';
        ?></div>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<script>
window.profToggle = function(btn, ip){
  var row = document.querySelector('.prow-' + CSS.escape(ip));
  if (!row) return;
  var vis = row.style.display !== 'none';
  row.style.display = vis ? 'none' : 'table-row';
  btn.textContent = vis ? '详情' : '收起';
};
</script>
<?php endif; ?>

<div class="sec" data-keep="1" id="story">
  <h2>🎭 攻击者叙事画像 <span class="pill"><?= count($stories) ?> 份 · AI 生成</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    对深度攻击者（达到利用/持久化/收割阶段的 IP），聚合其在蜜罐+真实站的全部行为，
    由 AI 生成「这个人是谁、想干什么、走到哪一步、暴露了什么、下一步怎么打」。每 IP 24 小时更新一次。
  </p>
  <?php foreach (array_slice($stories, 0, 6, true) as $sip => $ss): ?>
  <details style="border:1px solid var(--l);border-radius:10px;margin-bottom:8px;background:var(--s)"<?= $ss === reset($stories) ? ' open' : '' ?>>
    <summary style="padding:9px 12px;cursor:pointer;display:flex;gap:10px;align-items:center;font-size:12.5px">
      <code style="font-weight:600"><?= htmlspecialchars($sip) ?></code>
      <span class="pill"><?= (int)($ss['events'] ?? 0) ?> 事件</span>
      <span class="mut" style="font-size:11px"><?= htmlspecialchars((string)($ss['model'] ?? '')) ?> · <?= htmlspecialchars((string)($ss['time'] ?? '')) ?></span>
    </summary>
    <div style="padding:2px 14px 12px;font-size:12.5px;line-height:1.75;white-space:pre-wrap;color:#37332c"><?php
      echo htmlspecialchars((string)($ss['story'] ?? ''));
    ?></div>
  </details>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="sec" data-keep="1">
  <h2>🗺 攻击源地理分布 <span class="pill"><?= (int) $amapCountries ?> 个国家/地区 · <?= (int) $amapTotal ?> 次</span></h2>
  <div id="atkmap" style="border:1px solid var(--l);border-radius:10px;background:#eef3f8;padding:6px;position:relative;overflow:hidden;max-width:640px">
    <div class="mut" style="padding:20px;text-align:center;font-size:12px">地图加载中…</div>
  </div>
  <div style="display:flex;gap:10px;align-items:center;margin-top:6px;font-size:11.5px" class="mut">
    <span>少</span><i style="display:inline-block;width:70px;height:8px;border-radius:4px;background:linear-gradient(90deg,#dbe7f0,#f6c177,#dc2626)"></i><span>多</span>
    <span style="margin-left:8px">TOP：<?php $i=0; foreach ($amap as $ct=>$n): if ($i++>=5) break; echo htmlspecialchars($ct).'×'.$n.($i<6?' · ':''); endforeach; ?></span>
  </div>
</div>
<script>
(function(){
  var AMAP = <?php echo $amapJson; ?>;
  var box = document.getElementById('atkmap');
  if (!box || !AMAP) return;
  fetch('/data/world.json').then(function(r){return r.ok?r.json():null;}).then(function(geo){
    if (!geo || !geo.features) { box.innerHTML='<div class="mut" style="padding:16px">轮廓数据不可用</div>'; return; }
    var WP=[360,150], WBOX=[-180,84,180,-66];
    function P(x,y){ return [ (x-WBOX[0])/(WBOX[2]-WBOX[0])*WP[0], (WBOX[1]-y)/(WBOX[1]-WBOX[3])*WP[1] ]; }
    function ringPath(r){ var s=''; for(var i=0;i<r.length;i++){var p=P(r[i][0],r[i][1]); s+=(i?'L':'M')+p[0].toFixed(1)+' '+p[1].toFixed(1);} return s+'Z'; }
    function geomPath(g,fn){ if(!g) return ''; if(g.type==='Polygon'){ var s=''; g.coordinates.forEach(function(r){ if(r.length>2) s+=ringPath(r); }); return s; } if(g.type==='MultiPolygon'){ var s2=''; g.coordinates.forEach(function(p){ p.forEach(function(r){ if(r.length>2) s2+=ringPath(r); }); }); return s2; } return ''; }
    var max=0; for (var k in AMAP){ if(AMAP[k]>max) max=AMAP[k]; }
    function heat(t){ var c=[[219,231,240],[246,193,119],[220,38,38]]; var i=t<=0.5?0:1, f=(t-(i*0.5))/0.5; var a=c[i],b=c[i+1]; return 'rgb('+Math.round(a[0]+(b[0]-a[0])*f)+','+Math.round(a[1]+(b[1]-a[1])*f)+','+Math.round(a[2]+(b[2]-a[2])*f)+')'; }
    var svg='<svg viewBox="0 0 '+WP[0]+' '+WP[1]+'" style="display:block;width:100%;height:auto">';
    var svg2='';
    var seen={};
    geo.features.forEach(function(f){
      var pr=f.properties||{}; var key=pr.name||pr.cn; if(!key||seen[key])return; seen[key]=1;
      var c=AMAP[pr.name]||AMAP[pr.cn]||0; var t=max?Math.pow(c/max,0.5):0;
      var fill=c?heat(t):'#f4f6f8';
      svg+='<path d="'+geomPath(f.geometry,P)+'" fill="'+fill+'" stroke="#cbd5e1" stroke-width="0.3"><title>'+key+(c?'：'+c+' 次攻击':'')+'</title></path>';
    });
    for (var ck in AMAP) {
      var feat = null;
      geo.features.forEach(function(f){ var p=f.properties||{}; if (p.name===ck||p.cn===ck) feat=f; });
      if (!feat) continue;
      var pp = feat.properties||{};
      if (pp.cx==null||pp.cy==null) continue;
      var q = P(pp.cx, pp.cy);
      if (q[0]<-2||q[0]>WP[0]+2||q[1]<-2||q[1]>WP[1]+2) continue;
      var r2 = Math.min(5.5, 1.6+Math.sqrt(AMAP[ck])*0.32);
      svg2 += '<circle cx="'+q[0].toFixed(1)+'" cy="'+q[1].toFixed(1)+'" r="'+(r2+1.6).toFixed(1)+'" fill="rgba(220,38,38,.18)"/>'
            + '<circle cx="'+q[0].toFixed(1)+'" cy="'+q[1].toFixed(1)+'" r="'+r2.toFixed(1)+'" fill="#dc2626" stroke="#fff" stroke-width="0.5"><title>'+ck+'：'+AMAP[ck]+' 次攻击</title></circle>';
    }
    svg+=svg2+'</svg>';
    box.innerHTML=svg;
  }).catch(function(){ box.innerHTML='<div class="mut" style="padding:16px">地图加载失败</div>'; });
})();
</script>

<?php if (!empty($rsw['access']) || !empty($rsw['guard']) || !empty($rsw['integrity'])): ?>
<div class="sec" data-keep="1" sec-keep" id="rs">
  <h2>🏯 真实站点攻击取证 <span class="pill">PHP 载荷 <?= count((array)($rsw['guard'] ?? array())) ?> IP · 日志异常 <?= count((array)($rsw['access'] ?? array())) ?> IP · 基线 <?= (int)($rsw['integrity']['files'] ?? 0) ?> 文件</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    攻击者<b>不打蜜罐、直接打真实 API</b> 时的取证：PHP 层全请求签名扫描（含 POST body 与上传文件内容）、
    nginx 日志异常（危险参数 / webshell 探测 / 404 洪水）、文件完整性基线（58 文件 md5，落地/篡改/删除即现形）。
    分析于 <?= htmlspecialchars($rsw['generated'] ?? '—') ?>（每 5 分钟）。
  </p>

  <?php $integ = $rsw['integrity'] ?? array(); ?>
  <?php if (!empty($integ['added']) || !empty($integ['changed']) || !empty($integ['removed'])): ?>
  <div style="border:1px solid #f59e0b;background:var(--s)beb;border-radius:10px;padding:9px 12px;margin-bottom:10px;font-size:12.5px">
    <b style="color:#92400e">⚠ 文件完整性变动</b>
    <?php if (!empty($integ['added'])): ?>　新增 <?php foreach ((array)$integ['added'] as $a): ?><code class="inl"><?= htmlspecialchars($a) ?></code><?php endforeach; ?><?php endif; ?>
    <?php if (!empty($integ['changed'])): ?>　改动 <?php foreach ((array)$integ['changed'] as $a): ?><code class="inl"><?= htmlspecialchars($a) ?></code><?php endforeach; ?><?php endif; ?>
    <?php if (!empty($integ['removed'])): ?>　删除 <?php foreach ((array)$integ['removed'] as $a): ?><code class="inl"><?= htmlspecialchars($a) ?></code><?php endforeach; ?><?php endif; ?>
    <div class="mut" style="font-size:11px;margin-top:4px">若你刚部署过代码则属正常；否则视为 webshell 落地/篡改警报。</div>
  </div>
  <?php endif; ?>

  <?php if (!empty($rsw['guard'])): ?>
  <div style="margin-bottom:10px">
    <b style="font-size:12.5px">📡 PHP 层攻击载荷（真实 API 上抓到的）</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:5px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">次数</th><th style="padding:3px 6px">类型</th><th style="padding:3px 6px">目标接口</th><th style="padding:3px 6px">最近</th></tr>
      <?php foreach (array_slice($rsw['guard'], 0, 8) as $g): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 6px"><code><?= htmlspecialchars($g['ip']) ?></code><?= !empty($g['owner']) ? ' <span class="pill" style="font-size:10px">号主</span>' : '' ?></td>
        <td style="padding:3px 6px"><b><?= (int)$g['n'] ?></b></td>
        <td style="padding:3px 6px"><?php foreach ((array)($g['sigs'] ?? array()) as $sg => $c): ?><span class="pill" style="font-size:10.5px"><?= htmlspecialchars($sg) ?>×<?= (int)$c ?></span> <?php endforeach; ?></td>
        <td style="padding:3px 6px" class="mut"><?php $eps = array_slice(array_keys((array)($g['endpoints'] ?? array())), 0, 3); echo htmlspecialchars(implode(' ', $eps)); ?></td>
        <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string)$g['last'], 5, 14)) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>

  <?php if (!empty($rsw['access'])): ?>
  <div>
    <b style="font-size:12.5px">🛰 访问日志异常（nginx 层，含静态文件路径）</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:5px">
      <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px">IP</th><th style="padding:3px 6px">危险参数</th><th style="padding:3px 6px">马探测</th><th style="padding:3px 6px">404</th><th style="padding:3px 6px">蜜罐也见过</th><th style="padding:3px 6px">最近</th></tr>
      <?php foreach (array_slice($rsw['access'], 0, 8) as $a): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 6px"><code><?= htmlspecialchars($a['ip']) ?></code><?= !empty($a['owner']) ? ' <span class="pill" style="font-size:10px">号主</span>' : '' ?></td>
        <td style="padding:3px 6px"><?= (int)$a['danger_q'] ?></td>
        <td style="padding:3px 6px"><?= !empty($a['shell_try']) ? '<b style="color:#b91c1c">' . (int)$a['shell_try'] . '</b>' : 0 ?></td>
        <td style="padding:3px 6px"><?= (int)$a['p404'] ?></td>
        <td style="padding:3px 6px"><?= !empty($a['seen_in_honeypot']) ? '<span class="pill" style="background:#fee2e2;color:#b91c1c;font-size:10.5px">⚠ 是</span>' : '—' ?></td>
        <td style="padding:3px 6px" class="mut"><?= htmlspecialchars((string)($a['last'] ?? '')) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($lures['n'])): ?>
<div class="sec" data-keep="1" sec-keep">
  <h2>🎣 诱饵战果 <span class="pill"><?= (int) $lures['n'] ?> 个高价值事件 · <?= count($lures['ips']) ?> 个来源 IP</span></h2>
  <div style="margin:-4px 0 8px"><a class="adm-btn ghost" style="padding:3px 10px;font-size:11.5px"
      href="../api/export.php?secret=<?php echo htmlspecialchars((string)get_secret()); ?>&type=ioc"
      download>📥 导出 IoC 清单（防火墙用）</a>
      <a class="adm-btn ghost" style="padding:3px 10px;font-size:11.5px"
      href="../api/export.php?secret=<?php echo htmlspecialchars((string)get_secret()); ?>&type=ioc&fmt=json"
      download>导出 JSON</a></div>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    v5 诱饵引擎专捕的「攻击者真动作」：撞库口令、假马里的命令、上传的木马、
    以及从载荷/base64 里解出的<b>攻击者基础设施 URL</b>（这些地址背后就是攻击者的 C2/下载器）。
  </p>
  <?php if (!empty($lures['urls'])): ?>
  <div style="border:1px solid #fca5a5;background:#fef2f2;border-radius:10px;padding:10px 12px;margin-bottom:10px">
    <b style="color:#b91c1c;font-size:12.5px">⚠ 攻击者基础设施（外部 URL）</b>
    <ul style="margin:6px 0 0;padding-left:20px;font-size:12px">
      <?php foreach (array_keys($lures['urls']) as $au): ?>
      <li><code class="inl"><?= htmlspecialchars(mb_substr($au, 0, 100)) ?></code></li>
      <?php endforeach; ?>
    </ul>
    <p class="mut" style="font-size:11px;margin:6px 0 0">仅记录，切勿访问。可用于威胁情报比对。</p>
  </div>
  <?php endif; ?>
  <?php if (!empty($lures['pwds'])): ?>
  <div style="margin-bottom:10px">
    <b style="font-size:12.5px">🔑 撞库口令 TOP</b>
    <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:5px">
      <?php $np = 0; foreach ($lures['pwds'] as $pk => $pc): if ($np++ >= 18) break;
              list($pt, $pv) = array_pad(explode('|', $pk, 2), 2, ''); ?>
      <span class="pill" title="<?= htmlspecialchars($pt) ?>"><?= htmlspecialchars(mb_substr($pv, 0, 18)) ?>×<?= (int) $pc ?></span>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php if (!empty($lures['cmds'])): ?>
  <div style="margin-bottom:10px">
    <b style="font-size:12.5px">💻 假马里执行的命令（最近 <?= count(array_slice($lures['cmds'], -8)) ?> 条）</b>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:4px">
      <?php foreach (array_slice($lures['cmds'], -8) as $cl): ?>
      <tr style="border-top:1px solid #f3f4f6">
        <td style="padding:3px 6px;white-space:nowrap" class="mut"><?= htmlspecialchars(substr((string) $cl['time'], 5)) ?></td>
        <td style="padding:3px 6px"><code style="font-size:11.5px"><?= htmlspecialchars(mb_substr((string) $cl['cmd'], 0, 90)) ?></code></td>
        <td style="padding:3px 6px" class="mut"><?= htmlspecialchars((string) $cl['ip']) ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
  <div><b style="font-size:12.5px">事件类型分布</b>
    <div style="display:flex;gap:5px;flex-wrap:wrap;margin-top:5px">
      <?php foreach ($lures['types'] as $tt => $tc): ?>
      <span class="pill" style="font-size:11px"><?= htmlspecialchars($tt) ?> ×<?= (int) $tc ?></span>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($sessions)): ?>
<div class="sec">
  <h2>⏱ 攻击会话时间线 <span class="pill"><?= count($sessions) ?> 个会话</span></h2>
  <p class="mut" style="font-size:11.5px;margin:0 0 8px">
    按会话（cookie MNG / IP+UA 指纹）聚合纵深蜜罐 /manage 的全部交互——
    每个攻击者从哪进、试了什么密码、注入了什么 SQL、跑了哪些命令、有没有试图横移，一条线看完。
  </p>
  <?php foreach ($sessions as $sid => $s):
      $danger = 0;
      foreach ($s['stages'] as $stg => $cnt) { if (in_array($stg, $DANGER_STAGES, true)) { $danger += $cnt; } }
      $hot = $danger > 0;
  ?>
  <details style="border:1px solid <?= $hot ? '#fca5a5' : 'var(--l)' ?>;border-radius:10px;margin-bottom:8px;background:<?= $hot ? '#fff7f7' : '#fff' ?>"<?= $hot && count($s['steps']) > 3 ? '' : '' ?>>
    <summary style="padding:9px 12px;cursor:pointer;display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:12.5px">
      <code style="font-weight:600"><?= htmlspecialchars($s['ip']) ?></code>
      <span class="mut" style="font-size:11px"><?= htmlspecialchars(mb_substr($sid, 0, 14)) ?></span>
      <span class="pill"><?= (int) $s['n'] ?> 个动作</span>
      <?php if ($hot): ?><span class="pill" style="background:#fee2e2;color:#b91c1c">⚠ 渗透成功类 ×<?= (int) $danger ?></span><?php endif; ?>
      <?php foreach (array_slice(array_keys($s['stages']), 0, 6) as $stg): ?>
      <span class="pill" style="font-size:10.5px"><?= htmlspecialchars($stg) ?>×<?= (int) $s['stages'][$stg] ?></span>
      <?php endforeach; ?>
      <span class="mut" style="margin-left:auto;font-size:11px"><?= htmlspecialchars($s['first']) ?> → <?= htmlspecialchars(substr($s['last'], 11)) ?></span>
    </summary>
    <div style="padding:4px 12px 10px">
      <div class="mut" style="font-size:11px;margin-bottom:6px">UA: <?= htmlspecialchars(mb_substr((string) $s['ua'], 0, 90)) ?></div>
      <table style="width:100%;border-collapse:collapse;font-size:12px">
        <tr style="color:var(--m);text-align:left"><th style="padding:3px 6px;width:118px">时间</th><th style="padding:3px 6px;width:110px">动作</th><th style="padding:3px 6px">详情</th></tr>
        <?php foreach ($s['steps'] as $st): ?>
        <tr style="border-top:1px solid #f3f4f6">
          <td style="padding:3px 6px" class="mut"><?= htmlspecialchars(substr((string) $st['t'], 5)) ?></td>
          <td style="padding:3px 6px"><span class="adm-tag" style="background:<?= in_array($st['stage'], $DANGER_STAGES, true) ? '#fee2e2;color:#b91c1c' : '#f3f1ea;color:var(--ink2)' ?>;padding:1px 7px;border-radius:6px;font-size:11px"><?= htmlspecialchars($st['stage']) ?></span></td>
          <td style="padding:3px 6px"><code style="font-size:11.5px"><?= htmlspecialchars(mb_substr((string) ($st['detail'] !== '' ? $st['detail'] : $st['uri']), 0, 120)) ?></code></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
  </details>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($canaryAlerts)): ?>
<div class="sec" style="border:2px solid #dc2626;background:#fef2f2">
  <h2 style="color:#b91c1c">🚨 金丝雀外泄告警 <span class="pill" style="background:#dc2626;color:#fff"><?= count($canaryAlerts) ?> 次</span></h2>
  <p style="font-size:12.5px;margin:0 0 10px;color:#7f1d1d">
    <b>埋藏的假凭据被「取用」了。</b>正常扫描器只读 <code>.env</code> 内容、不会去访问里面的 URL；
    有人访问了金丝雀地址，说明他不仅拿到假凭据，还真的在尝试使用 —— 这是最高置信度的收割信号。
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12.5px">
    <tr style="color:var(--m);text-align:left">
      <th style="padding:5px 6px">时间</th>
      <th style="padding:5px 6px">IP</th>
      <th style="padding:5px 6px">触发类型</th>
      <th style="padding:5px 6px">路径</th>
      <th style="padding:5px 6px">User-Agent</th>
    </tr>
    <?php foreach (array_reverse($canaryAlerts) as $ca): ?>
    <tr style="border-top:1px solid #fecaca">
      <td style="padding:5px 6px;white-space:nowrap"><?= htmlspecialchars($ca['time'] ?? '') ?></td>
      <td style="padding:5px 6px"><code style="color:#b91c1c;font-weight:600"><?= htmlspecialchars($ca['ip'] ?? '') ?></code></td>
      <td style="padding:5px 6px"><span class="adm-tag" style="background:#fee2e2;color:#b91c1c"><?= htmlspecialchars($ca['kind'] ?? '') ?></span></td>
      <td style="padding:5px 6px" class="mut"><?= htmlspecialchars(mb_substr((string) ($ca['uri'] ?? ''), 0, 44)) ?></td>
      <td style="padding:5px 6px" class="mut"><?= htmlspecialchars(mb_substr((string) ($ca['ua'] ?? ''), 0, 44)) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p class="mut" style="font-size:11.5px;margin:8px 0 0">
    建议：这些 IP 可直接封禁；同时检查它们是否访问过其他敏感路径。
  </p>
</div>
<?php endif; ?>

<?php if (!empty($canary['urls'])): ?>
<div class="sec">
  <h2>🐦 金丝雀埋点 <span class="pill"><?= htmlspecialchars($canary['id'] ?? '') ?></span></h2>
  <p class="mut" style="font-size:12px;margin:0 0 8px">
    假 <code>.env</code> 里埋了这些 URL（伪装成 webhook / 部署回调 / CI 徽章）。
    任何人访问它们都会立刻触发告警。
    <?php if (empty($canaryAlerts)): ?><br><b style="color:#059669">目前尚未有人触发 —— 这是正常的。</b><?php endif; ?>
  </p>
  <table style="width:100%;border-collapse:collapse;font-size:12px">
    <?php foreach ($canary['urls'] as $k => $u): ?>
    <tr style="border-top:1px solid var(--l)">
      <td style="padding:4px 6px;width:80px"><span class="adm-tag" style="background:#f3f4f6"><?= htmlspecialchars($k) ?></span></td>
      <td style="padding:4px 6px"><code style="font-size:11.5px"><?= htmlspecialchars($u) ?></code></td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>
<?php endif; ?>

<?php if (!empty($stats['cats'])): ?>
<h2 style="margin-top:14px">按攻击类型</h2>
<div style="display:flex;flex-wrap:wrap;gap:6px">
<?php foreach ($stats['cats'] as $k => $v): $cn = isset($CAT_CN[$k]) ? $CAT_CN[$k] : $k; ?>
  <span class="tag <?php echo $v >= 10 ? 'am' : 'gray'; ?>"><?= htmlspecialchars($cn) ?> · <?= (int) $v ?></span>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div>

<div class="sec"><h2>🎯 扫描源意图分析（每个 IP 为什么探这些）</h2>
<?php $ext = array_values(array_filter($stats['ips'] ?? array(), function ($x) { return empty($x['is_owner']); })); ?>
<?php if (!$ext): ?><p class="empty">暂未捕获外部扫描源（你自己的测试流量已自动排除）</p><?php else: ?>
<?php foreach ($ext as $i => $d): $p = isset($d['profile']) ? $d['profile'] : array(); $risk = isset($p['risk']) ? $p['risk'] : array('—', '—', 0); ?>
<details <?php echo $i === 0 ? 'open' : ''; ?>>
  <summary>
    <code class="mono"><b><?= htmlspecialchars($d['ip']) ?></b></code>
    <span class="sev<?= (int) (isset($risk[2]) ? $risk[2] : 0) ?> tag"><?= htmlspecialchars($risk[0]) ?></span>
    <span class="mut"><?= htmlspecialchars(trim((isset($d['geo_country']) ? $d['geo_country'] : '') . ' ' . (isset($d['geo_region']) ? $d['geo_region'] : '') . ' ' . (isset($d['geo_city']) ? $d['geo_city'] : ''))) ?: '归属未知' ?></span>
    <?php if (!empty($d['geo_isp'])): ?><span class="mut"><?= htmlspecialchars($d['geo_isp']) ?></span><?php endif; ?>
    <span style="margin-left:auto" class="mut">探测 <b><?= (int) $d['hits'] ?></b> 次 · <b><?= (int) $d['path_kinds'] ?></b> 种路径 · 持续 <?= (int) (isset($d['span_h']) ? $d['span_h'] : 0) ?>h</span>
    <?php if (!empty($d['banned'])): ?><span class="tag off">已封禁</span><?php endif; ?>
  </summary>
  <div class="dbox">
    <?php if (!empty($risk[1])): ?><p style="margin:10px 0 4px;font-size:12.5px"><b>威胁判断：</b><?= htmlspecialchars($risk[1]) ?></p><?php endif; ?>
    <?php if (!empty($p['pattern'])): ?><p style="margin:2px 0;font-size:12.5px"><b>行为模式：</b><?= htmlspecialchars($p['pattern']) ?></p><?php endif; ?>
    <?php if (!empty($p['tools'])): ?><p style="margin:2px 0;font-size:12.5px"><b>疑似工具：</b><?= htmlspecialchars(implode('、', $p['tools'])) ?></p><?php endif; ?>
    <?php if (!empty($d['uas'])): ?>
    <p style="margin:2px 0;font-size:12px" class="mut">User-Agent：<?php foreach ($d['uas'] as $u) { echo '<code>' . htmlspecialchars(mb_substr((string) (is_array($u) ? $u[0] : $u), 0, 90)) . '</code> '; } ?></p>
    <?php endif; ?>
    <?php if (!empty($d['methods'])): ?><p style="margin:2px 0;font-size:12px" class="mut">方法：<?php foreach ($d['methods'] as $m) echo htmlspecialchars(is_array($m) ? $m[0] : $m) . ' '; ?></p><?php endif; ?>

    <?php foreach ((isset($p['items']) ? $p['items'] : array()) as $it): ?>
    <div class="atk">
      <div class="t"><span class="sev<?= (int) $it['sev'] ?> tag">严重度 <?= (int) $it['sev'] ?></span> <?= htmlspecialchars($it['name']) ?></div>
      <div class="r"><b>这是什么：</b><?= htmlspecialchars($it['what']) ?></div>
      <div class="r"><b>为什么要探：</b><?= htmlspecialchars($it['why']) ?></div>
      <div class="r"><b>如果被探到会怎样：</b><?= htmlspecialchars($it['impact']) ?></div>
      <div class="r"><b>你该怎么办：</b><?= htmlspecialchars($it['how']) ?></div>
      <?php if (!empty($it['seen'])): ?><div class="r mut" style="font-size:11.5px">命中路径：<?php foreach (array_slice($it['seen'], 0, 4) as $sp) echo '<code>' . htmlspecialchars(mb_substr((string) $sp, 0, 70)) . '</code> '; ?></div><?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php if (!empty($d['paths'])): ?>
    <h4 style="margin:12px 0 5px">探测的路径明细（前 15）</h4>
    <table><tr><th>路径</th><th>次数</th><th>蜜罐回应</th></tr>
    <?php foreach ($d['paths'] as $pp): $pth = is_array($pp) ? $pp[0] : $pp; $cnt = is_array($pp) ? (int) $pp[1] : 0; ?>
    <tr><td><code><?= htmlspecialchars($pth) ?></code></td><td class="mono"><?= $cnt ?></td>
    <td class="mut" style="font-size:11px"><?php
      $lp = strtolower((string) $pth);
      if (strpos($lp, 'wp-') !== false || strpos($lp, 'xmlrpc') !== false) echo '假 WP 登录页/接口';
      elseif (strpos($lp, 'owa') !== false || strpos($lp, 'exchange') !== false) echo '假 Outlook 登录页';
      elseif (strpos($lp, '.env') !== false || strpos($lp, 'id_rsa') !== false || strpos($lp, '.aws') !== false || strpos($lp, 'ssh') !== false) echo '假 .env 配置（含伪造密钥）';
      elseif (strpos($lp, '.git') !== false || strpos($lp, '.svn') !== false) echo '假 .git 目录列表';
      elseif (strpos($lp, 'phpinfo') !== false) echo '假 phpinfo';
      elseif (strpos($lp, 'actuator') !== false) echo '假 Spring 健康检查';
      elseif (strpos($lp, 'druid') !== false) echo '假 Druid 监控页';
      elseif (strpos($lp, 'admin') !== false || strpos($lp, 'phpmyadmin') !== false || strpos($lp, 'kibana') !== false || strpos($lp, 'grafana') !== false || strpos($lp, 'seeyon') !== false) echo '假后台登录页';
      else echo '404 / 403（不暴露任何信息）';
    ?></td></tr>
    <?php endforeach; ?></table>
    <?php endif; ?>

    <div class="row">
      <?php if (empty($d['banned'])): ?>
      <form method="post" style="display:inline"><input type="hidden" name="a" value="ban"><input type="hidden" name="ip" value="<?= htmlspecialchars($d['ip']) ?>"><input type="hidden" name="hours" value="24"><button class="sm">封禁 24 小时</button></form>
      <?php else: ?>
      <form method="post" style="display:inline"><input type="hidden" name="a" value="unban"><input type="hidden" name="ip" value="<?= htmlspecialchars($d['ip']) ?>"><button class="sm gray">立即解封</button></form>
      <?php endif; ?>
      <button class="sm gray" onclick="loadLog('ip','<?= htmlspecialchars($d['ip']) ?>')">📜 查看该 IP 完整日志</button>
      <button class="sm gray" onclick="loadLog('q','<?= htmlspecialchars($d['ip']) ?>')">搜索</button>
    </div>
  </div>
</details>
<?php endforeach; ?>
<?php endif; ?>
<?php $own = array_filter($stats['ips'] ?? array(), function ($x) { return !empty($x['is_owner']); }); if ($own): ?>
<p class="mut" style="font-size:12px;margin-top:4px">另有 <?= count($own) ?> 个来源被识别为你自己的测试流量（号主 IP / 本机），已折叠不显示：<?php foreach ($own as $o) echo '<code>' . htmlspecialchars($o['ip']) . '</code> ×' . (int) $o['hits'] . '  '; ?></p>
<?php endif; ?>
</div>

<div class="sec" id="logsec"><h2>📜 取证级原始日志</h2>
<div class="loghd">
  <input type="text" id="fIp" placeholder="按 IP 过滤" style="width:150px">
  <input type="text" id="fQ" placeholder="路径/正文关键词" style="width:170px">
  <select id="fCat"><option value="">全部类型</option><?php foreach ($CAT_CN as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select>
  <select id="fMethod"><option value="">全部方法</option><option>GET</option><option>POST</option><option>PUT</option><option>HEAD</option><option>DELETE</option><option>OPTIONS</option><option>PATCH</option></select>
  <select id="fSince"><option value="0">全部时间</option><option value="1">近 1 小时</option><option value="6">近 6 小时</option><option value="24" selected>近 24 小时</option><option value="168">近 7 天</option></select>
  <button id="btnLog">查询</button>
  <span class="mut" id="logMeta" style="font-size:11.5px"></span>
</div>
<div id="logList"><div class="empty">加载中…</div></div>
<div class="row" id="logMore" hidden><button class="sm gray" id="btnMore">加载更多</button></div>
</div>

<?php if (!empty($stats['top_paths'])): ?>
<div class="sec"><h2>🎯 最常被探的路径 TOP 25</h2>
<table><tr><th>路径</th><th>次数</th><th></th></tr>
<?php $mx = $stats['top_paths'][0][1]; foreach ($stats['top_paths'] as $pp): ?>
<tr><td><code><?= htmlspecialchars($pp[0]) ?></code></td><td class="mono"><?= (int) $pp[1] ?></td>
<td style="width:32%"><div class="bar"><i style="width:<?= round($pp[1] / max($mx, 1) * 100) ?>%"></i></div></td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>

<?php if (!empty($stats['banned'])): ?>
<div class="sec"><h2>🚫 当前封禁</h2>
<table><tr><th>IP</th><th>原因</th><th>到期</th><th></th></tr>
<?php foreach ($stats['banned'] as $b): ?>
<tr><td><code><?= htmlspecialchars($b['ip']) ?></code></td><td class="mut"><?= htmlspecialchars($b['reason']) ?></td>
<td class="mono"><?= htmlspecialchars($b['until']) ?></td>
<td><form method="post"><input type="hidden" name="a" value="unban"><input type="hidden" name="ip" value="<?= htmlspecialchars($b['ip']) ?>"><button class="sm gray">解封</button></form></td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>

<div class="sec"><h2>⚙️ 封禁与告警设置</h2>
<form method="post">
<input type="hidden" name="a" value="config">
<div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(180px,1fr))">
  <div><label>自动封禁阈值（次）</label><br><input type="number" name="ban_min_hits" value="<?= (int) $cfg['ban_min_hits'] ?>" min="2" style="width:100%;margin-top:4px"></div>
  <div><label>统计窗口（分钟）</label><br><input type="number" name="ban_window_min" value="<?= (int) $cfg['ban_window_min'] ?>" min="1" style="width:100%;margin-top:4px"></div>
  <div><label>封禁时长（小时）</label><br><input type="number" name="ban_hours" value="<?= (int) $cfg['ban_hours'] ?>" min="1" style="width:100%;margin-top:4px"></div>
  <div><label>告警阈值（路径种类）</label><br><input type="number" name="alert_min_unique_paths" value="<?= (int) $cfg['alert_min_unique_paths'] ?>" min="2" style="width:100%;margin-top:4px"></div>
  <div><label>记录保留（天）</label><br><input type="number" name="keep_days" value="<?= (int) $cfg['keep_days'] ?>" min="7" style="width:100%;margin-top:4px"></div>
</div>
<div class="row">
  <label><input type="checkbox" name="ban_enabled" value="1" <?= !empty($cfg['ban_enabled']) ? 'checked' : '' ?>> 开启自动封禁（只封 80/443，号主 IP 永不封）</label>
  <label><input type="checkbox" name="alert_enabled" value="1" <?= !empty($cfg['alert_enabled']) ? 'checked' : '' ?>> 邮件告警</label>
</div>
<div class="row"><button>保存设置</button></div>
</form>
<hr style="border:0;border-top:1px solid var(--l);margin:14px 0">
<h2>🤖 AI 分析设置</h2>
<form method="post">
<input type="hidden" name="a" value="aiconfig">
<div class="row">
  <label><input type="checkbox" name="ai_enabled" value="1" <?= !empty($aic['enabled']) ? 'checked' : '' ?>> 启用 AI 解读（日志脱敏后发给所选供应商）</label>
  <label>供应商 <select name="ai_provider" id="aiProv">
    <?php foreach ($PROV as $pk => $pv): ?>
    <option value="<?= htmlspecialchars($pk) ?>" data-def="<?= htmlspecialchars($pv['default_model']) ?>" <?= $pk === $aic['provider'] ? 'selected' : '' ?>><?= htmlspecialchars($pv['cn']) ?></option>
    <?php endforeach; ?>
  </select></label>
  <label>模型 <select name="ai_model" id="aiModel">
    <?php foreach ($PROV as $pk => $pv): foreach ($pv['models'] as $mk => $mv): ?>
    <option value="<?= htmlspecialchars($mk) ?>" data-prov="<?= htmlspecialchars($pk) ?>"
      <?= ($pk === $aic['provider'] && $mk === $aic['model']) ? 'selected' : '' ?>><?= htmlspecialchars($mv) ?></option>
    <?php endforeach; endforeach; ?>
  </select></label>
  <label>最小间隔 <input type="number" name="ai_interval" value="<?= (int) $aic['min_interval_h'] ?>" min="1" max="72" style="width:60px"> 小时</label>
  <label>长度上限 <input type="number" name="ai_tokens" value="<?= (int) $aic['max_tokens'] ?>" min="300" max="3000" step="100" style="width:76px"> tokens</label>
  <button>保存</button>
</div>
<p class="mut" style="font-size:11.5px;margin-top:6px">主模型限流/故障时会自动按回退链换模型（结果里会标注）。可选模型都是<b>实测这把 key 能调通</b>的；qwen-turbo（限流）、推理类模型（正文为空）已刻意排除。</p>
</form>
<form method="post" style="margin-top:10px">
<input type="hidden" name="a" value="aikey">
<div class="row">
  <label>API 密钥（<span class="prov-cn"><?= htmlspecialchars($cur_prov['cn']) ?></span>）
    <input type="password" name="ai_key" placeholder="<?= $aik['set'] ? '已存 ' . htmlspecialchars($aik['mask']) . ' · 粘贴则覆盖' : htmlspecialchars($cur_prov['key_hint'] ?? 'sk-…') ?>" style="width:300px" autocomplete="new-password"></label>
  <button>保存密钥</button>
</div>
<input type="hidden" name="ai_provider" value="<?= htmlspecialchars($aic['provider']) ?>" id="aiKeyProv">
</form>
<form method="post" style="margin-top:8px">
<input type="hidden" name="a" value="aitest">
<input type="hidden" name="ai_provider" value="<?= htmlspecialchars($aic['provider']) ?>" id="aiTestProv">
<input type="hidden" name="ai_model" value="<?= htmlspecialchars($aic['model']) ?>" id="aiTestModel">
<div class="row"><button>🔌 测试连接（花几个 token 验证 key + 模型可用）</button>
  <span class="mut" style="font-size:11.5px">当前：<?= $aik['set'] ? '密钥 ' . htmlspecialchars($aik['mask']) . '（' . htmlspecialchars($aik['file']) . '）' : '<b style="color:var(--bad)">未配置密钥</b>' ?></span></div>
</form>
<p class="mut" style="font-size:11.5px;margin-top:8px">🔒 隐私：发送前自动脱敏（邮箱、任何 API Key、我们自己的密钥、你的真实访客 IP 一律不发）；发现新扫描源时立即生成一次，否则按上面的间隔定期生成。密钥只存服务器 private/ 目录（组可读写、公网 403），页面只显示掩码。</p>

<h2 style="margin-top:16px">🩺 模型体检（每次生成报告前自动跑一遍）</h2>
<div data-rt="probe">
<p class="mut" style="font-size:11.5px;margin:0 0 8px">各家的模型都有配额/限流，且随时会变。所以每次生成前会用极小的请求（约 10~20 tokens）把候选模型并发试一遍：
只挑<b>体检通过</b>的来生成，限流的跳过（下轮再试），报「模型不存在 / 密钥无效」的 24 小时内不再重复打。
<?php if (!empty($probe_meta['at'])): ?>最近体检：<b><?= htmlspecialchars($probe_meta['at']) ?></b>（实测 <?= (int) ($probe_meta['probed'] ?? 0) ?> 个，复用旧结果 <?= (int) ($probe_meta['skipped'] ?? 0) ?> 个）<?php else: ?>尚未体检（生成一次报告即会自动体检）<?php endif; ?></p>
<table style="width:100%;border-collapse:collapse;font-size:12.5px">
  <tr style="color:var(--m);text-align:left">
    <th style="padding:4px 6px;font-weight:600">模型</th><th style="padding:4px 6px;font-weight:600">体检结果</th>
    <th style="padding:4px 6px;font-weight:600">延迟</th><th style="padding:4px 6px;font-weight:600">说明</th>
    <th style="padding:4px 6px;font-weight:600">检测时间</th>
  </tr>
  <?php foreach ($probe_rows as $r): $pc = $PROBE_CN[$r['status']] ?? array($r['status'] ?: '未检测', '#6b7280', '#f3f4f6'); ?>
  <tr style="border-top:1px solid var(--l)">
    <td style="padding:4px 6px"><?= htmlspecialchars($r['label']) ?><?= $r['model'] === $aic['model'] ? ' <span class="pill">首选</span>' : '' ?></td>
    <td style="padding:4px 6px"><span style="display:inline-block;padding:1px 8px;border-radius:99px;background:<?= $pc[2] ?>;color:<?= $pc[1] ?>;font-size:11.5px"><?= htmlspecialchars($pc[0]) ?></span><?= $r['skipped'] ? ' <span class="mut" style="font-size:11px">（复用）</span>' : '' ?></td>
    <td style="padding:4px 6px" class="mut"><?= $r['ms'] ? ((int) $r['ms'] . 'ms') : '—' ?></td>
    <td style="padding:4px 6px" class="mut"><?= htmlspecialchars($r['note']) ?></td>
    <td style="padding:4px 6px" class="mut"><?= htmlspecialchars($r['at']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php if (!empty($ai['probe']['models'])): $pr = $ai['probe']; ?>
<p class="mut" style="font-size:11.5px;margin:8px 0 0">上次生成时的体检（<?= (int) ($pr['ms'] ?? 0) ?>ms）：
可用 <?= htmlspecialchars(implode('、', (array) ($pr['usable'] ?? array())) ?: '无') ?>
· 限流 <?= htmlspecialchars(implode('、', (array) ($pr['rate_limited'] ?? array())) ?: '无') ?>
· 失效 <?= htmlspecialchars(implode('、', (array) ($pr['dead'] ?? array())) ?: '无') ?>
<?php if (!empty($ai['model'])): ?>· 实际使用 <b><?= htmlspecialchars($ai['model']) ?></b><?php endif; ?></p>
<?php endif; ?>
</div>
<form method="post" style="margin-top:10px">
<input type="hidden" name="a" value="aiprobe">
<input type="hidden" name="ai_provider" value="<?= htmlspecialchars($aic['provider']) ?>">
<div class="row"><button>🩺 立即体检全部候选模型</button>
  <span class="mut" style="font-size:11.5px">（每个模型一个极小请求，约 10~20 tokens；生成报告时本来也会自动跑）</span></div>
</form>
<hr style="border:0;border-top:1px solid var(--l);margin:14px 0">
<form method="post">
<input type="hidden" name="a" value="ban">
<div class="row">
  <label>手动封禁 IP <input type="text" name="ip" placeholder="1.2.3.4" style="width:140px"></label>
  <label>时长 <input type="number" name="hours" value="24" min="1" style="width:64px"> 小时</label>
  <button>封禁</button>
</div>
</form>
</div>
<p class="mut" style="font-size:11.5px;text-align:center">数据每 1 分钟分析一次<?= $stats ? '，最近分析：' . htmlspecialchars($stats['generated']) : '' ?> · 本页仅管理员可见</p>
</div>

<script>
(function(){
'use strict';
var $=function(s){return document.querySelector(s)};
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}

/* 时间线柱状 */
(function(){
  var d=<?= json_encode($stats['timeline'] ?? array()) ?>;
  if(!d||!d.length)return;
  var c=$('#tl');if(!c)return;
  var dpr=window.devicePixelRatio||1,w=c.clientWidth||600,h=88;
  c.width=w*dpr;c.height=h*dpr;
  var x=c.getContext('2d');x.scale(dpr,dpr);
  var mx=Math.max.apply(null,d.map(function(p){return p.c;}))||1,pad=4,bw=(w-pad*2)/d.length;
  for(var i=0;i<d.length;i++){
    var bh=Math.max(1,(d[i].c/mx)*(h-pad*2));
    x.fillStyle=d[i].c>mx*0.6?'#b91c1c':'#12a150';
    x.fillRect(pad+i*bw+1,h-pad-bh,Math.max(1,bw-2),bh);
  }
  x.fillStyle='#8a877e';x.font='10px sans-serif';
  x.fillText(d[0].h,pad,10);x.fillText(d[d.length-1].h,w-pad-46,10);
  x.fillText('峰值 '+mx,w/2-16,10);
})();

/* 日志检索 */
var OFF=0, LIM=40, CUR={};
function renderLog(j){
  if(!j||!j.ok){$('#logList').innerHTML='<div class="empty">读取失败</div>';return;}
  $('#logMeta').textContent='匹配 '+j.total_matched+' 条，显示 '+j.shown+' 条（已扫描 '+j.scanned+' 行）';
  $('#logMore').hidden = !(j.shown>=LIM);
  if(!j.list.length){$('#logList').innerHTML='<div class="empty">没有匹配的日志</div>';return;}
  $('#logList').innerHTML=j.list.map(function(r){
    var h=r.hdr||{};
    var kv=[];
    if(r.qs)kv.push('查询串：<code>'+esc(r.qs)+'</code>');
    if(r.proto)kv.push('协议：'+esc(r.proto));
    if(r.tls)kv.push('TLS：<code>'+esc(r.tls)+'</code>');
    if(r.rport)kv.push(esc(r.ip)+':'+r.rport+' → :'+(r.sport||443));
    if(h.accept)kv.push('Accept：<code>'+esc(h.accept)+'</code>');
    if(h.cookie)kv.push('Cookie：<code>'+esc(h.cookie)+'</code>');
    if(h.authorization)kv.push('Authorization：<code>'+esc(h.authorization)+'</code>');
    if(h.referer)kv.push('Referer：<code>'+esc(h.referer)+'</code>');
    if(h.xff)kv.push('X-Forwarded-For：<code>'+esc(h.xff)+'</code>');
    if(h.content_type)kv.push('Content-Type：'+esc(h.content_type)+(r.body_len?' ('+r.body_len+'B)':''));
    if(h._all&&h._all.length)kv.push('全部请求头：'+esc(h._all.join(', ')));
    if(r.resp)kv.push('蜜罐回应：<b>'+r.resp+'</b> · '+r.bytes+'B · '+r.took_ms+'ms');
    if(r.first)kv.push('<span class="badge">首次出现</span>');
    return '<div class="logrow"><div class="l1">'
      +'<span class="m '+esc(r.method||'GET')+'">'+esc(r.method||'GET')+'</span>'
      +'<code>'+esc(r.path)+'</code>'
      +'<span class="tag am">'+esc(r.cat)+'</span>'
      +'<code class="mut" style="margin-left:auto">'+esc(r.ip)+'</code>'
      +'<span class="mut" style="font-size:11px">'+esc(r.time)+'</span>'
      +'</div>'
      +'<div class="kv">'+kv.join(' ｜ ')+'</div>'
      +(r.ua?'<div class="kv">UA：<code>'+esc(r.ua)+'</code></div>':'')
      +(r.body?'<pre>'+esc(r.body)+'</pre>':'')
      +'</div>';
  }).join('');
}
function loadLog(reset){
  if(reset!==false)OFF=0;
  var q=$('#fQ').value.trim(), ip=$('#fIp').value.trim(), cat=$('#fCat').value, me=$('#fMethod').value, si=$('#fSince').value;
  var url='/api/hp_log.php?limit='+LIM+'&offset='+OFF+'&since='+si;
  if(ip)url+='&ip='+encodeURIComponent(ip);
  if(q)url+='&q='+encodeURIComponent(q);
  if(cat)url+='&cat='+encodeURIComponent(cat);
  if(me)url+='&method='+encodeURIComponent(me);
  $('#logList').innerHTML='<div class="empty">查询中…</div>';
  fetch(url,{credentials:'same-origin'}).then(function(r){return r.json();}).then(renderLog)
    .catch(function(){$('#logList').innerHTML='<div class="empty">网络异常</div>';});
}
window.loadLog=function(k,v){ $('#fIp').value=(k==='ip'?v:''); $('#fQ').value=(k==='q'&&k!=='ip'?v:''); if(k==='ip')$('#fQ').value=''; loadLog(true); $('#logsec').scrollIntoView({behavior:'smooth'}); };
$('#btnLog').addEventListener('click',function(){loadLog(true);});
$('#btnMore').addEventListener('click',function(){OFF+=LIM;loadLog(false);});
['fCat','fMethod','fSince'].forEach(function(id){document.getElementById(id).addEventListener('change',function(){loadLog(true);});});
$('#fIp').addEventListener('keydown',function(e){if(e.key==='Enter')loadLog(true);});
$('#fQ').addEventListener('keydown',function(e){if(e.key==='Enter')loadLog(true);});
loadLog(true);

/* AI 设置：供应商 ↔ 模型/密钥/测试 三处表单联动（HP-AI-MULTI） */
(function(){
  var prov=document.getElementById('aiProv'), model=document.getElementById('aiModel');
  if(!prov||!model) return;
  var keyProv=document.getElementById('aiKeyProv'), tProv=document.getElementById('aiTestProv'), tModel=document.getElementById('aiTestModel');
  var keyInp=document.querySelector('input[name="ai_key"]'), cnSpan=document.querySelector('.prov-cn');
  var CN=<?= json_encode(array_map(function($p){return $p['cn'];}, $PROV), JSON_UNESCAPED_UNICODE) ?>;
  var HINT=<?= json_encode(array_map(function($p){return $p['key_hint'] ?? 'sk-…';}, $PROV), JSON_UNESCAPED_UNICODE) ?>;
  function sync(){
    var p=prov.value, def='', first='';
    Array.prototype.forEach.call(model.options,function(o){
      var ok=(o.getAttribute('data-prov')===p);
      o.hidden=!ok; o.disabled=!ok;
      if(ok){ if(!first) first=o.value; if(o.selected) def=o.value; }
    });
    if(!def || model.querySelector('option[value="'+def+'"]').disabled) model.value=first;
    if(cnSpan) cnSpan.textContent=CN[p]||p;
    if(keyInp) keyInp.placeholder='粘贴新的 '+ (CN[p]||p) +' API 密钥（sk-…）';
    if(keyProv) keyProv.value=p;
    if(tProv) tProv.value=p;
    if(tModel) tModel.value=model.value;
  }
  prov.addEventListener('change',sync);
  model.addEventListener('change',function(){ if(tModel) tModel.value=model.value; });
  sync();
})();

  /* 实时刷新（RT-BAR）：统计/AI 报告/体检表原地换新；日志只在未翻页时重置，避免顶掉用户位置 */
  window.RT_REFRESH = function(){
    if (!OFF) { loadLog(true); }
    return RT.regions();
  };
  window.RT_NOTE = '统计/报告原地刷新；日志翻过页就不动';
})();</script>
<a class="simple-toggle" id="simpleBtn" href="javascript:void(0)" title="精简/完整视图切换">📱 精简</a>
<script>
(function(){
  var KEY = 'hp_simple_mode';
  var btn = document.getElementById('simpleBtn');
  function apply(on){
    document.body.classList.toggle('simple-mode', !!on);
    btn.classList.toggle('on', !!on);
    btn.textContent = on ? '📖 完整' : '📱 精简';
    try { localStorage.setItem(KEY, on ? '1' : '0'); } catch(e){}
  }
  btn.addEventListener('click', function(){
    apply(!document.body.classList.contains('simple-mode'));
  });
  var saved = '0';
  try { saved = localStorage.getItem(KEY) || '0'; } catch(e){}
  if (saved === '1') apply(true);
})();
</script>

</body></html>
