<?php
/**
 * lib.php —— HOK 服务器侧公共库
 *
 * 关键坑（务必保留）：
 *   本机 php.ini 里 mysqli.default_socket / pdo_mysql.default_socket 都是空的，
 *   而 MySQL 的 socket 在 /tmp/mysql.sock（见 /etc/my.cnf）。
 *   所以用 'localhost' 连接一定 Connection refused，
 *   必须把 socket 作为第 6 个参数显式传进去。
 *
 * 凭据在 data/db.php（750，nginx 对该目录 deny all）。
 */
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');

define('HOK_ROOT', __DIR__);
define('HOK_CACHE', HOK_ROOT . '/cache');
define('HOK_LOGS', HOK_ROOT . '/logs');
define('HOK_DATA', HOK_ROOT . '/data');

const HOK_MYSQL_SOCKET = '/tmp/mysql.sock';

/** 读凭据并返回 mysqli；失败抛异常（调用方自己决定降级）。 */
function hok_db(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }
    $cfgFile = HOK_DATA . '/db.php';
    if (!is_file($cfgFile)) {
        throw new RuntimeException('db config missing: ' . $cfgFile);
    }
    /** @var array{host:string,user:string,pass:string,name:string} $cfg */
    $cfg = require $cfgFile;
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli(
        $cfg['host'] ?? 'localhost',
        $cfg['user'] ?? '',
        $cfg['pass'] ?? '',
        $cfg['name'] ?? '',
        3306,
        HOK_MYSQL_SOCKET
    );
    $conn->set_charset('utf8mb4');
    return $conn;
}

/** 安全读 JSON 文件；坏文件返回 null 而不是抛。 */
function hok_read_json(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return null;
    }
    $v = json_decode($raw, true);
    return is_array($v) ? $v : null;
}

/** 读 push_agent 的心跳（epoch 秒）。文件不存在返回 0。 */
function hok_heartbeat(): int
{
    $f = HOK_CACHE . '/heartbeat';
    if (!is_file($f)) {
        return 0;
    }
    return (int)trim((string)@file_get_contents($f));
}

/** 心跳年龄（秒）；无心跳返回一个很大的数。 */
function hok_push_age(): int
{
    $hb = hok_heartbeat();
    if ($hb <= 0) {
        return 999999;
    }
    return max(0, time() - $hb);
}

function hok_log(string $name, string $msg): void
{
    if (!is_dir(HOK_LOGS)) {
        @mkdir(HOK_LOGS, 0755, true);
    }
    $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $msg);
    @file_put_contents(HOK_LOGS . '/' . $name, $line, FILE_APPEND);
}

function hok_json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** 浏览器直出页面用的最小头（nginx 也会补，这里兜底）。 */
function hok_html_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    // viewport-fit=cover：刘海屏也铺满；不锁 user-scalable（无障碍）
    echo "<!DOCTYPE html><html lang=\"zh-CN\"><head><meta charset=\"utf-8\">"
        . "<meta name=\"viewport\" content=\"width=device-width,"
        . "initial-scale=1,viewport-fit=cover\">"
        . "<meta name=\"color-scheme\" content=\"dark\">"
        . "<title>" . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</title>";
}

/**
 * 全站统一设计令牌 + 基础样式（report / replay / archive 三页共用）。
 *
 * 【2026-11-29 全目录改版】
 *   改版前实测（server/survey_ai_pages.py）：
 *     · 最小字号 9.5px —— 手机上根本看不清
 *     · 最小点击区 15px —— 手指点不准（Material 建议 ≥48px，Web 最小 32px）
 *     · 表格 6px 内边距，行高压得太死
 *   所以这里统一：
 *     字号下限 12px（正文）/ 11px（辅助）  ← 不再出现 9.5/10.5
 *     点击区下限 36px（桌面）/ 44px（触屏）
 *     表格行高 ≥40px，便于手指点
 *     所有尺寸用 clamp() 随视口自适应，一套样式同时服务电脑与手机
 */
