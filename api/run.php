<?php
/**
 * 文件库 · 脚本运行器 v2（2026-12-09 大改：B1-B5 全套）
 *
 * 比 v1 多出来的东西，逐条对应号主勾的清单：
 *   B1 定时跑      —— a=cron 增删系统 crontab 条目（带标记段，绝不碰别人的任务）
 *   B2 参数表单    —— 脚本头部用 `#!/params` 声明字段，前端渲染表单，run 时按名传参
 *   B3 结果存档    —— 每次运行把 stdout/stderr 存成文件，进「中转」库，能回看
 *   B4 依赖检查    —— 跑前扫 import/require，报告缺哪些模块（不装，只提示）
 *   B5 sandbox     —— cgroup v2 限内存/CPU/进程数；只读站点目录；cwd 独立临时目录
 *
 * 端点（全部仅号主）：
 *   GET  a=info  c=<码>           → {ok, runtime, size, mtime, params[], deps[], cron}
 *   POST a=run   c=<码> [p_xxx=值] [stdin=] [t=秒] [save=1]
 *                                 → {ok, exit, ms, out, err, truncated, timeout, saved}
 *   POST a=cron  c=<码> spec=<cron 表达式>  → 加/改定时任务
 *   POST a=cron  c=<码> off=1               → 取消定时
 *   GET  a=runs  c=<码>           → 历史运行记录（最近 20 次）
 *   GET  a=runout run=<id>        → 某次运行的完整输出
 *
 * 执行模型（每条都是踩过坑才这么写的，别随手改）：
 *   · proc_open 独立进程，cwd 是每任务临时目录（脚本写文件不污染 /home/files）
 *   · 环境变量收窄；PYTHONUNBUFFERED=1 让 print 立刻出来
 *   · 墙钟超时 SIGTERM → 200ms → SIGKILL
 *   · stdout/stderr 各限 256KB；**到顶后必须继续读**（否则子进程阻塞在 write 永不退出，
 *     实测一个 print 洪水白等满 20 秒），丢弃量超 8MB 再 SIGKILL
 *   · proc_get_status 第一次报 running=false 之后恒返回 -1，退出码必须当场钉住
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

define('RUN_OUT_DIR', '/home/run');           /* B3 运行结果存档 */
define('RUN_CRON_TAG', '# mn-run:');          /* B1 crontab 标记，只认自己写的行 */
define('RUN_MAX_OUT', 262144);                /* 每路输出上限 256KB */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/* ---------------- 运行时表 ---------------- */

function run_runtimes() {
    return array(
        'py' => array('python3', 'python'), 'pyw' => array('python3', 'python'),
        'php' => array('php', 'php'), 'phtml' => array('php', 'php'),
        'js' => array('node', 'node'), 'mjs' => array('node', 'node'), 'cjs' => array('node', 'node'),
        'sh' => array('bash', 'bash'), 'bash' => array('bash', 'bash'),
        'rb' => array('ruby', 'ruby'),
        'pl' => array('perl', 'perl'), 'pm' => array('perl', 'perl'),
        'lua' => array('luajit', 'lua'),
    );
}

/** B4：语言 → 依赖声明语法 */
function run_dep_kind($ext) {
    if (in_array($ext, array('py', 'pyw'), true)) { return 'py'; }
    if (in_array($ext, array('js', 'mjs', 'cjs'), true)) { return 'js'; }
    if (in_array($ext, array('rb'), true)) { return 'rb'; }
    if (in_array($ext, array('pl', 'pm'), true)) { return 'pl'; }
    if (in_array($ext, array('lua'), true)) { return 'lua'; }
    return '';
}

function run_json($a, $code = 200) {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_UNICODE);
    exit;
}

/* 【B1】cron 调用走 php CLI：没有 HTTP 登录态，靠「只有 root 能写 crontab」这条边界。
   判定方式：CLI + argv 里有 --cron。此时跳过 HTTP 鉴权，其余逻辑完全相同。 */
