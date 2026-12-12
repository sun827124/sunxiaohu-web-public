<?php
/**
 * ACE 日志实时监控 —— 服务端
 *
 * 数据流：手机 curl POST → 本文件 → /home/ace/ring.json（环形缓冲）
 *         浏览器 GET ?action=lines → 返回增量
 *
 * 不用数据库，不用 WebSocket，纯轮询 + 文件锁。
 */

declare(strict_types=1);

/* 【2026-12-09】读取端鉴权：ACE 日志里有设备名、包名、错误栈，属于私有数据。
   原来 ?action=lines 对全网开放（谁拿到 URL 谁就能读，还能长期轮询），
   现在接入后台导航了，顺手把口子堵上：
     · push / clear  —— 仍走 PUSH_TOKEN（手机端用，不能换成 Cookie）
     · lines / stat / 页面 —— 必须号主登录（后台 Cookie 或 ?secret=）
   ace/ 在站点根下一级，所以直接 require 上级的 api/db.php 复用 admin_authed()。 */
require_once dirname(__DIR__) . '/api/db.php';

// ============ 配置 ============
const STORE_DIR   = '/home/fs/ace';
const RING_FILE   = STORE_DIR . '/ring.json';
const META_FILE   = STORE_DIR . '/meta.json';
const RULES_FILE  = __DIR__ . '/ace_rules.php';
const PUSH_TOKEN  = 'ace9f3d81c7b24e5a';   // 手机推送用，改了要同步改手机脚本
const MAX_LINES   = 4000;                   // 环形缓冲上限
const LOCK_FILE   = STORE_DIR . '/.lock';

// ============ 工具 ============

function ensure_store(): void {
    if (!is_dir(STORE_DIR)) {
        @mkdir(STORE_DIR, 0755, true);
    }
}

function with_lock(callable $fn) {
    ensure_store();
    $fp = @fopen(LOCK_FILE, 'c');
    if (!$fp) {
        return $fn();
    }
    @flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

function read_ring(): array {
    if (!is_file(RING_FILE)) {
        return ['seq' => 0, 'lines' => []];
    }
    $raw = @file_get_contents(RING_FILE);
    if ($raw === false || $raw === '') {
        return ['seq' => 0, 'lines' => []];
    }
    $d = json_decode($raw, true);
    if (!is_array($d)) {
        return ['seq' => 0, 'lines' => []];
    }
    if (!isset($d['lines']) || !is_array($d['lines'])) {
        $d['lines'] = [];
    }
    if (!isset($d['seq'])) {
        $d['seq'] = 0;
    }
    return $d;
}

function write_ring(array $d): bool {
    ensure_store();
    $tmp = RING_FILE . '.tmp';
    $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    if (@file_put_contents($tmp, $json) === false) {
        return false;
    }
    return @rename($tmp, RING_FILE);
}

// ============ 翻译 ============

function load_rules(): array {
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!is_file(RULES_FILE)) {
        return $cache = ['rules' => [], 'groups' => []];
    }
    $r = @include RULES_FILE;
    return $cache = (is_array($r) ? $r : ['rules' => [], 'groups' => []]);
}

function strip_noise(string $s): string {
    // 时间戳
    $s = preg_replace('~\[\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}\s+\d{1,3}\]~', ' ', $s);
    // [(file.cpp:123) Func]
    $s = preg_replace('~[\(\[]\s*[\w./\\\\-]+\.(?:cpp|c|h|hpp|java|kt|cc|rs|py|m|mm)\s*:\s*\d+\s*[\)\]]~i', ' ', $s);
    // 空括号
    $s = preg_replace('~[\(\[]\s*[\)\]]~', ' ', $s);
    // [0x...]
    $s = preg_replace('~\[0x[0-9a-fA-F]+\]~', ' ', $s);
    // 任何短括号内容
    $s = preg_replace('~[\(\[]\s*[A-Za-z0-9_./:=\-]{1,16}\s*[\)\]]~', ' ', $s);
    // 开头 [TAG][LV] 堆叠
    $s = preg_replace('~^\s*(?:\[[A-Za-z_][\w./-]*\]\s*)+~', '', $s);
    // 开头连接符
    $s = preg_replace('~^[\s:：\-–—=>»«<|]+~u', '', $s);
    $s = preg_replace('~\s+[:：]\s+~u', ' ', $s);
    $s = preg_replace('~\s+~u', ' ', $s);
    return trim($s);
}