function hok_html_style(): void
{
    echo <<<CSS
<style>
:root{
  --bg:#0b0e13; --panel:#141a22; --panel2:#1b2330; --line:#28313d;
  --txt:#e6edf3; --dim:#8b95a5; --acc:#58a6ff; --ok:#3fb950;
  --warn:#d29922; --bad:#f85149;
  /* 字号：下限 12px，绝不出现 9.5/10.5 */
  --fs-body:clamp(13px,1.05vw + 9px,15px);
  --fs-sm:clamp(12px,0.55vw + 10px,13.5px);
  --fs-h1:clamp(17px,1.4vw + 12px,22px);
  --fs-h2:clamp(13px,0.7vw + 11px,15px);
  --fs-kpi:clamp(19px,1.8vw + 13px,26px);
  /* 点击区：桌面 36px，触屏 44px（用 hover:none 判触屏） */
  --tap:36px;
  --pad:clamp(12px,1.6vw,18px);
  --radius:12px;
}
@media (hover:none),(pointer:coarse){ :root{ --tap:44px } }

*{box-sizing:border-box;margin:0;padding:0}
html{-webkit-text-size-adjust:100%}
body{background:var(--bg);color:var(--txt);
  font-family:-apple-system,"Segoe UI","Microsoft YaHei",system-ui,sans-serif;
  font-size:var(--fs-body);line-height:1.6;
  padding:var(--pad);padding-bottom:calc(var(--tap) + 28px);
  overflow-wrap:anywhere}

h1{font-size:var(--fs-h1);margin-bottom:6px;line-height:1.3}
.sub{font-size:var(--fs-sm);color:var(--dim);margin-bottom:14px;
  line-height:1.65}
a{color:var(--acc);text-decoration:none;
  min-height:var(--tap);display:inline-flex;align-items:center}
a:hover{text-decoration:underline}

.card{background:var(--panel);border:1px solid var(--line);
  border-radius:var(--radius);padding:var(--pad);margin-bottom:12px}
.card h2{font-size:var(--fs-h2);font-weight:600;margin-bottom:12px;
  color:var(--txt)}

.kpis{display:grid;gap:10px;
  grid-template-columns:repeat(auto-fit,minmax(112px,1fr))}
.kpi{background:var(--panel2);border:1px solid var(--line);
  border-radius:10px;padding:11px 13px}
.kpi .k{font-size:var(--fs-sm);color:var(--dim);margin-bottom:5px}
.kpi .v{font-size:var(--fs-kpi);font-weight:660;
  font-variant-numeric:tabular-nums;line-height:1.25}

/* 表格：手机端可横向滚动，不撑破页面 */
.tablewrap{overflow-x:auto;-webkit-overflow-scrolling:touch;
  border-radius:8px}
table{width:100%;border-collapse:collapse;font-size:var(--fs-sm)}
th,td{padding:11px 10px;border-bottom:1px solid #1e2530;text-align:left;
  white-space:nowrap}
th{color:var(--dim);font-weight:500;font-size:var(--fs-sm);
  position:sticky;top:0;background:var(--panel);z-index:1}
td{font-variant-numeric:tabular-nums}
tbody tr{min-height:var(--tap)}
tr.eb{cursor:pointer}
tr.eb:hover{background:#1b2330}
tr.eb:active{background:#243040}

.c-ok{color:var(--ok)}.c-bad{color:var(--bad)}
.c-warn{color:var(--warn)}.c-dim{color:var(--dim)}

canvas{width:100%;height:clamp(120px,18vh,190px);background:#080b10;
  border-radius:8px;display:block}
.note{font-size:var(--fs-sm);color:var(--dim);line-height:1.75;margin-top:9px}
code{font-family:ui-monospace,Consolas,monospace;font-size:max(12px,1em);
  background:#0d1218;padding:1px 5px;border-radius:4px}

/* 手机端：卡片铺满、KPI 两列、减少留白 */
@media (max-width:560px){
  :root{--pad:12px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .card{padding:12px}
  h1{font-size:17px}
}
</style>
CSS;
}