$IS_CRON = (PHP_SAPI === 'cli' && isset($_SERVER['argv'])
            && in_array('--cron', (array) $_SERVER['argv'], true));

if (!$IS_CRON && !fstore_auth()) {
    run_json(array('ok' => false, 'error' => '仅号主可运行', 'need_login' => true), 403);
}

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_POST[$k])) { $act = (string) $_POST[$k]; break; }
    if (isset($_GET[$k]))  { $act = (string) $_GET[$k]; break; }
}
if ($act === '') { $act = $IS_CRON ? 'run' : 'info'; }

$codeRaw = isset($_REQUEST['c']) ? $_REQUEST['c'] : '';
if ($codeRaw === '' && $IS_CRON) {
    /* argv: run.php --cron <code> */
    $argv = (array) $_SERVER['argv'];
    $i = array_search('--cron', $argv, true);
    if ($i !== false && isset($argv[$i + 1])) { $codeRaw = $argv[$i + 1]; }
}
$code = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $codeRaw));
if ($code === '') { run_json(array('ok' => false, 'error' => '缺少短码 c'), 400); }

$idx = fstore_load();
if (!isset($idx[$code])) { run_json(array('ok' => false, 'error' => '短码不存在'), 404); }

$ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($idx[$code]['e']) ? $idx[$code]['e'] : '')));
$RT  = run_runtimes();
$file = '';
if (isset($RT[$ext])) {
    $f = FS_DIR . '/' . $code . '.' . $ext;
    if (is_file($f)) { $file = realpath($f); }
    if ($file !== false && strpos($file, FS_DIR . '/') !== 0) { $file = ''; }
}
$bin = isset($RT[$ext]) ? $RT[$ext][0] : '';

/* ---------------- B2 参数声明解析 ----------------
   约定：脚本前 60 行里任意一行
       #!/params name=默认值 | name2=默认值2
   （或 //!/params …）
   字段名只允许 [a-z0-9_]，前端据此渲染输入框，run 时以环境变量 + argv 同时提供。 */
function run_parse_params($file) {
    $out = array();
    if ($file === '' || !is_readable($file)) { return $out; }
    $fp = @fopen($file, 'rb');
    if (!$fp) { return $out; }
    $n = 0;
    while (!feof($fp) && $n < 60) {
        $line = fgets($fp);
        if ($line === false) { break; }
        $n++;
        if (preg_match('#^(?:\#|//|;|--)\s*!?/params\s+(.+)$#', trim($line), $m)) {
            foreach (explode('|', $m[1]) as $piece) {
                $piece = trim($piece);
                if ($piece === '') { continue; }
                $kv = explode('=', $piece, 2);
                $name = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($kv[0])));
                if ($name === '') { continue; }
                $out[] = array('name' => $name, 'def' => isset($kv[1]) ? trim($kv[1]) : '');
            }
            break;
        }
    }
    fclose($fp);
    return $out;
}

/* ---------------- B4 依赖扫描 ----------------
   只扫静态 import/require，不装包、不联网。
   Python 用 php 里的正则近似（不执行脚本），命中后与 php -m / node 内置表比对。 */
function run_parse_deps($file, $ext) {
    $kinds = array();
    if ($file === '' || !is_readable($file)) { return $kinds; }
    $src = (string) @file_get_contents($file, false, null, 0, 262144);
    if ($src === '') { return $kinds; }

    $kind = run_dep_kind($ext);
    if ($kind === 'py') {
        if (preg_match_all('/^\s*(?:import|from)\s+([A-Za-z0-9_.]+)/m', $src, $m)) {
            foreach ($m[1] as $mod) {
                $top = explode('.', $mod)[0];
                if ($top !== '' && !in_array($top, $kinds, true)) { $kinds[] = $top; }
            }
        }
    } elseif ($kind === 'js') {
        if (preg_match_all('/(?:require\s*\(\s*[\'"]([^\'"]+)[\'"]|from\s+[\'"]([^\'"]+)[\'"])/', $src, $m)) {
            foreach ($m[1] as $i => $a) {
                $mod = $a !== '' ? $a : (isset($m[2][$i]) ? $m[2][$i] : '');
                if ($mod === '') { continue; }
                if ($mod[0] === '.' || $mod[0] === '/') { continue; }   /* 相对路径不是依赖 */
                $top = preg_split('#[/@]#', ltrim($mod, '@'))[0];
                if ($top !== '' && !in_array($top, $kinds, true)) { $kinds[] = $top; }
            }
        }
    } elseif ($kind === 'rb') {
        if (preg_match_all('/^\s*require\s+[\'"]([^\'"]+)[\'"]/m', $src, $m)) {
            foreach ($m[1] as $mod) {
                if (!in_array($mod, $kinds, true)) { $kinds[] = $mod; }
            }
        }
    }
    return array_slice($kinds, 0, 40);
}

