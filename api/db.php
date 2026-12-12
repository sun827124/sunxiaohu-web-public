<?php
/**
 * 数字名片 · 访客统计与留言板后端
 *
 * 兼容 PHP 5.6+ ~ 8.x；使用 mysqli 过程式风格以获得最宽兼容性。
 * 数据库连接信息来自虚拟主机面板（数据库 = 用户名同名）。
 *
 * 文件清单：
 *   api/db.php          - 数据库连接
 *   api/install.php     - 一次性建库建表（GET 访问即执行，安全：用 ?secret 验证）
 *   api/visit.php       - 访客统计：GET 获取统计 / POST 记录一次访问
 *   api/comment.php     - 留言板：GET 列表 / POST 新增 / DELETE 删除（需 secret）
 *   api/admin_login.php - 前台入口的后台登录（密码校验 + 失败限流 + 登录 Cookie）
 *   admin/index.php     - 简易管理后台（密钥或登录 Cookie 鉴权）
 */

if (!defined('MN_CARD')) { define('MN_CARD', true); }

/* 实际部署时建议改为更长随机串 */
define('ADMIN_SECRET', '<REDACTED-PASSWORD>');

/* 数据库连接参数（来自面板配置） */
function db_config() {
    return array(
        'host' => 'localhost',
        'user' => 'sunxiaohu',
        'pass' => '<REDACTED-DB-PASSWORD>',
        'name' => 'sunxiaohu',  /* 默认同名库 */
    );
}

/* 写日志到 stderr，方便查看 */
function mn_log($msg) {
    error_log('[mn-card] ' . $msg);
}

/* 简易 JSON 响应 */
function json_out($data, $code = 200, $cache = 'no-store') {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: ' . $cache);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_err($msg, $code = 400) {
    /* 黑洞化（第十四轮遗留）：GET 缺参/坏参的 400 对扫描器是"接口存在"的信号，
       统一降级为与 nginx 原生一致的 404；POST 业务错误保留 400（真实用户需要提示）。 */
    if ($code === 400 && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
        $nf = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n"
            . "<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n"
            . "</body>\r\n</html>\r\n";
        ini_set('default_charset', '');
        http_response_code(404);
        header_remove('Content-Type');
        header('Content-Type: text/html');
        header('Content-Length: ' . strlen($nf));
        echo $nf;
        exit;
    }
    json_out(array('ok' => false, 'error' => $msg), $code);
}

function get_secret() {
    return isset($_GET['secret']) ? $_GET['secret']
         : (isset($_POST['secret']) ? $_POST['secret']
         : (isset($_SERVER['HTTP_X_ADMIN_SECRET']) ? $_SERVER['HTTP_X_ADMIN_SECRET'] : ''));
}

function is_admin() {
    return hash_equals(ADMIN_SECRET, get_secret());
}

/* 客户端 IP（考虑反代） */
function client_ip() {
    foreach (array('HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR') as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = $_SERVER[$k];
            if (strpos($ip, ',') !== false) $ip = trim(explode(',', $ip)[0]);
            return $ip;
        }
    }
    return '0.0.0.0';
}

/* 安全过滤文本：HTML 转义 + 截断 + 去控制字符 */
function clean_text($s, $max = 500) {
    $s = (string)$s;
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    $s = trim($s);
    if (mb_strlen($s, 'UTF-8') > $max) $s = mb_substr($s, 0, $max, 'UTF-8');
    return $s;
}

/* 限流用的客户端 IP：优先取 X-Forwarded-For 的最后一跳
   （由最近的反代写入，客户端无法伪造；若取第一跳则可被随意伪造绕过限流） */
function admin_throttle_ip() {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $last  = trim($parts[count($parts) - 1]);
        if ($last !== '') return $last;
    }
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) return trim($_SERVER['HTTP_X_REAL_IP']);
    if (!empty($_SERVER['REMOTE_ADDR']))   return $_SERVER['REMOTE_ADDR'];
    return '0.0.0.0';
}