function tag_short(string $tag): string {
    $t = trim($tag);
    if ($t === '') return '';
    if (strpos($t, '.') !== false && preg_match('~^[a-z]~', $t)) {
        $parts = array_values(array_filter(explode('.', $t), 'strlen'));
        $n = count($parts);
        if ($n >= 2) {
            $cand = $parts[$n-2] . '.' . $parts[$n-1];
            return strlen($cand) <= 24 ? $cand : substr($parts[$n-1], 0, 24);
        }
        return isset($parts[0]) ? substr($parts[0], 0, 24) : substr($t, 0, 24);
    }
    $first = preg_split('~[:_/\s]~', $t)[0] ?? $t;
    if (strlen($first) <= 3 && !preg_match('~[aeiouAEIOU]~', $first)) {
        return substr($t, 0, 20);
    }
    return substr($first, 0, 24);
}

function group_of(string $tag): string {
    $R = load_rules();
    foreach ($R['groups'] as $g) {
        if (@preg_match($g[0], $tag) === 1) {
            return $g[1];
        }
    }
    return '';
}

/**
 * 翻译一行，返回 [中文, 重要度]
 */
function translate_line(string $tag, string $msg, string $lv): array {
    $blob = $tag . ' ' . $msg;
    $R = load_rules();

    foreach ($R['rules'] as $rule) {
        $hit = @preg_match($rule[0], $blob, $m);
        if ($hit === 1) {
            $zh = $rule[1];
            if (strpos($zh, '$') !== false && count($m) > 1) {
                $out = @preg_replace($rule[0], $zh, $blob, 1);
                if ($out !== null) {
                    // 只取替换后与原文不同的部分太长，改用直接展开
                    $expanded = $zh;
                    for ($i = 1; $i < count($m); $i++) {
                        $expanded = str_replace('$' . $i, $m[$i], $expanded);
                    }
                    return [$expanded, (int)$rule[2]];
                }
            }
            return [$zh, (int)$rule[2]];
        }
    }

    // 兜底
    $grp = group_of($tag);
    $clean = strip_noise($msg);
    $isErr = ($lv === 'E' || $lv === 'F');
    $isWarn = ($lv === 'W');

    if ($clean === '' || !preg_match('~[A-Za-z\x{4e00}-\x{9fff}]~u', $clean)) {
        if ($grp !== '') return [$grp, 0];
        $ts = tag_short($tag);
        return [$ts !== '' ? $ts . '（内部日志）' : '系统日志', 0];
    }

    $hasWords = (bool)preg_match('~[A-Za-z]{3,}\s+[A-Za-z]{2,}~', $clean);
    if (mb_strlen($clean) < 6 && !$hasWords) {
        $ts = tag_short($tag);
        return [$grp !== '' ? $grp : ($ts !== '' ? $ts . '（内部标记）' : $clean), 0];
    }

    if (mb_strlen($clean) > 56) {
        $clean = mb_substr($clean, 0, 53) . '…';
    }
    if ($clean !== '' && preg_match('~^[a-z]~', $clean)) {
        $clean = strtoupper($clean[0]) . substr($clean, 1);
    }

    $ts = tag_short($tag);
    $prefix = $grp !== '' ? $grp : $ts;

    if ($prefix !== '') {
        if ($isErr) return ['❌ ' . $prefix . '：' . $clean, 2];
        if ($isWarn) return ['⚠️ ' . $prefix . '：' . $clean, 1];
        return [$prefix . '：' . $clean, 0];
    }
    if ($isErr) return ['❌ ' . $clean, 2];
    if ($isWarn) return ['⚠️ ' . $clean, 1];
    return [$clean, 0];
}