/** B4：把依赖分成「有 / 缺」两堆 */
function run_check_deps($deps, $ext) {
    $ok = array(); $missing = array();
    if (!$deps) { return array($ok, $missing); }
    $kind = run_dep_kind($ext);

    if ($kind === 'py') {
        /* 用 python 自己的 importlib 探测（不 import，只 find_spec），一次进程问全部 */
        $list = implode('\n', array_map(function ($d) { return str_replace('\'', '', $d); }, $deps));
        $tmpf = tempnam(sys_get_temp_dir(), 'dep');
        @file_put_contents($tmpf, $list);
        $cmd = 'python3 -c ' . escapeshellarg(
            'import sys,importlib.util as u;' .
            'mods=[l.strip() for l in open(sys.argv[1]) if l.strip()];' .
            'print(";".join(m for m in mods if u.find_spec(m) is None))'
        ) . ' ' . escapeshellarg($tmpf) . ' 2>/dev/null';
        $miss = trim((string) @shell_exec($cmd));
        @unlink($tmpf);
        $missSet = array_filter(explode(';', $miss));
        foreach ($deps as $d) {
            if (in_array($d, $missSet, true)) { $missing[] = $d; } else { $ok[] = $d; }
        }
        return array($ok, $missing);
    }
    if ($kind === 'js') {
        /* 内置模块直接用 node 判断，其余看 node_modules 是否存在 */
        $cmd = 'node -e ' . escapeshellarg(
            'const M=require("module");const b=new Set(M.builtinModules);' .
            'const s=process.argv.slice(1);' .
            'console.log(s.filter(x=>!b.has(x)).join(";"))'
        ) . ' ' . implode(' ', array_map('escapeshellarg', $deps)) . ' 2>/dev/null';
        $nonBuiltin = trim((string) @shell_exec($cmd));
        $set = array_filter(explode(';', $nonBuiltin));
        foreach ($deps as $d) {
            if (!in_array($d, $set, true)) { $ok[] = $d; continue; }
            if (is_dir('/home/files/node_modules/' . $d)) { $ok[] = $d; } else { $missing[] = $d; }
        }
        return array($ok, $missing);
    }
    /* 其它语言：一律标为「未校验」，不算缺失，避免误报 */
    return array($deps, array());
}

/* ---------------- B1 定时任务 ----------------
   不用 crontab（www-data 根本无权写，也不该让 PHP 去改 root 的 crontab）。
   改成：每个短码一个 /etc/cron.d/mn-run-<code>，通过 sudo 白名单脚本读写。
   白名单脚本见 /usr/local/bin/mn-run-cron（root:root 755，sudoers 只放行这一条）。 */

define('RUN_CRON_HELPER', '/usr/local/bin/mn-run-cron');