/* 登录失败计数的配置键名。
   注意：mn_settings.name 是 VARCHAR(32)，键名必须控制在 32 字符以内 */
function admin_fail_key($ip) {
    return 'login_fail_' . substr(md5($ip), 0, 20);
}

/* ============================================================
 * 后台登录 Cookie
 * 前台「管理」入口用密码调用 api/admin_login.php，校验通过后种下
 * 带 HMAC 签名的登录 Cookie，之后 admin/index.php 无需在 URL 里
 * 携带密钥（避免密钥出现在浏览器历史 / Referer / 服务器日志中）。
 * 注意：PHP 5.6 不支持 setcookie() 的选项数组写法，故手动拼 Set-Cookie。
 * ========================================================== */

function admin_cookie_name() {
    return 'mn_admin';
}

/* 令牌格式：过期时间戳 . HMAC(过期时间戳)，防伪造 */
function admin_cookie_token($exp) {
    return $exp . '.' . hash_hmac('sha256', 'mn-admin|' . $exp, ADMIN_SECRET);
}

function admin_request_is_https() {
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') return true;
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') return true;
    if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) return true;
    return false;
}

function admin_cookie_set($hours = 12) {
    $exp    = time() + $hours * 3600;
    $secure = admin_request_is_https();
    header('Set-Cookie: ' . admin_cookie_name() . '=' . urlencode(admin_cookie_token($exp))
        . '; Expires=' . gmdate('D, d M Y H:i:s', $exp) . ' GMT'
        . '; Max-Age=' . ($hours * 3600)
        . '; Path=/; HttpOnly; SameSite=Lax'
        . ($secure ? '; Secure' : ''), false);
}

function admin_cookie_clear() {
    header('Set-Cookie: ' . admin_cookie_name()
        . '=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0'
        . '; Path=/; HttpOnly; SameSite=Lax', false);
}

function is_admin_cookie() {
    $name = admin_cookie_name();
    if (empty($_COOKIE[$name])) return false;
    $raw = (string)$_COOKIE[$name];
    $dot = strpos($raw, '.');
    if ($dot === false || $dot === 0) return false;
    $exp = substr($raw, 0, $dot);
    if (!ctype_digit($exp) || (int)$exp < time()) return false;
    return hash_equals(admin_cookie_token($exp), $raw);
}

/* 是否已通过任一方式登录（URL/POST 密钥 或 登录 Cookie） */

/* JSON body 里带 secret 也算管理员（API 客户端常用；$_POST 对 JSON 是空的） */
function admin_authed_body($data) {
    if (admin_authed()) { return true; }
    if (is_array($data) && isset($data['secret']) && is_string($data['secret'])
        && $data['secret'] !== '' && hash_equals(ADMIN_SECRET, $data['secret'])) {
        return true;
    }
    return false;
}

function admin_authed() {
    return is_admin() || is_admin_cookie();
}
/* ============================================================
 * 面板爆破防护（第十三轮渗透 P0-②）
 *   · 错 secret 按 IP 限速：60 秒窗口 >8 次 → 429（同款 404 页，不泄露存在性）
 *   · 每次错 secret 记入 hp_lures（panel_brute）——攻击者猜的每一发都是情报
 *   · 站主 IP（owner_ips）豁免；空 secret（正常未登录跳转）不计数
 * ========================================================== */