// ============ logcat 行解析 ============

function parse_line(string $raw): ?array {
    $raw = rtrim($raw, "\r\n");
    if ($raw === '') return null;

    // 12-07 01:11:16.352  4557  4691 I TDM     : message
    $re = '~^(\d{2}-\d{2})\s+(\d{2}:\d{2}:\d{2}\.\d{3})\s+(\d+)\s+(\d+)\s+([VDIWEFAS])\s+([^:]*?)\s*:\s?(.*)$~';
    if (preg_match($re, $raw, $m)) {
        $tag = trim($m[6]);
        $msg = $m[7];
        $lv  = $m[5];
        [$zh, $imp] = translate_line($tag, $msg, $lv);

        // 分类
        $cats = [];
        $blob = $tag . ' ' . $msg;
        if (preg_match('~anogs|ace|tersafe|antihack|anti-cheat|tpns|gcloud|mgpa|TDM|MSDK|CrashSight~i', $blob)) $cats[] = 'ACE';
        if (preg_match('~\broot\b|magisk|zygisk|kernelsu|apatch|supersu|busybox|/data/adb|xposed|lsposed~i', $blob)) $cats[] = 'ROOT';
        if (preg_match('~dns|resolve host|timeout|connect|http|https|socket|network|unable to resolve~i', $blob)) $cats[] = 'NET';
        if (preg_match('~avc:|selinux|policy|permission|security~i', $blob)) $cats[] = 'SEC';
        if (preg_match('~download|downloading|resource|资源|进度|percent|speed~i', $blob)) $cats[] = 'DL';
        if ($lv === 'E' || $lv === 'F' || preg_match('~error|fail|exception|crash|fatal|denied|refused|SIGSEGV|SIGABRT~i', $blob)) $cats[] = 'ERR';
        if ($lv === 'W') $cats[] = 'WARN';
        if (!$cats) $cats[] = 'OTHER';

        return [
            't'   => $m[2],
            'lv'  => $lv,
            'tag' => $tag,
            'msg' => $msg,
            'zh'  => $zh,
            'imp' => $imp,
            'cats'=> $cats,
        ];
    }

    // 续行
    [$zh, $imp] = translate_line('', $raw, 'V');
    return [
        't'    => date('H:i:s'),
        'lv'   => 'V',
        'tag'  => '',
        'msg'  => $raw,
        'zh'   => $zh,
        'imp'  => $imp,
        'cats' => ['OTHER'],
        'cont' => true,
    ];
}

// ============ 路由 ============

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ---------- 手机推送 ----------
if ($action === 'push') {
    header('Content-Type: application/json; charset=utf-8');

    $token = $_POST['token'] ?? $_GET['token'] ?? '';
    if ($token !== PUSH_TOKEN) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'err' => 'bad token']);
        exit;
    }

    $body = $_POST['lines'] ?? '';
    if ($body === '') {
        // 也接受原始 body
        $body = file_get_contents('php://input');
    }
    if ($body === '' || $body === false) {
        echo json_encode(['ok' => true, 'added' => 0, 'note' => 'empty']);
        exit;
    }

    $rawLines = preg_split('~\r?\n~', $body);
    $added = 0;

    $res = with_lock(function () use ($rawLines, &$added) {
        $ring = read_ring();
        $seq = (int)$ring['seq'];
        $lines = $ring['lines'];

        // 去重键（最近 800 条）
        $seen = [];
        $tail = array_slice($lines, -800);
        foreach ($tail as $l) {
            $seen[($l['t'] ?? '') . '|' . ($l['tag'] ?? '') . '|' . substr($l['msg'] ?? '', 0, 80)] = 1;
        }

        foreach ($rawLines as $raw) {
            if (trim($raw) === '') continue;
            $rec = parse_line($raw);
            if ($rec === null) continue;

            $key = ($rec['t'] ?? '') . '|' . ($rec['tag'] ?? '') . '|' . substr($rec['msg'] ?? '', 0, 80);
            if (isset($seen[$key])) continue;
            $seen[$key] = 1;

            $seq++;
            $rec['n'] = $seq;
            $lines[] = $rec;
            $added++;
        }

        if ($added > 0) {
            if (count($lines) > MAX_LINES) {
                $lines = array_slice($lines, -MAX_LINES);
            }
            write_ring(['seq' => $seq, 'lines' => $lines]);
        }
        return $added;
    });

    echo json_encode(['ok' => true, 'added' => $res]);
    exit;
}