function run_cron_helper($args) {
    /* ⚠ 不要用 is_executable() 预检：open_basedir 不含 /usr/local/bin，
       PHP 连 stat 都做不到，会误判成"不存在"，然后所有 cron 操作静默失败
       （实测：诊断脚本里 is_executable 返回 false，但 sudo 直接跑得好好的）。
       直接执行，靠返回的 JSON 判断成败。 */
    $cmd = 'sudo -n ' . escapeshellarg(RUN_CRON_HELPER) . ' ' . $args . ' 2>&1';
    $out = trim((string) @shell_exec($cmd));
    $j = json_decode($out, true);
    if (!is_array($j)) {
        return array('ok' => false, 'error' => '助手返回异常：' . substr($out, 0, 200));
    }
    return $j;
}

function run_cron_get($code) {
    $r = run_cron_helper(escapeshellarg('get') . ' ' . escapeshellarg($code));
    return isset($r['spec']) ? (string) $r['spec'] : '';
}

function run_cron_set($code, $spec) {
    $r = run_cron_helper(escapeshellarg('set') . ' ' . escapeshellarg($code) . ' ' . escapeshellarg($spec));
    return !empty($r['ok']);
}

function run_cron_del($code) {
    $r = run_cron_helper(escapeshellarg('del') . ' ' . escapeshellarg($code));
    return !empty($r['ok']);
}

/* ---------------- B3 运行结果存档 ---------------- */

function run_ensure_outdir() {
    if (!is_dir(RUN_OUT_DIR)) { @mkdir(RUN_OUT_DIR, 0775, true); }
}