function panel_guard() {
    if (session_status() === PHP_SESSION_ACTIVE) { /* no-op */ }
    $secret = isset($_GET['secret']) ? (string)$_GET['secret'] : (isset($_POST['secret']) ? (string)$_POST['secret'] : '');
    if ($secret === '') { return; }                 /* 没带 secret：正常跳转，不算爆破 */
    if (is_admin_cookie()) { return; }              /* 已登录会话：放行 */
    if (is_admin()) { return; }                     /* secret 正确：放行 */

    /* 错 secret —— 计数 + 记录 */
    $ip = client_ip();
    /* 豁免判定需要 DB，但调用点早于页面自建连接 → guard 自己开一条短连接 */
    $dc = db_config();
    $m = @new mysqli($dc['host'], $dc['user'], $dc['pass'], $dc['name']);
    if ($m && !$m->connect_errno) {
        $own = owner_ips_load($m);
        if (owner_ip_is($own, $ip)) { $m->close(); return; }   /* 站主自己输错不锁 */
        $m->close();
    }
    $hf = sys_get_temp_dir() . '/pg_' . md5($ip) . '.json';
    $now = time();
    $hits = array();
    $rf = @file_get_contents($hf);
    if (is_string($rf)) {
        foreach (explode(',', trim($rf)) as $tsv) {
            if ((int)$tsv > $now - 60) { $hits[] = (int)$tsv; }
        }
    }
    $hits[] = $now;
    @file_put_contents($hf, implode(',', $hits));

    /* 双写诱饵战果日志（与 hp_collect 的 hp_lures 同格式） */
    $rec = array(
        'time' => date('Y-m-d H:i:s'), 'ip' => $ip, 'type' => 'panel_brute',
        'path' => substr((string)($_SERVER['REQUEST_URI'] ?? '/admin/'), 0, 120),
        'guess' => substr($secret, 0, 40),
        'ua' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
    );
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line !== false) {
        @file_put_contents(dirname(__DIR__) . '/private/hp_lures.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    if (count($hits) > 8) {
        /* 与 nginx 原生 404 字节级一致：爆破者拿不到"被限速"的反馈 */
        ini_set('default_charset', '');
        http_response_code(404);
        $nf = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n"
            . "<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n"
            . "</body>\r\n</html>\r\n";
        header_remove('Content-Type');
        header('Content-Type: text/html');
        header('Content-Length: ' . strlen($nf));
        echo $nf;
        exit;
    }
}


/* ============================================================
 * 站主 IP 名单（统计排除自己）
 *
 * 站主自己反复刷新页面会把趋势图刷高，数据就失真了。
 * 名单存在 mn_settings.owner_ips（TEXT，逗号分隔），支持两种写法：
 *   · 精确 IP      1.2.3.4
 *   · 前缀通配     1.2.3.*      （家用宽带 IP 常变动，按段排除更实用）
 * 登录后台时自动把当前 IP 记入名单，后台可查看 / 手动增删。
 * ========================================================== */

/* 把逗号分隔的字符串解析成「IP => true」的集合。
   只接受合法字符集（数字/十六进制/点/冒号 + 结尾可选星号），
   非法条目直接丢弃 —— 名单值会出现在后台 HTML 里，这里做兜底防注入。 */
/**
 * 严格校验：IP / 通配符前缀是否合法。
 * 接受：
 *   · IPv4 精确      1.2.3.4
 *   · IPv4 通配符    1.2.3.*  1.2.*  1.*  （* 只能出现在末尾）
 *   · IPv6 精确      ::1  /  2404:2280:1c8:0:3::21
 * 拒绝：纯字母（abc）、段数不对（1.2.3）、越界（999.999.999.999）、以 * 开头的（*.1.2.3）
 */
function owner_ip_valid($ip) {
    $ip = trim((string) $ip);
    if ($ip === '' || strlen($ip) > 45) { return false; }

    /* ---- 通配符形式：a.b.c.* / a.b.* / a.* ---- */
    if (substr($ip, -1) === '*') {
        $base = rtrim($ip, '*');
        $base = rtrim($base, '.');
        if ($base === '' || strpos($base, '*') !== false) { return false; }
        /* 剩余必须是 1~4 段数字，每段 0-255 */
        if (!preg_match('/^\d{1,3}(?:\.\d{1,3}){0,3}$/', $base)) { return false; }
        foreach (explode('.', $base) as $seg) {
            $v = (int) $seg;
            if ($v < 0 || $v > 255) { return false; }
            if (strlen($seg) > 1 && $seg[0] === '0') { return false; }
        }
        return true;
    }

    /* ---- IPv6 精确 ---- */
    if (strpos($ip, ':') !== false) {
        if (!preg_match('/^[0-9A-Fa-f:]{2,45}$/', $ip)) { return false; }
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { return false; }
        return true;
    }

    /* ---- IPv4 精确：必须 4 段 ---- */
    if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $ip)) { return false; }
    foreach (explode('.', $ip) as $seg) {
        $v = (int) $seg;
        if ($v < 0 || $v > 255) { return false; }
        if (strlen($seg) > 1 && $seg[0] === '0') { return false; }
    }
    return true;
}