/* 读取闸门：lines / stat 与页面本身都要号主登录。
   push 走的是 PUSH_TOKEN，不走这里，所以手机端不受影响。 */
if (in_array($action, array('lines', 'stat', 'clear'), true) || $action === '') {
    if (!function_exists('admin_authed') || !admin_authed()) {
        http_response_code(404);   /* 与全站一致：不给"存在但没权限"的信号 */
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('ok' => false, 'error' => '需要登录'));
        exit;
    }
}

// ---------- 浏览器拉取增量 ----------
if ($action === 'lines') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    $since = (int)($_GET['since'] ?? 0);
    $cats  = trim((string)($_GET['cats'] ?? ''));
    $minImp= (int)($_GET['min_imp'] ?? 0);
    $limit = min((int)($_GET['limit'] ?? 300), 1000);

    $ring = read_ring();
    $all = $ring['lines'];
    $seq = (int)$ring['seq'];

    $wantCats = $cats !== '' ? explode(',', $cats) : [];

    $out = [];
    foreach ($all as $l) {
        if ((int)$l['n'] <= $since) continue;
        if ($minImp > 0 && (int)$l['imp'] < $minImp) continue;
        if ($wantCats) {
            $hit = false;
            foreach ($l['cats'] as $c) {
                if (in_array($c, $wantCats, true)) { $hit = true; break; }
            }
            if (!$hit) continue;
        }
        $out[] = $l;
    }
    if (count($out) > $limit) {
        $out = array_slice($out, -$limit);
    }

    echo json_encode([
        'ok'  => true,
        'seq' => $seq,
        'total' => count($all),
        'lines' => $out,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------- 状态 ----------
if ($action === 'stat') {
    header('Content-Type: application/json; charset=utf-8');
    $ring = read_ring();
    $byCat = [];
    $byImp = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
    foreach ($ring['lines'] as $l) {
        foreach ($l['cats'] as $c) {
            $byCat[$c] = ($byCat[$c] ?? 0) + 1;
        }
        $byImp[(int)$l['imp']] = ($byImp[(int)$l['imp']] ?? 0) + 1;
    }
    $meta = is_file(META_FILE) ? json_decode((string)@file_get_contents(META_FILE), true) : null;

    echo json_encode([
        'ok'     => true,
        'seq'    => $ring['seq'],
        'total'  => count($ring['lines']),
        'by_cat' => $byCat,
        'by_imp' => $byImp,
        'meta'   => $meta,
        'ring_kb'=> is_file(RING_FILE) ? round(filesize(RING_FILE)/1024, 1) : 0,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- 清空 ----------
if ($action === 'clear') {
    header('Content-Type: application/json; charset=utf-8');
    if (($_POST['token'] ?? '') !== PUSH_TOKEN) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'err' => 'bad token']);
        exit;
    }
    with_lock(function () {
        write_ring(['seq' => 0, 'lines' => []]);
    });
    echo json_encode(['ok' => true]);
    exit;
}

// ---------- 页面 ----------
readfile(__DIR__ . '/ace_view.html');