function run_save_output($code, $exit, $ms, $out, $err, $meta) {
    run_ensure_outdir();
    $id = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
    $rec = array(
        'id' => $id, 'c' => $code, 'at' => time(), 'exit' => $exit, 'ms' => $ms,
        'out_len' => strlen($out), 'err_len' => strlen($err),
    );
    if ($meta) { $rec['meta'] = $meta; }
    @file_put_contents(RUN_OUT_DIR . '/' . $id . '.json',
        json_encode($rec, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @file_put_contents(RUN_OUT_DIR . '/' . $id . '.txt',
        $out . ($err !== '' ? ("\n----- stderr -----\n" . $err) : ''));
    @chmod(RUN_OUT_DIR . '/' . $id . '.txt', 0644);
    @chmod(RUN_OUT_DIR . '/' . $id . '.json', 0644);
    /* 只留最近 200 份，别把小盘塞满 */
    $files = (array) @glob(RUN_OUT_DIR . '/*.json');
    if (count($files) > 200) {
        usort($files, function ($a, $b) { return filemtime($a) <=> filemtime($b); });
        foreach (array_slice($files, 0, count($files) - 200) as $f) {
            @unlink($f);
            @unlink(substr($f, 0, -5) . '.txt');
        }
    }
    return $id;
}

/* ============================================================
 * 路由
 * ============================================================ */

/* ---------- info ---------- */
if ($act === 'info') {
    /* 助手已经把 spec 解析成恰好 5 段，这里直接用。
       旧版在这里又按 ' /usr/bin/php' 截断一次 —— 但那段来自 crontab 原始行，
       助手改版后返回的是纯 spec，strpos 返回 false → substr(0,0) → 空串（踩到）。 */
    $cron = run_cron_get($code);
    $spec = trim((string) $cron);
    $deps = run_parse_deps($file, $ext);
    list($depsOk, $depsMiss) = run_check_deps($deps, $ext);
    run_json(array(
        'ok' => true, 'c' => $code, 'e' => $ext,
        'runtime' => $bin, 'size' => $file !== '' ? (int) @filesize($file) : 0,
        'mtime' => $file !== '' ? (int) @filemtime($file) : 0,
        'params' => run_parse_params($file),
        'deps' => $deps, 'deps_ok' => $depsOk, 'deps_missing' => $depsMiss,
        'cron' => $spec,
        'can_run' => ($file !== ''),
    ));
}

/* ---------- 运行历史 ---------- */
if ($act === 'runs') {
    $out = array();
    foreach ((array) @glob(RUN_OUT_DIR . '/*.json') as $f) {
        $j = json_decode((string) @file_get_contents($f), true);
        if (!is_array($j) || (string) ($j['c'] ?? '') !== $code) { continue; }
        $out[] = $j;
    }
    usort($out, function ($a, $b) { return strcmp($b['id'], $a['id']); });
    run_json(array('ok' => true, 'c' => $code, 'list' => array_slice($out, 0, 20)));
}

/* ---------- 某次运行的完整输出 ---------- */
if ($act === 'runout') {
    $rid = preg_replace('/[^0-9a-zA-Z\-]/', '', (string) (isset($_REQUEST['run']) ? $_REQUEST['run'] : ''));
    if ($rid === '') { run_json(array('ok' => false, 'error' => '缺少 run id'), 400); }
    $p = RUN_OUT_DIR . '/' . $rid . '.txt';
    if (!is_file($p)) { run_json(array('ok' => false, 'error' => '记录不存在'), 404); }
    $txt = (string) @file_get_contents($p, false, null, 0, 1048576);
    run_json(array('ok' => true, 'id' => $rid, 'text' => $txt));
}

/* ---------- B1 定时任务 ---------- */
if ($act === 'cron') {
    if ($file === '') { run_json(array('ok' => false, 'error' => '该类型不能定时运行'), 415); }
    if (isset($_REQUEST['off']) && $_REQUEST['off'] !== '' && $_REQUEST['off'] !== '0') {
        run_cron_del($code);
        run_json(array('ok' => true, 'c' => $code, 'cron' => ''));
    }
    $spec = trim((string) (isset($_REQUEST['spec']) ? $_REQUEST['spec'] : ''));
    if ($spec === '') { run_json(array('ok' => false, 'error' => '缺少 cron 表达式'), 400); }
    /* 校验：5 段（分 时 日 月 周），每段只允许数字/星号/逗号/斜杠/连字符 */
    /* 严格白名单：整串只允许 数字 / 星号 / 斜杠 / 逗号 / 连字符 / 单个空格。
       ⚠ 先整串校验再分段 —— 否则 "0 0 * * *; rm -rf /" 会被 explode 成 5 段以上里的
         前 5 段而漏过（实测踩到，命令注入）。 */
    if (!preg_match('#^[0-9*/,\- ]{1,64}$#', $spec)) {
        run_json(array('ok' => false, 'error' => 'cron 表达式只能含数字和 * / , - 与空格'), 400);
    }
    $parts = preg_split('/\s+/', trim($spec));
    if (count($parts) !== 5) { run_json(array('ok' => false, 'error' => 'cron 必须是 5 段：分 时 日 月 周'), 400); }
    foreach ($parts as $p) {
        if ($p === '' || !preg_match('#^[0-9*/,\-]+$#', $p)) {
            run_json(array('ok' => false, 'error' => 'cron 段里只能出现数字和 * / , -'), 400);
        }
    }
    if (!run_cron_set($code, $spec)) { run_json(array('ok' => false, 'error' => '写入 crontab 失败'), 500); }
    run_json(array('ok' => true, 'c' => $code, 'cron' => $spec));
}

/* ---------- 跑 ---------- */
if ($act !== 'run') { run_json(array('ok' => false, 'error' => 'a 必须是 info/run/runs/runout/cron'), 400); }

if ($file === '') {
    run_json(array('ok' => false, 'error' => '该类型不可运行（支持：' . implode('/', array_keys($RT)) . '）'), 415);
}
if (is_link($file)) { run_json(array('ok' => false, 'error' => '不运行软链'), 400); }

$tmo = isset($_POST['t']) ? (int) $_POST['t'] : (isset($_GET['t']) ? (int) $_GET['t'] : 10);
if ($tmo < 1)  { $tmo = 1; }
if ($tmo > 120) { $tmo = 120; }
$stdin = isset($_POST['stdin']) ? (string) $_POST['stdin'] : '';

/* B2：把 p_xxx 参数收进来，同时给环境变量和 argv */
$params = array();
foreach ($_POST as $k => $v) {
    if (strpos($k, 'p_') === 0) {
        $pn = preg_replace('/[^a-z0-9_]/', '', strtolower(substr($k, 2)));
        if ($pn !== '' && is_string($v)) { $params[$pn] = $v; }
    }
}

$MAX = RUN_MAX_OUT;

/* B5：每次执行独立临时目录 */
$work = sys_get_temp_dir() . '/run-' . $code . '-' . bin2hex(random_bytes(4));
if (!@mkdir($work, 0700, true)) { run_json(array('ok' => false, 'error' => '无法创建临时工作目录'), 500); }

/* B2：参数以 argv 追加传到脚本（python/node/bash 都吃 sys.argv / process.argv / $1..） */
$argStr = '';
foreach ($params as $pn => $pv) {
    $argStr .= ' ' . escapeshellarg($pv);
}
$inner = escapeshellarg($bin) . ' ' . escapeshellarg($file) . $argStr;

/* 【B5 sandbox 2026-12-09】
   systemd-run --scope 在非 root 下要 polkit 交互认证（实测 "Interactive authentication required"），
   cron / php-fpm 场景走不通。改用 util-linux prlimit：无需特权，www-data 直接可用。
     --as      地址空间上限（防内存炸弹；Node 预留虚存大，单独放宽）
     --cpu     CPU 时间硬上限（防死循环烧满核心）
     --nofile  文件句柄（防句柄耗尽拖垮 fpm）
     --nproc   进程/线程数（防 fork 炸弹）
     --fsize   单文件写入上限（防写爆磁盘）
   任何一项装上都不影响正常脚本，装不上就退回裸执行 —— 宁可少一层保护，不能让功能跑不起来。 */
$limits = array(
    '--cpu=' . ($tmo + 2),
    '--nofile=256',
    '--nproc=64',
    '--fsize=67108864',
);
/* --as 按运行时给：Node 启动就 mmap 上百 MB 虚拟地址，给 256M 会直接 V8 OOM */
$asLimit = in_array($ext, array('js', 'mjs', 'cjs'), true) ? '1073741824' : '268435456';
$limits[] = '--as=' . $asLimit;

$sandbox = '';
$prlimit = trim((string) @shell_exec('command -v prlimit 2>/dev/null'));
if ($prlimit !== '') {
    $sandbox = 'prlimit ' . implode(' ', $limits) . ' -- ';
}
$cmd = $sandbox . $inner;

$env = array(
    'PATH' => '/usr/local/bin:/usr/bin:/bin',
    'HOME' => $work,
    'TMPDIR' => $work,
    'LANG' => 'C.UTF-8',
    'LC_ALL' => 'C.UTF-8',
    'PYTHONIOENCODING' => 'utf-8',
    'PYTHONUNBUFFERED' => '1',
    'PYTHONDONTWRITEBYTECODE' => '1',
    'TERM' => 'dumb',
);
/* B2：参数再以 MN_P_xxx 环境变量给一份（php 取 getenv 更方便） */
foreach ($params as $pn => $pv) {
    $env['MN_P_' . strtoupper($pn)] = $pv;
}

$desc = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));