function owner_ips_parse($raw) {
    $set = array();
    foreach (explode(',', (string)$raw) as $ip) {
        $ip = trim($ip);
        if ($ip === '') continue;
        if (!function_exists('owner_ip_valid')) { continue; }
        if (!owner_ip_valid($ip)) continue;   /* 严格校验，挡掉 abc / 1.2.3 / 999.* */
        $set[$ip] = true;
    }
    return $set;
}

/* 读取名单（读不到则返回空数组，不影响主流程） */
function owner_ips_load($mysqli) {
    if (!$mysqli || (isset($mysqli->connect_errno) && $mysqli->connect_errno)) return array();
    $rs = @$mysqli->query("SELECT value FROM mn_settings WHERE name='owner_ips' LIMIT 1");
    if (!$rs) return array();
    $row = $rs->fetch_row();
    if (!$row) return array();
    return owner_ips_parse($row[0]);
}

/* 写回名单（保持插入顺序，便于裁剪最旧的）。
   写之前再过滤一遍：client_ip() 取的是请求头，理论上可被伪造，
   这里兜底保证入库的永远只是合法 IP 串。 */
function owner_ips_save($mysqli, $set) {
    if (!$mysqli || (isset($mysqli->connect_errno) && $mysqli->connect_errno)) return false;
    $set  = owner_ips_parse(implode(',', array_keys($set)));
    $val  = implode(',', array_keys($set));
    $stmt = $mysqli->prepare("INSERT INTO mn_settings (name, value) VALUES ('owner_ips', ?) ON DUPLICATE KEY UPDATE value=VALUES(value)");
    if (!$stmt) return false;
    $stmt->bind_param('s', $val);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/* 判断某个 IP 是否命中站主名单 */
function owner_ip_is($set, $ip) {
    if ($ip === '' || $ip === '0.0.0.0' || empty($set)) return false;
    if (isset($set[$ip])) return true;
    foreach ($set as $pat => $unused) {
        $star = strpos($pat, '*');
        if ($star !== false && $star > 0 && substr($ip, 0, $star) === substr($pat, 0, $star)) {
            return true;
        }
    }
    return false;
}

/* 登录成功时记住当前 IP。最多保留 10 条，超出则丢最旧的。 */
function owner_ips_remember($mysqli, $ip) {
    $ip = trim((string)$ip);
    if ($ip === '' || $ip === '0.0.0.0') return;
    $set = owner_ips_load($mysqli);
    if (isset($set[$ip])) return;
    $set[$ip] = true;
    if (count($set) > 10) {
        $keys = array_keys($set);
        $keys = array_slice($keys, count($keys) - 10);   /* 只留最后 10 个 */
        $set  = array();
        foreach ($keys as $k) $set[$k] = true;
    }
    owner_ips_save($mysqli, $set);
}

/* UA 探测 */
function client_kind() {
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
    if (preg_match('/MicroMessenger/i', $ua)) return 'wechat';
    if (preg_match('/QQ\//i', $ua))           return 'qq';
    if (preg_match('/bot|spider|crawl/i', $ua)) return 'bot';
    if (preg_match('/Mobile|iPhone|Android/i', $ua)) return 'mobile';
    return 'desktop';
}

/* ===== 以下为真实站点攻击取证 rs_guard（2026-11-03） ===== */
/* ============================================================
 * 真实站点攻击取证（rs_guard，2026-11-03）
 *
 * 背景：蜜罐层只记录「进了诱饵的人」；攻击者直接打真实 API 时，
 * nginx 访问日志没有 POST body——SQLi 语句、webshell 内容全部丢失。
 * db.php 被全部 22 个真实 API require，在这里挂签名扫描：
 *   · 扫 URI / query / POST / 原始 body（≤64KB，multipart 跳过）/ UA
 *   · 扫上传文件头部 2KB（真 webshell 上传的直接取证）
 *   · 命中 → 写 private/rs_attacks.jsonl（owner 标记，供面板与告警）
 * 性能：无命中的正常请求只花一次 preg 扫描（输入截断 16KB）。
 * 安全：只读不改；任何异常静默吞掉，绝不影响业务请求。
 * ========================================================== */
function rs_sigs($s) {
    static $rules = null;
    if ($rules === null) {
        $rules = array(
            'sqli'    => '~(union[\s+%20]+select|select[\s+%20`]{1,4}.{0,40}from[\s+%20`]|information_schema|sleep\s*[\(%28]|benchmark\s*[\(%28]|or[\s%27"0-9a-z]{0,4}1\s*=\s*1|and\s+1\s*=\s*2|\'\s*(or|and)\s+\'|xp_cmdshell|load_file|into\s+outfile|/\*!)~i',
            'xss'     => '~(<script|javascript\s*:|on(error|load|focus|mouseover|animationstart)\s*=|<svg|<img[^>]{0,40}on[a-z]+\s*=|document\.cookie|alert\s*\(|prompt\s*\()~i',
            'cmdi'    => '~(;|\||&&|`|\$\()\s*(cat|ls|id|whoami|wget|curl|nc|bash|sh|python|perl|ruby|php|rm|mv|cp|chmod|chown|useradd|passwd)\b|/etc/(passwd|shadow|hosts|issue)|/proc/self|/bin/(ba)?sh|cmd\.asp|%0a\s*(cat|ls|id)~i',
            'trav'    => '~(\.\./|\.\.\\\\|%2e%2e%2f|%2e%2e/|\.\.%2f|etc%2f(passwd|shadow))~i',
            'shell'   => '~(<\?php|<\?=|\beval\s*\(|\bassert\s*\(|create_function|base64_decode\s*\(|str_rot13|\bsystem\s*\(|passthru|shell_exec|proc_open|popen\s*\(|\$_(POST|GET|REQUEST|COOKIE)\s*\[[^\]]*\]\s*\(|c99|r57|wso\.php|webshell|eval-stdin|tunnel\.php)~i',
            'scanner' => '~(sqlmap|nikto|nuclei|dirsearch|gobuster|feroxbuster|masscan|zgrab|zmap|acunetix|nessus|openvas|awvs|whatserver|whatweb|wpscan|metasploit|libredtail|python-requests|go-http-client|okhttp/4|curl/8\.)~i',
        );
    }
    $s = (string) $s;
    if ($s === '') { return array(); }
    if (strlen($s) > 16384) { $s = substr($s, 0, 16384); }
    $hits = array();
    foreach ($rules as $name => $re) {
        if (@preg_match($re, $s) === 1) { $hits[] = $name; }
    }
    return $hits;
}

function rs_guard() {
    if (PHP_SAPI === 'cli') { return; }
    try {
        $ip  = function_exists('client_ip') ? client_ip() : (isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '-');
        $method = isset($_SERVER['REQUEST_METHOD']) ? (string)$_SERVER['REQUEST_METHOD'] : 'GET';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '-';
        $ua  = isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '';
        $endpoint = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : basename(__FILE__);

        $fields = array();
        $fields['uri']  = $uri;
        if (!empty($_SERVER['QUERY_STRING'])) { $fields['qs'] = (string)$_SERVER['QUERY_STRING']; }
        if ($_POST)  { $fields['post'] = http_build_query($_POST); }
        $cl = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        $ct = isset($_SERVER['CONTENT_TYPE']) ? (string)$_SERVER['CONTENT_TYPE'] : '';
        if ($cl > 0 && $cl <= 65536 && stripos($ct, 'multipart') === false) {
            $raw = @file_get_contents('php://input');
            if (is_string($raw) && $raw !== '') { $fields['body'] = $raw; }
        }
        if ($ua !== '') { $fields['ua'] = $ua; }

        /* 上传文件：扫名字 + 头 2KB（webshell 取证关键）
           ⚠ 字段名带 [] 时（files[]）$_FILES 的 name/tmp_name 是**数组**，
           直接 (string) 会触发 Array to string conversion，把字面量 "Array" 写进取证记录 ——
           等于污染战果（2026-11-29 从 error.log 的 PHP Warning 发现）。 */
        if (!empty($_FILES)) {
            foreach ($_FILES as $fk => $f) {
                if (!is_array($f)) { continue; }
                $names = isset($f['name']) ? $f['name'] : '';
                $tmps  = isset($f['tmp_name']) ? $f['tmp_name'] : '';
                $names = is_array($names) ? $names : array($names);
                $tmps  = is_array($tmps) ? $tmps : array($tmps);
                foreach ($names as $i => $nm) {
                    if (!is_string($nm) || $nm === '') { continue; }
                    $fields['file:name:' . $fk . ':' . $i] = $nm;
                }
                foreach ($tmps as $i => $tmp) {
                    if (!is_string($tmp) || $tmp === '') { continue; }
                    if (@is_uploaded_file($tmp)) {
                        $head = @file_get_contents($tmp, false, null, 0, 2048);
                        if (is_string($head) && $head !== '') { $fields['file:head:' . $fk . ':' . $i] = $head; }
                    }
                }
            }
        }

        $all = array(); $detail = array();
        foreach ($fields as $fname => $val) {
            $sig = rs_sigs($val);
            if (!$sig) { continue; }
            foreach ($sig as $x) {
                $key = (strpos($fname, 'file:') === 0) ? $x . '_file' : $x;
                $all[$key] = true;
            }
            if (count($detail) < 6) {
                $detail[] = array('f' => $fname, 's' => $sig,
                                  'sample' => mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$val), 0, 400));
            }
        }
        if (!$all) { return; }
        $sigs = array_keys($all);

        /* 站主标记（含号主渗透测试 IP）：短连接读 owner_ips */
        $owner = 0;
        try {
            $dc = db_config();
            $m = @new mysqli($dc['host'], $dc['user'], $dc['pass'], $dc['name']);
            if ($m && !$m->connect_errno) {
                $own = owner_ips_load($m);
                if (owner_ip_is($own, $ip)) { $owner = 1; }
                $m->close();
            }
        } catch (Exception $e) { /* 忽略 */ }

        /* 去抖：同 IP+同类签名 120 秒内只记一条 */
        $dk = sys_get_temp_dir() . '/rsd_' . md5($ip . '|' . implode(',', $sigs));
        if (is_file($dk) && time() - (int)@filemtime($dk) < 120) { return; }
        @file_put_contents($dk, (string)time());

        $rec = array(
            'time' => date('Y-m-d H:i:s'), 'ip' => $ip, 'method' => $method,
            'endpoint' => $endpoint, 'uri' => mb_substr($uri, 0, 300),
            'sigs' => $sigs, 'detail' => $detail,
            'ua' => mb_substr($ua, 0, 200), 'cl' => $cl, 'owner' => $owner,
        );
        $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) { return; }
        $base = dirname(__DIR__);
        $out = $base . '/private/rs_attacks.jsonl';
        $new = !is_file($out);
        @file_put_contents($out, $line . "\n", FILE_APPEND | LOCK_EX);
        if ($new) { @chmod($out, 0660); @chgrp($out, 'www-data'); }
    } catch (Throwable $e) {
        /* 取证绝不能影响业务 */
    }
}
rs_guard();