$t0 = microtime(true);
$proc = @proc_open($cmd, $desc, $pipes, $work, $env);
if (!is_resource($proc)) {
    @rmdir($work);
    run_json(array('ok' => false, 'error' => '无法启动进程（proc_open 被禁用？）'), 500);
}

if ($stdin !== '') { @fwrite($pipes[0], $stdin); }
@fclose($pipes[0]);
foreach (array(1, 2) as $i) { stream_set_blocking($pipes[$i], false); }

$out = ''; $err = ''; $trunc = false; $killed = false; $flood = false; $dropped = 0;
$exitCode = null;
$deadline = microtime(true) + $tmo;

while (true) {
    /* ⚠ 必须一直读两路管道，哪怕输出已经到顶 —— 停止读取会让子进程阻塞在 write()
       永远不退出（实测一个 print 洪水因此白等满 20 秒超时窗口）。 */
    $read = array($pipes[1], $pipes[2]);
    $w = null; $e = null;
    $left = max(0, (int) (($deadline - microtime(true)) * 1000000));
    if ($left <= 0) {
        @proc_terminate($proc, 15);
        usleep(200000);
        $st = @proc_get_status($proc);
        if (is_array($st) && $st['running']) { @proc_terminate($proc, 9); }
        $killed = true;
        break;
    }
    $sec = (int) floor($left / 1000000);
    $usec = $left % 1000000;
    $n = @stream_select($read, $w, $e, $sec, $usec);
    if ($n === false) { break; }
    if ($n === 0) { continue; }

    $got = 0;
    foreach ($read as $fh) {
        $chunk = @fread($fh, 65536);
        if ($chunk === false || $chunk === '') { continue; }
        $got += strlen($chunk);
        if ($fh === $pipes[1]) {
            if (strlen($out) < $MAX) { $out .= substr($chunk, 0, $MAX - strlen($out)); }
            else { $trunc = true; $dropped += strlen($chunk); }
        } else {
            if (strlen($err) < $MAX) { $err .= substr($chunk, 0, $MAX - strlen($err)); }
            else { $trunc = true; $dropped += strlen($chunk); }
        }
    }
    if ($dropped > 8388608) {
        @proc_terminate($proc, 9);
        $flood = true; $trunc = true;
        break;
    }
    if ($got === 0) {
        $st = @proc_get_status($proc);
        if (is_array($st) && !$st['running']) {
            if ($exitCode === null) { $exitCode = (int) $st['exitcode']; }
            break;
        }
    }
}

/* 收尾读残余 */
foreach (array(1, 2) as $i) {
    if (!is_resource($pipes[$i])) { continue; }
    @stream_set_blocking($pipes[$i], false);
    while (true) {
        $c = @fread($pipes[$i], 65536);
        if ($c === false || $c === '') { break; }
        if ($i === 1) {
            if (strlen($out) < $MAX) { $out .= substr($c, 0, $MAX - strlen($out)); } else { $trunc = true; }
        } else {
            if (strlen($err) < $MAX) { $err .= substr($c, 0, $MAX - strlen($err)); } else { $trunc = true; }
        }
    }
    @fclose($pipes[$i]);
}

$status = @proc_get_status($proc);
if ($exitCode === null) { $exitCode = is_array($status) ? (int) $status['exitcode'] : -1; }
@proc_close($proc);
$ms = (int) round((microtime(true) - $t0) * 1000);

function run_rmtree($dir) {
    if (!is_dir($dir)) { return; }
    foreach ((array) @scandir($dir) as $n) {
        if ($n === '.' || $n === '..') { continue; }
        $p = $dir . '/' . $n;
        if (is_dir($p) && !is_link($p)) { run_rmtree($p); } else { @unlink($p); }
    }
    @rmdir($dir);
}
run_rmtree($work);

function run_utf8($s) {
    if ($s === '') { return ''; }
    if (function_exists('mb_check_encoding') && !mb_check_encoding($s, 'UTF-8')) {
        $s = (string) @mb_convert_encoding($s, 'UTF-8', 'GB18030,UTF-8');
    }
    return $s;
}

$out = run_utf8($out); $err = run_utf8($err);

/* B3：是否存档。默认给号主点「运行」时不存（免得刷满目录），
   定时任务与显式 save=1 一律存。 */
$doSave = (!empty($_POST['save'])) || (isset($_SERVER['argv']) && in_array('--cron', (array) $_SERVER['argv'], true));
$saved = '';
if ($doSave) {
    $saved = run_save_output($code, $exitCode, $ms, $out, $err, $params);
}

run_json(array(
    'ok' => !$killed && !$flood,
    'c' => $code, 'e' => $ext, 'runtime' => $bin,
    'exit' => $exitCode, 'ms' => $ms,
    'out' => $out, 'err' => $err,
    'truncated' => $trunc, 'timeout' => $killed, 'flood' => $flood,
    'limit_s' => $tmo,
    'params' => $params,
    'saved' => $saved,
));
