<?php
define('MN_CARD', true);
/**
 * 蜜罐收集器 v5 —— 专属诱饵引擎 + 取证级日志
 *
 * v4→v5 的变化（2026-11-02，基于捕获数据分析）：
 *   数据面：1334 次命中里只有 11 个 POST——攻击者全是"摸一把就走"的盲扫，
 *   因为我们的响应一眼假：.git/* 全回同一份 HTML、webshell 探测全 404、
 *   wp-login 没有 WordPress 错误页、eval-stdin 直接 404 把 libredtail 蠕虫吓走。
 *   本轮针对性做「专属诱饵」，让攻击者留下来、用起来，把攻击方式喂给我们：
 *     A. 假 Webshell 全家桶（xup/c99/r57/wso/cmd/tunnel…）：登录表单→收字典口令
 *        →假控制台→收命令→命令里的 wget/curl 地址=攻击者基础设施（金数据）
 *     B. .git 真实响应：HEAD/config/packed-refs 给真格式，冷门文件给 404
 *        （gitdump 这类工具会当真的继续拖，完整提取序列全被记录）
 *     C. WordPress 行为仿真：wp-login 错误页+cookie、xmlrpc listMethods 真列表
 *     D. eval-stdin：POST 回 200 空=「代码执行成功」，蠕虫回头下命令我们收 payload
 *     E. .env 变体差异化 + actuator/env 带假凭据（全部挂 canary 信标）
 *     F. /uploads/ 假目录列表（列出"前人留下的马"→ 点进 A）
 *   高价值事件（口令/命令/上传/攻击者URL）双写 private/hp_lures.jsonl 供面板展示。
 *
 * 安全红线：绝不执行任何收到的代码/命令；上传内容不落盘；响应全部内存生成；
 *           自己的真实凭据永不出现；日志里我们自己的 token 一律脱敏。
 */
$t0 = microtime(true);

$token = isset($_SERVER['HP_TOKEN']) ? $_SERVER['HP_TOKEN']
       : (isset($_SERVER['HTTP_X_HP_TOKEN']) ? $_SERVER['HTTP_X_HP_TOKEN'] : '');
$base = dirname(__DIR__);
$expect = trim((string) @file_get_contents($base . '/private/hp_token.txt'));
if ($expect === '' || !hash_equals($expect, (string) $token)) {
    http_response_code(404);
    exit;
}

$ip   = !empty($_SERVER['HP_REAL_IP']) ? $_SERVER['HP_REAL_IP']
      : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '-');
$ru   = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '-';
$path = preg_replace('/\?.*$/', '', $ru);
$show_path = $path;   /* 展示用路径（诱饵随机化后覆盖） */
$qs   = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
$proto  = isset($_SERVER['SERVER_PROTOCOL']) ? (string) $_SERVER['SERVER_PROTOCOL'] : '';
if (isset($_SERVER['HTTP2']) && $_SERVER['HTTP2'] === 'h2') { $proto = 'HTTP/2'; }
$tls = '';
if (!empty($_SERVER['SSL_PROTOCOL'])) {
    $tls = $_SERVER['SSL_PROTOCOL'] . (isset($_SERVER['SSL_CIPHER']) ? ' / ' . $_SERVER['SSL_CIPHER'] : '');
}

/* ---------- 请求头 ---------- */
$want = array(
    'user-agent' => 'ua', 'accept' => 'accept', 'accept-language' => 'accept_lang',
    'accept-encoding' => 'accept_enc', 'accept-charset' => 'accept_charset',
    'connection' => 'connection', 'referer' => 'referer', 'cookie' => 'cookie',
    'authorization' => 'authorization', 'content-type' => 'content_type',
    'content-length' => 'content_len', 'x-forwarded-for' => 'xff', 'x-real-ip' => 'x_real_ip',
    'x-forwarded-host' => 'xfh', 'x-original-url' => 'x_original_url',
    'host' => 'host', 'cache-control' => 'cache_control', 'pragma' => 'pragma',
    'upgrade-insecure-requests' => 'upgrade_insecure', 'x-requested-with' => 'x_requested_with',
    'from' => 'from_hdr', 'te' => 'te', 'dnt' => 'dnt',
    'true-client-ip' => 'true_client_ip', 'cf-connecting-ip' => 'cf_ip', 'cf-ray' => 'cf_ray',
    'sec-fetch-mode' => 'sec_fetch_mode', 'sec-fetch-site' => 'sec_fetch_site',
    'sec-fetch-dest' => 'sec_fetch_dest', 'sec-ch-ua' => 'sec_ch_ua',
    'x-http-method-override' => 'method_override', 'range' => 'range',
    'x-php-obfuscated-with' => 'php_obf',
);
$hdr = array();
$allkeys = array();
foreach ($_SERVER as $k => $v) {
    if (strpos($k, 'HTTP_') !== 0) { continue; }
    $name = strtolower(str_replace('_', '-', substr($k, 5)));
    $allkeys[] = $name;
    if (isset($want[$name]) && $v !== '') { $hdr[$want[$name]] = mb_substr((string) $v, 0, 400); }
}
if ($allkeys) { $hdr['_all'] = array_values(array_unique($allkeys)); }

/* ---------- 请求体（v5：预览上限 3000 → 8000，payload 完整度优先） ---------- */
$body_raw = '';
if (in_array($method, array('POST', 'PUT', 'PATCH'), true)) {
    $body_raw = (string) @file_get_contents('php://input');
    if ($body_raw === '' && !empty($_POST)) { $body_raw = http_build_query($_POST); }
}

/* ---------- 脱敏：绝不在日志里留下我们自己的凭据/信标 ---------- */
function hp_scrub($s) {
    if ($s === '' || $s === null) { return (string) $s; }
    $s = preg_replace('/(hb_token|hp_token|admin_login|secret=|access_token=|token=)[^&"\'\s]{0,64}/i', '$1***', $s);
    $s = preg_replace('/(Bearer|Basic)\s+[A-Za-z0-9+\/=_.\-]{6,}/i', '$1 ***', $s);
    $s = preg_replace('/sk-[A-Za-z0-9]{12,}/', 'sk-***', $s);
    $s = preg_replace('/(mn_admin=)[^;\s]{4,}/i', '$1***', $s);
    return $s;
}
foreach ($hdr as $k => $v) {
    if ($k === '_all' || !is_string($v)) { continue; }
    $hdr[$k] = hp_scrub($v);
}
$qs_safe = hp_scrub($qs);
$body_preview = mb_substr(hp_scrub($body_raw), 0, 8000);

/* ---------- 分类（v5 扩充：假马家族 + adminer 等） ---------- */
$p = strtolower($path);
$cat = 'probe';
$lure = '';
/* v5：webshell 家族判定放在最前——/wp-admin/wso.php 这类「wp 目录里的马」
   攻击者期待的是马的登录框，不是 wp 登录页 */
if (strpos($p, '.ssh/config') !== false || strpos($p, '/deploy/ansible') !== false
        || strpos($p, '/.kube/config') !== false || strpos($p, 'docs/internal') !== false
        || preg_match('#^/hosts$#', $p) || strpos($p, 'etc/hosts') !== false || strpos($p, 'ansible/hosts') !== false
        || strpos($p, 'inventory') !== false) { $cat = 'lateral'; }
elseif (strpos($p, 'shell') !== false || strpos($p, 'c99') !== false || strpos($p, 'r57') !== false || strpos($p, 'cmd.php') !== false || strpos($p, 'tunnel') !== false || strpos($p, 'eval') !== false || strpos($p, 'webshell') !== false || strpos($p, 'xup') !== false || strpos($p, 'gzweb') !== false || strpos($p, 'wso') !== false || strpos($p, 'b374k') !== false || strpos($p, 'indoxploit') !== false || strpos($p, 'anjing') !== false || strpos($p, 'stnc') !== false || strpos($p, 'idc.php') !== false || strpos($p, 'mysk') !== false || strpos($p, '/backdoor') !== false || strpos($p, 'dzs') !== false || strpos($p, 'madspot') !== false || strpos($p, 'zhacker') !== false || strpos($p, 'tryag') !== false || strpos($p, 'egysy') !== false || strpos($p, 'anux') !== false || strpos($p, 'jawaz') !== false || strpos($p, 'alkonect') !== false || strpos($p, 'morocco') !== false || strpos($p, 'gaza') !== false || strpos($p, 'indoext') !== false) { $cat = 'webshell'; }
elseif (strpos($p, 'wp-') !== false || strpos($p, 'xmlrpc') !== false || strpos($p, 'wordpress') !== false) { $cat = 'wordpress'; }
elseif (strpos($p, 'owa') !== false || strpos($p, 'exchange') !== false || strpos($p, 'autodiscover') !== false || strpos($p, 'proxylogon') !== false || strpos($p, 'rpcwithcert') !== false || strpos($p, 'certauth') !== false || strpos($p, '/adfs') !== false) { $cat = 'exchange'; }
elseif (strpos($p, 'phpmyadmin') !== false || strpos($p, '/pma/') !== false || strpos($p, 'myadmin') !== false || strpos($p, 'phppgadmin') !== false || strpos($p, 'administrator') !== false || strpos($p, 'adminer') !== false) { $cat = 'admin_panel'; }
elseif (strpos($p, '.env') !== false || strpos($p, 'id_rsa') !== false || strpos($p, 'id_ed25519') !== false || strpos($p, 'id_dsa') !== false || strpos($p, '.ssh') !== false || strpos($p, 'bash_history') !== false || strpos($p, '/shadow') !== false || strpos($p, '.aws') !== false || strpos($p, '.npmrc') !== false || strpos($p, '.htpasswd') !== false || strpos($p, 'wp-config.php.') !== false) { $cat = 'secret'; }
elseif (strpos($p, '.git') !== false || strpos($p, '.svn') !== false || strpos($p, '.hg/') !== false || strpos($p, 'composer.json') !== false) { $cat = 'repo'; }
elseif (substr($p, -4) === '.sql' || strpos($p, '.sql.gz') !== false || strpos($p, 'backup') !== false || strpos($p, 'dump') !== false || substr($p, -4) === '.zip' || substr($p, -3) === '.gz' || substr($p, -4) === '.tar' || strpos($p, '.bak') !== false || substr($p, -4) === '.7z' || substr($p, -4) === '.rar') { $cat = 'backup'; }
elseif (strpos($p, 'openapi') !== false || strpos($p, 'swagger') !== false || strpos($p, 'api-docs') !== false
        || strpos($p, 'graphql') !== false || strpos($p, 'graphiql') !== false || strpos($p, 'apidoc') !== false
        || strpos($p, 'redoc') !== false || strpos($p, 'api/v1') !== false || strpos($p, 'api/v2') !== false) { $cat = 'api_doc'; }
elseif (strpos($p, 'dockerfile') !== false || strpos($p, 'docker-compose') !== false || strpos($p, 'docker/') !== false
        || strpos($p, 'kube') !== false || strpos($p, 'k8s') !== false || strpos($p, 'jenkinsfile') !== false
        || strpos($p, '.dockerignore') !== false || strpos($p, 'proc/self/environ') !== false) { $cat = 'container'; }
elseif (strpos($p, 'package.json') !== false || strpos($p, 'package-lock') !== false || strpos($p, 'yarn.lock') !== false
        || strpos($p, 'composer.lock') !== false || strpos($p, 'pnpm-lock') !== false || strpos($p, 'go.sum') !== false
        || strpos($p, 'requirements.txt') !== false || strpos($p, 'gemfile') !== false || strpos($p, 'cargo.toml') !== false) { $cat = 'package_lock'; }
elseif (strpos($p, 'error_log') !== false || strpos($p, 'error.log') !== false || strpos($p, 'debug.log') !== false
        || strpos($p, 'access.log') !== false || strpos($p, 'app.log') !== false || strpos($p, 'laravel.log') !== false
        || strpos($p, 'php_error') !== false || strpos($p, 'auth.log') !== false || strpos($p, 'secure') !== false) { $cat = 'log_leak'; }
elseif (strpos($p, 'elfinder') !== false || strpos($p, 'filemanager') !== false || strpos($p, 'filebrowser') !== false
        || strpos($p, 'webftp') !== false || strpos($p, 'apiclient') !== false || strpos($p, 'filebrowser/') !== false
        || strpos($p, 'file-manage') !== false || strpos($p, 'fileman') !== false) { $cat = 'file_mgr'; }
elseif (strpos($p, 'prometheus') !== false || strpos($p, 'zabbix') !== false || strpos($p, 'cacti') !== false
        || strpos($p, 'metrics') !== false
        || strpos($p, 'nginx_status') !== false || strpos($p, 'stub_status') !== false || strpos($p, 'fpm-status') !== false
        || strpos($p, 'php-fpm-status') !== false || strpos($p, 'status.php') !== false || strpos($p, 'healthcheck') !== false
        || strpos($p, 'health-check') !== false) { $cat = 'monitor'; }
elseif (strpos($p, 'meta-data') !== false || strpos($p, 'metadata') !== false || strpos($p, 'computeMetadata') !== false
        || strpos($p, 'user-data') !== false || strpos($p, 'identity/v1') !== false || strpos($p, 'openid/1') !== false) { $cat = 'cloud_meta'; }
elseif (strpos($p, 'jndi') !== false || strpos($p, 'ldap://') !== false || strpos($p, 'rmi://') !== false
        || strpos($p, 'iiop://') !== false || strpos($p, 'dnslog') !== false || strpos($p, 'interactsh') !== false
        || strpos($p, '.oast') !== false || strpos($p, 'burpcollaborator') !== false) { $cat = 'ssrf_probe'; }
elseif (strpos($p, 'phpinfo') !== false) { $cat = 'phpinfo'; }
elseif (strpos($p, 'actuator') !== false || strpos($p, 'eureka') !== false || strpos($p, 'druid') !== false || strpos($p, 'solr') !== false || strpos($p, 'geoserver') !== false || strpos($p, 'thinkphp') !== false || strpos($p, 'vendor') !== false || strpos($p, 'phpunit') !== false || strpos($p, 'laravel') !== false || strpos($p, 'telescope') !== false || strpos($p, 'ueditor') !== false || strpos($p, 'struts') !== false || strpos($p, 'h2-console') !== false || strpos($p, 'jmx') !== false || strpos($p, 'invoker') !== false || strpos($p, 'web-console') !== false || strpos($p, '_profiler') !== false) { $cat = 'app_vuln'; }
elseif (strpos($p, 'kibana') !== false || strpos($p, 'grafana') !== false || strpos($p, 'portainer') !== false || strpos($p, 'n8n') !== false || strpos($p, 'dify') !== false || strpos($p, '_catalog') !== false || strpos($p, '/harbor') !== false || strpos($p, '_cat/') !== false) { $cat = 'infra_panel'; }
elseif (strpos($p, 'seeyon') !== false || strpos($p, 'weaver') !== false || strpos($p, 'tongda') !== false || strpos($p, 'landray') !== false || strpos($p, 'gcadmin') !== false) { $cat = 'cn_oa'; }
elseif (strpos($p, 'goform') !== false || strpos($p, 'hnap1') !== false || strpos($p, 'setup.cgi') !== false || strpos($p, 'tmunblock') !== false || strpos($p, 'sdk/weblanguage') !== false || strpos($p, '/boaform') !== false) { $cat = 'iot'; }
elseif (strpos($p, 'install') !== false || strpos($p, 'setup') !== false) { $cat = 'install'; }
elseif (strpos($p, 'cgi-bin') !== false || strpos($p, 'server-status') !== false || strpos($p, 'server-info') !== false) { $cat = 'server_enum'; }
elseif (strpos($p, 'timthumb') !== false || strpos($p, 'phpthumb') !== false || strpos($p, 'uploadify') !== false || strpos($p, 'ewebeditor') !== false || strpos($p, 'catchimage') !== false) { $cat = 'upload_vuln'; }

/* ---------- 扩展名合理性闸门（第九轮修复保留） ---------- */
if (preg_match('#\.(zip|tar|gz|tgz|7z|rar|sql|bak|old)$#', $p)) {
    $is_real_backup = preg_match('#(^|/)(www|website|web|db|data|backup|dump|mysqldump|corp|prod)([-_.0-9a-z]*)?\.(zip|sql|sql\.gz|tar\.gz|tgz|7z|rar|tar|gz|bak|old)$#', $p)
                   || preg_match('#[0-9]{6,}#', basename($p));
    if (!$is_real_backup) {
        $stem = preg_replace('#\.(tar|zip|7z|rar|sql|bak|old)(\.gz)?$#', '', $p);
        $stem = preg_replace('#\.(zip|7z|rar|sql|bak|old)$#', '', $stem);
        if (preg_match('#(wp-admin|wp-login|wp-content|phpmyadmin|/pma|administrator|autodiscover|xmlrpc|/setup|manager/html|owa/|/console|actuator|druid|/solr|kibana|grafana)#', $stem)) {
            $cat = 'probe';
            $force404 = true;
        }
    }
}
if (!isset($force404)) { $force404 = false; }

/* ---------- 首次见面？ ---------- */
$first_seen = false;
$seen_file = $base . '/private/hp_seen_ip.txt';
if (!is_readable($seen_file)) { @file_put_contents($seen_file, "\n"); }
$known_ips = (string) @file_get_contents($seen_file);
if (strpos($known_ips, "\n" . $ip . "\n") === false) {
    $first_seen = true;
    @file_put_contents($seen_file, $ip . "\n", FILE_APPEND | LOCK_EX);
}

/* ---------- 高价值事件双写（面板「诱饵战果」数据源） ---------- */
function hp_lure($type, $extra = array()) {
    global $base, $ip, $path, $method, $hdr;
    $rec = array('time' => date('Y-m-d H:i:s'), 'ip' => $ip, 'type' => $type,
                 'path' => mb_substr($path, 0, 200), 'ua' => isset($hdr['ua']) ? mb_substr($hdr['ua'], 0, 200) : '-');
    foreach ($extra as $k => $v) { $rec[$k] = $v; }
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line !== false) {
        @file_put_contents($base . '/private/hp_lures.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
/* 从攻击者命令/内容里提取外部 URL —— 攻击者基础设施，最值钱的情报。
   v5.1：libredtail 类载荷是 eval(base64_decode("..."))，先解出长 base64 段再提 URL。 */
function hp_ext_urls($s) {
    $out = array();
    $scan = (string) $s;
    /* 解 ≥24 字符的 base64 串（去掉 padding 干扰），解出来含 http 才并入扫描面 */
    if (preg_match_all('#[A-Za-z0-9+/]{24,}={0,2}#', $scan, $bm)) {
        foreach ($bm[0] as $b64) {
            $dec = base64_decode($b64, true);
            if ($dec !== false && stripos($dec, 'http') !== false) {
                $scan .= "\n" . $dec;
            }
        }
    }
    if (preg_match_all('#https?://[^\s"\'<>|;)]{4,120}#i', $scan, $m)) {
        foreach ($m[0] as $u) {
            $h = parse_url($u, PHP_URL_HOST);
            if ($h && !preg_match('/(sunxiaohu\.top|schema\.org|w3\.org|php\.net|wordpress\.org|nginx\.org|example\.(com|org|net|test)|localhost|127\.0\.0\.1)$/i', $h)) {
                $out[] = $u;
            }
        }
    }
    return array_values(array_unique($out));
}

$rec = array(
    'v' => 5,
    't' => time(),
    'time' => date('Y-m-d H:i:s'),
    'ip' => $ip,
    'rport' => isset($_SERVER['REMOTE_PORT']) ? (int) $_SERVER['REMOTE_PORT'] : 0,
    'sport' => isset($_SERVER['SERVER_PORT']) ? (int) $_SERVER['SERVER_PORT'] : 0,
    'method' => $method,
    'path' => mb_substr($path, 0, 300),
    'qs' => mb_substr($qs_safe, 0, 600),
    'proto' => $proto,
    'tls' => $tls,
    'cat' => $cat,
    'hdr' => $hdr,
    'body' => $body_preview,
    'body_len' => strlen($body_raw),
    'ua' => isset($hdr['ua']) ? $hdr['ua'] : '-',
    'first' => $first_seen,
);

/* ---------- 输出 ---------- */
function hp_log($code, $bytes) {
    global $rec, $t0, $base;
    $rec['resp'] = $code;
    $rec['bytes'] = $bytes;
    $rec['took_ms'] = (int) round((microtime(true) - $t0) * 1000);
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
        $rec['path'] = @iconv('UTF-8', 'UTF-8//IGNORE', $rec['path']);
        $rec['body'] = @iconv('UTF-8', 'UTF-8//IGNORE', $rec['body']);
        $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    if ($line !== false) {
        @file_put_contents($base . '/private/hp_hits.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
function hp_out($code, $ctype, $body, $extra_headers = array()) {
    static $noise_done = false;
    global $ip;
    if (!$noise_done) {
        $noise_done = true;
        /* v5 修正：Server 头按 IP 稳定（同一攻击者看到的永远一致）——
           每次随机反而是蜜罐指纹（第九轮渗透思路延伸） */
        $servers = array('nginx/1.18.0', 'nginx/1.24.0', 'nginx/1.20.1', 'Apache/2.4.41 (Ubuntu)',
                         'nginx/1.22.1', 'nginx/1.16.1', 'Apache/2.4.29 (Ubuntu)');
        header('Server: ' . $servers[crc32($ip) % count($servers)]);
        header('X-Request-Id: ' . bin2hex(random_bytes(8)));
        header('X-Cache: ' . (random_int(0, 1) ? 'HIT' : 'MISS'));
    }
    if ($code === 404) {
        /* 反神谕：404 与真实层字节级同构——无版本 Server、无噪声头、无 charset */
        http_response_code(404);
        header_remove('Server');            /* 回到 nginx 原生 server: nginx（tokens off）*/
        header_remove('X-Request-Id');
        header_remove('X-Cache');
        ini_set('default_charset', '');    /* 阻止 PHP 给 text/html 追加 ;charset=UTF-8 */
        header_remove('Content-Type');
        header('Content-Type: text/html');
        header('Content-Length: ' . strlen($body));
        hp_log(404, strlen($body));
        echo $body;
        exit;
    }
    http_response_code($code);
    header('Content-Type: ' . $ctype . '; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($extra_headers as $h) {
        /* Set-Cookie 必须允许重复（header 第二参数 false），否则多个 cookie 只剩最后一个 */
        if (stripos($h, 'Set-Cookie:') === 0) { header($h, false); }
        else { header($h); }
    }
    hp_log($code, strlen($body));
    echo $body;
    exit;
}

$nf404 = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";   /* 与 nginx 原生 404 字节级一致（十三轮反神谕） */
$host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/[^A-Za-z0-9.\-:]/', '', (string) $_SERVER['HTTP_HOST']) : 'localhost';

/* 通用假登录页（后台面板类诱饵） */
$fake_login = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>登录 — 管理后台</title>'
  . '<style>body{font:14px/1.6 "Microsoft YaHei",sans-serif;background:#f1f1f1;margin:0;padding:60px 16px}'
  . '.box{max-width:340px;margin:0 auto;background:#fff;padding:26px;border-radius:6px;box-shadow:0 1px 3px rgba(0,0,0,.13)}'
  . 'h1{font-size:18px;margin:0 0 18px;text-align:center}.f{margin-bottom:14px}'
  . 'label{display:block;font-size:12px;color:#666;margin-bottom:4px}'
  . 'input{width:100%;padding:7px 9px;border:1px solid #ccc;border-radius:3px;box-sizing:border-box;font-size:14px}'
  . 'button{width:100%;padding:9px;background:#2271b1;border:0;color:#fff;border-radius:3px;font-size:14px;cursor:pointer}'
  . '.m{color:#666;font-size:11px;text-align:center;margin:14px 0 0}</style></head>'
  . '<body><div class="box"><h1>后台管理登录</h1>'
  . '<form method="post" action="?err=1"><div class="f"><label>用户名</label><input name="log" autocomplete="username"></div>'
  . '<div class="f"><label>密码</label><input type="password" name="pwd" autocomplete="current-password"></div>'
  . '<button type="submit">登 录</button></form>'
  . '<p class="m">系统版本 5.6.2 · 仅限授权人员访问</p></div></body></html>';

/* 通用假 phpinfo */
$fake_phpinfo = '<!doctype html><html><head><title>phpinfo()</title></head><body>'
  . '<h1>PHP Version 7.4.33</h1><table border="1" cellpadding="5">'
  . '<tr><td>System</td><td>Linux web01 5.10.0 amd64</td></tr>'
  . '<tr><td>Server API</td><td>FPM/FastCGI</td></tr>'
  . '<tr><td>Document Root</td><td>/var/www/html</td></tr>'
  . '<tr><td>Server Software</td><td>nginx/1.24.0</td></tr>'
  . '<tr><td>disable_functions</td><td>exec,passthru,shell_exec,system,proc_open,popen</td></tr>'
  . '</table></body></html>';


/* ============================================================
 * 诱饵随机化（2026-11-04）
 *   同一 IP 看到的是稳定变体（跨天轮换）→ 无法用横向对比推断真实存在性；
 *   不同 IP 看到不同变体 → 每个人眼里的"资产清单"都不一样。
 *   不改变分类语义、日志语义、响应字节长度与 404 同构性。
 * ============================================================ */
function hp_decoy_variants() {
    static $v = null;
    if ($v === null) {
        $v = array(
            'secret' => array('/.env', '/.env.bak', '/.env.local', '/.env.old', '/.env.production',
                              '/.env.save', '/env', '/.env.txt', '/app.env', '/.env.dist'),
            'repo' => array('/.git/HEAD', '/.git/config', '/.git/index', '/.git/packed-refs',
                            '/.git/refs/heads/master', '/.git/refs/heads/main', '/.git/logs/HEAD',
                            '/.git/COMMIT_EDITMSG', '/.git/description', '/.git/info/refs'),
            'backup' => array('/backup.sql', '/dump.sql', '/database.sql', '/db.sql', '/site.sql',
                              '/data.sql', '/mysql.sql', '/corp.sql', '/prod.sql', '/db_backup.sql'),
            'webshell' => array('/shell.php', '/c99.php', '/r57.php', '/b374k.php', '/wso.php',
                                '/cmd.php', '/x.php', '/upload.php', '/eval.php', '/tunnel.php'),
            'admin_panel' => array('/admin/', '/admin/login', '/manager/', '/console/', '/phpmyadmin/',
                                   '/pma/', '/panel/', '/dashboard/', '/administrator/'),
            'wordpress' => array('/wp-login.php', '/wp-admin/', '/wp-content/', '/xmlrpc.php',
                                 '/wp-includes/', '/wp-cron.php', '/wp-json/', '/wp-settings.php',
                                 '/wp-config.php', '/wp-signup.php'),
            'app_vuln' => array('/actuator/env', '/actuator/health', '/actuator/info',
                                '/server-status', '/phpinfo.php', '/api/config', '/debug/vars',
                                '/metrics', '/info'),
            'exchange' => array('/owa/', '/exchange/', '/autodiscover/autodiscover.xml',
                                '/proxylogon/', '/rpcwithcert/', '/certauth/', '/adfs/', '/ecp/'),
        );
        /* 诱饵自适应：读取 decoy_adaptive.json（由 decoy_random.py 按热度扩充） */
        $af = dirname(__DIR__) . '/private/decoy_adaptive.json';
        if (is_readable($af)) {
            $ad = json_decode((string) @file_get_contents($af), true);
            if (is_array($ad)) {
                foreach ($ad as $fam => $extra) {
                    if (!is_array($extra) || !$extra) { continue; }
                    if (!isset($v[$fam])) { $v[$fam] = array(); }
                    $v[$fam] = array_values(array_unique(array_merge($v[$fam], $extra)));
                }
            }
        }
    }
    return $v;
}

/**
 * 为该 IP 选一个稳定变体（跨天轮换）
 * @return string 变体路径（若该家族无变体则原样返回）
 */
function hp_pick_variant($cat, $path, $ip) {
    $vs = hp_decoy_variants();
    if (!isset($vs[$cat])) { hp_set_showpath($path); return $path; }
    $list = $vs[$cat];
    $day = gmdate('Y-m-d');
    $seed = $ip . '|' . $cat . '|' . $day;
    $idx = hexdec(substr(md5($seed), 0, 8)) % count($list);
    /* 命中概率：70% 返回变体，30% 保持原路径（让观察者更难建模） */
    $r = hexdec(substr(md5($seed . '|r'), 0, 4)) % 100;
    if ($r >= 92) { hp_set_showpath($path); return $path; }   /* 8% 保持原样 */
    hp_set_showpath($list[$idx]);
    return $list[$idx];
}




/* ============================================================
 * 假数据库面板（v8）：Adminer / phpMyAdmin 登录后的真实交互
 *   攻击者会列库、列表、拖 hash、跑 SQL —— 这些意图比密码更有价值
 * ============================================================ */
function hp_db_schema() {
    return array(
        'corp_prod' => array(
            'wp_users' => array(
                array('ID', 'user_login', 'user_pass', 'user_email', 'user_registered'),
                array(
                    array('1', 'admin', '$P$B8kQ2vN1xR7tL9mW4sZ6pY3dH5jF0aE2', 'admin@corp.internal', '2025-03-11 09:22:41'),
                    array('2', 'editor', '$P$Bq7Wm3nT5vX9kL2pR8sD4fG6hJ1cN0bV', 'editor@corp.internal', '2025-04-02 14:07:19'),
                    array('3', 'webmaster', '$P$Bt4Yr6uI8oP1aS3dF5gH7jK9lZ2xC4vB', 'ops@corp.internal', '2025-06-18 11:55:03'),
                ),
            ),
            'admin_users' => array(
                array('id', 'username', 'password_hash', 'role', 'last_login'),
                array(
                    array('1', 'sysadmin', 'sha256:9f2a7c4e1b8d3f6a5e0c9b2d7f4a1e8c3b6d9f2a5c8e1b4d7f0a3c6e9b2d5f8a', 'super', '2026-10-27 23:41:12'),
                    array('2', 'ops', 'sha256:1a4d7f0c3b6e9a2d5f8c1b4e7a0d3f6c9b2e5a8d1f4c7b0e3a6d9f2c5b8e1a4d', 'admin', '2026-10-28 02:15:44'),
                ),
            ),
            'orders' => array(
                array('id', 'customer_id', 'amount', 'status', 'created_at'),
                array(
                    array('88213', '1042', '1299.00', 'paid', '2026-10-26 10:12:03'),
                    array('88214', '1043', '458.50', 'paid', '2026-10-26 11:40:55'),
                    array('88215', '1044', '2299.00', 'pending', '2026-10-27 09:03:21'),
                ),
            ),
            'customers' => array(
                array('id', 'name', 'phone', 'email', 'id_card'),
                array(
                    array('1042', '张伟', '138****6621', 'zhang***@qq.com', '3401**********2317'),
                    array('1043', '李娜', '139****8834', 'li***@163.com', '3401**********8842'),
                    array('1044', '王强', '150****2219', 'wang***@gmail.com', '3401**********1156'),
                ),
            ),
            'api_keys' => array(
                array('id', 'name', 'key_prefix', 'scope', 'created_at'),
                array(
                    array('7', 'payment-gateway', 'sk_live_4f2a', 'pay:write', '2026-01-09 08:00:00'),
                    array('8', 'erp-sync', 'sk_live_9c8b', 'erp:read', '2026-02-14 12:30:00'),
                ),
            ),
            'sessions' => array(
                array('session_id', 'user_id', 'ip', 'expires_at'),
                array(
                    array('a4f2c9e1b7d8...', '1', '10.0.3.17', '2026-11-05 02:00:00'),
                    array('f8b3d1a6c2e9...', '2', '10.0.3.22', '2026-11-04 18:00:00'),
                ),
            ),
        ),
        'information_schema' => array('TABLES' => array(array('TABLE_NAME'), array(array('wp_users'), array('orders')))),
        'mysql' => array('user' => array(array('User', 'Host'), array(array('root', 'localhost'), array('app_rw', '10.0.3.%')))),
        'performance_schema' => array('threads' => array(array('THREAD_ID', 'PROCESSLIST_USER'), array(array('42', 'app_rw')))),
    );
}

function hp_db_page($title, $inner) {
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>'
        . 'body{font:13px/1.5 -apple-system,"Segoe UI",sans-serif;margin:0;background:#f5f5f5;color:#222}'
        . '.top{background:#2b2b2b;color:#ddd;padding:8px 14px;font-size:12px}'
        . '.wrap{padding:16px 18px}.h{font-size:16px;margin:0 0 12px;font-weight:600}'
        . 'table{border-collapse:collapse;background:#fff;font-size:12px;width:100%}'
        . 'th,td{border:1px solid #ddd;padding:5px 9px;text-align:left}'
        . 'th{background:#f0f0f0;font-weight:600}tr:nth-child(even) td{background:#fafafa}'
        . 'a{color:#0b5fff;text-decoration:none}.box{background:#fff;border:1px solid #ddd;padding:12px;margin-bottom:12px}'
        . 'code{background:#f0f0f0;padding:1px 5px;border-radius:3px}'
        . '.ok{color:#0a7d3b}.err{color:#b91c1c}'
        . 'textarea{width:100%;height:80px;font:12px Consolas,monospace;padding:8px;border:1px solid #ccc;box-sizing:border-box}'
        . 'button{padding:7px 14px;background:#0b5fff;color:#fff;border:0;border-radius:3px;cursor:pointer}'
        . '</style></head><body><div class="top">' . $title . ' · 127.0.0.1:3306 · utf8mb4</div>'
        . '<div class="wrap">' . $inner . '</div></body></html>';
}

/** 处理数据库面板的全部交互；返回 true 表示已处理并已输出 */
function hp_db_panel(&$cat, $p, $method, $ip, $host) {
    $is_adminer = (strpos($p, 'adminer') !== false);
    $is_pma = (strpos($p, 'phpmyadmin') !== false || strpos($p, '/pma/') !== false);
    if (!$is_adminer && !$is_pma) { return false; }

    $schema = hp_db_schema();

    /* ---- ① 登录提交 ---- */
    if ($method === 'POST') {
        $u = '';
        $pw = '';
        if (isset($_POST['auth'])) {
            $a = (array) $_POST['auth'];
            $u = isset($a['username']) ? (string) $a['username'] : '';
            $pw = isset($a['password']) ? (string) $a['password'] : '';
            $db = isset($a['db']) ? (string) $a['db'] : '';
        } else {
            $u = isset($_POST['pma_username']) ? (string) $_POST['pma_username'] : (isset($_POST['username']) ? (string) $_POST['username'] : '');
            $pw = isset($_POST['pma_password']) ? (string) $_POST['pma_password'] : (isset($_POST['password']) ? (string) $_POST['password'] : '');
            $db = isset($_POST['pma_db']) ? (string) $_POST['pma_db'] : (isset($_POST['db']) ? (string) $_POST['db'] : '');
        }
        $query = isset($_POST['query']) ? (string) $_POST['query'] : '';

        /* SQL 执行 → 记录原文 + 返回假结果 */
        if ($query !== '') {
            hp_lure('db_query', array(
                'panel' => $is_adminer ? 'adminer' : 'phpmyadmin',
                'sql' => mb_substr($query, 0, 8000),
                'sql_len' => strlen($query),
                'note' => '攻击者在数据库面板执行 SQL'
            ));
            $rows = '';
            $q = strtolower($query);
            /* 针对常见查询给"看起来对"的反馈 */
            if (strpos($q, 'wp_users') !== false || strpos($q, 'admin_users') !== false) {
                $tb = (strpos($q, 'admin_users') !== false) ? 'admin_users' : 'wp_users';
                list($cols, $data) = $schema['corp_prod'][$tb];
                $rows = '<table><tr>';
                foreach ($cols as $c) { $rows .= '<th>' . $c . '</th>'; }
                $rows .= '</tr>';
                foreach ($data as $dr) {
                    $rows .= '<tr>';
                    foreach ($dr as $dv) { $rows .= '<td>' . htmlspecialchars((string) $dv) . '</td>'; }
                    $rows .= '</tr>';
                }
                $rows .= '</table>';
                $cnt = count($data);
                $rows = '<div class="ok">' . $cnt . ' 行结果</div>' . $rows;
            } elseif (strpos($q, 'information_schema') !== false || strpos($q, 'show databases') !== false) {
                $rows = '<div class="ok">4 行结果</div><table><tr><th>Database</th></tr>';
                foreach (array_keys($schema) as $d) { $rows .= '<tr><td>' . $d . '</td></tr>'; }
                $rows .= '</table>';
            } elseif (strpos($q, 'show tables') !== false) {
                $rows = '<div class="ok">6 行结果</div><table><tr><th>Tables_in_corp_prod</th></tr>';
                foreach (array_keys($schema['corp_prod']) as $tb) { $rows .= '<tr><td>' . $tb . '</td></tr>'; }
                $rows .= '</table>';
            } else {
                $rows = '<div class="ok">查询成功，影响 0 行（0.0012 秒）</div>';
            }
            hp_out(200, 'text/html', hp_db_page(($is_adminer ? 'Adminer 4.8.1' : 'phpMyAdmin 4.9.11'),
                '<h1 class="h">SQL 命令</h1><div class="box"><form method="post">'
                . '<textarea name="query">' . htmlspecialchars($query) . '</textarea>'
                . '<p><button type="submit">执行</button></p></form></div>'
                . '<div class="box">' . $rows . '</div>'));
        }

        /* 登录 → 成功，显示库列表 */
        if ($u !== '' || $pw !== '') {
            hp_lure('db_login', array(
                'panel' => $is_adminer ? 'adminer' : 'phpmyadmin',
                'user' => mb_substr($u, 0, 60),
                'password' => mb_substr($pw, 0, 120),
                'db' => mb_substr($db, 0, 60),
                'note' => '数据库面板登录'
            ));
            $inner = '<h1 class="h">数据库: 127.0.0.1</h1><div class="box">'
                . '<b>选择数据库</b><table><tr><th>数据库</th><th>表数量</th><th>大小</th></tr>';
            foreach ($schema as $dn => $tabs) {
                $inner .= '<tr><td><a href="?db=' . urlencode($dn) . '">' . $dn . '</a></td>'
                    . '<td>' . count($tabs) . '</td><td>' . (12 + count($tabs) * 3) . '.4 MiB</td></tr>';
            }
            $inner .= '</table></div>'
                . '<div class="box"><b>SQL 命令</b><form method="post">'
                . '<textarea name="query" placeholder="SELECT * FROM wp_users"></textarea>'
                . '<p><button type="submit">执行</button></p></form></div>';
            hp_out(200, 'text/html', hp_db_page(($is_adminer ? 'Adminer 4.8.1' : 'phpMyAdmin 4.9.11'), $inner));
        }
        return false;
    }

    /* ---- ② 列库 / 列表 / 拉数据 ---- */
    $db = isset($_GET['db']) ? (string) $_GET['db'] : '';
    $sel = isset($_GET['select']) ? (string) $_GET['select'] : '';
    $sqlg = isset($_GET['sql']) ? (string) $_GET['sql'] : '';

    if ($sqlg !== '') {
        hp_lure('db_query', array('panel' => $is_adminer ? 'adminer' : 'phpmyadmin',
            'sql' => mb_substr($sqlg, 0, 8000), 'via' => 'GET', 'note' => 'SQL（GET 方式）'));
        hp_out(200, 'text/html', hp_db_page(($is_adminer ? 'Adminer 4.8.1' : 'phpMyAdmin 4.9.11'),
            '<h1 class="h">SQL 命令</h1><div class="box ok">查询成功，0 行结果</div>'));
    }

    if ($sel !== '' && isset($schema['corp_prod'][$sel])) {
        list($cols, $data) = $schema['corp_prod'][$sel];
        hp_lure('db_table_read', array('panel' => $is_adminer ? 'adminer' : 'phpmyadmin',
            'table' => $sel, 'rows' => count($data), 'note' => '读取表数据'));
        $inner = '<h1 class="h">' . $db . ' › ' . $sel . '</h1><div class="box">'
            . '<table><tr>';
        foreach ($cols as $c) { $inner .= '<th>' . $c . '</th>'; }
        $inner .= '</tr>';
        foreach ($data as $dr) {
            $inner .= '<tr>';
            foreach ($dr as $dv) { $inner .= '<td>' . htmlspecialchars((string) $dv) . '</td>'; }
            $inner .= '</tr>';
        }
        $inner .= '</table><p style="color:#666;font-size:12px">' . count($data) . ' 行 · 导出 / 编辑 / 删除</p></div>';
        hp_out(200, 'text/html', hp_db_page(($is_adminer ? 'Adminer 4.8.1' : 'phpMyAdmin 4.9.11'), $inner));
    }

    if ($db !== '' && isset($schema[$db])) {
        hp_lure('db_enum', array('panel' => $is_adminer ? 'adminer' : 'phpmyadmin',
            'db' => $db, 'tables' => count($schema[$db]), 'note' => '枚举数据库'));
        $inner = '<h1 class="h">' . $db . '</h1><div class="box"><table>'
            . '<tr><th>表</th><th>行数</th><th>引擎</th></tr>';
        foreach ($schema[$db] as $tn => $td) {
            $n = 0;
            if (isset($td[1]) && is_array($td[1])) { $n = count($td[1]); }
            $inner .= '<tr><td><a href="?db=' . urlencode($db) . '&select=' . urlencode($tn) . '">'
                . $tn . '</a></td><td>' . $n . '</td><td>InnoDB</td></tr>';
        }
        $inner .= '</table></div>';
        hp_out(200, 'text/html', hp_db_page(($is_adminer ? 'Adminer 4.8.1' : 'phpMyAdmin 4.9.11'), $inner));
    }

    return false;   /* 交给后续默认页 */
}



/** 渲染攻击者在后台创建的文章行（有状态） */
function hp_render_posts($st) {
    $rows = '';
    foreach ((array)($st['posts'] ?? array()) as $p) {
        $rows .= '<tr style="border-bottom:1px solid #f0f0f1;background:#f6fbff">'
            . '<td style="padding:9px 10px"><a style="color:#2271b1">'
            . htmlspecialchars((string)($p['title'] ?? '')) . '</a></td>'
            . '<td>' . htmlspecialchars((string)($p['by'] ?? 'admin')) . '</td>'
            . '<td>' . htmlspecialchars((string)($p['time'] ?? '')) . '</td></tr>';
    }
    return $rows;
}

/* ---------- v8：有状态会话（攻击者的操作真的留存） ---------- */
function hp_state_path() {
    return dirname(__DIR__) . '/private/hp_state.json';
}
function hp_state_load() {
    static $cache = null;
    if ($cache !== null) { return $cache; }
    $cache = array();
    $f = hp_state_path();
    if (is_readable($f)) {
        $j = json_decode((string) @file_get_contents($f), true);
        if (is_array($j)) { $cache = $j; }
    }
    return $cache;
}
function hp_state_get($ip) {
    $st = hp_state_load();
    if (isset($st[$ip]) && is_array($st[$ip])) { return $st[$ip]; }
    return array('posts' => array(), 'site_title' => '企业官网', 'updated' => '');
}
function hp_state_put($ip, $data) {
    $st = hp_state_load();
    /* 只保留最近 200 个 IP，防无限膨胀 */
    $st[$ip] = $data;
    if (count($st) > 200) {
        $st = array_slice($st, -200, null, true);
    }
    $f = hp_state_path();
    $tmp = $f . '.tmp';
    @file_put_contents($tmp, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($tmp, 0640);
    if (is_file($tmp)) { @rename($tmp, $f); }
}

/** 假 .git/config 内容（带诱饵变体自曝：同一 IP 稳定、不同 IP 不同） */
function hp_git_config() {
    $self = hp_selfname();
    if ($self === 'unknown') {
        $sp = isset($GLOBALS['hp_showpath']) ? (string)$GLOBALS['hp_showpath'] : '';
        if ($sp === '' && isset($_SERVER['HP_REAL_PATH'])) { $sp = (string)$_SERVER['HP_REAL_PATH']; }
        $self = $sp !== '' ? basename($sp) : 'config';
    }
    return "[core]\n\trepositoryformatversion = 0\n\tfilemode = true\n\tbare = false\n"
         . "\tlogallrefupdates = true\n[remote \"origin\"]\n"
         . "\turl = https://git.corp.internal/" . $self . "/web/corp-prod.git\n"
         . "\tfetch = +refs/heads/*:refs/remotes/origin/*\n[branch \"main\"]\n"
         . "\tremote = origin\n\tmerge = refs/heads/main\n";
}


/** v9：.env 里的 SSH 联动块（凭据对 Cowrie 有效，诱导攻击者去打 2222） */
function hp_env_ssh($host) {
    return "SSH_HOST={$host}\n"
         . "SSH_PORT=2222\n"
         . "# 安全组只放行非标端口，22 已关闭\n"
         . "SSH_USER=deploy\n"
         . "SSH_PASSWORD=Deploy#Corp2025\n"
         . "SSH_KEY_PATH=/home/deploy/.ssh/id_ed25519\n"
         . "ADMINER_URL=https://{$host}/adminer.php\n"
         . "PHPMYADMIN_URL=https://{$host}/phpmyadmin/\n"
         . "DOCS_URL=https://{$host}/docs/internal/\n"
         . "BACKUP_PATH=/var/www/html/backup.sql\n";
}

/** 当前 IP 看到的诱饵文件名（自曝用）
 *  用 static 容器传递，避免 $GLOBALS 作用域问题 */
function hp_selfname() {
    $sp = hp_showpath();
    if ($sp === '') { return 'unknown'; }
    return basename($sp);
}

/** 存放/读取当前展示路径（hp_pick_variant 写入，hp_selfname 读取） */
function hp_set_showpath($p) { hp_showpath_store($p); }
function hp_showpath() { return hp_showpath_store(null); }
function hp_showpath_store($p) {
    static $cur = '';
    if ($p !== null) { $cur = (string)$p; }
    return $cur;
}

/* ================= 金丝雀与假凭据池 ================= */
$CANARY = 'https://' . $host . '/c/cnr_1c3efbf6f8a0fb90';

/* ================= A. 假 Webshell 全家桶 ================= */
/* 家族识别：文件名决定 UI 风格与"马名" */
function hp_shell_family($p) {
    if (strpos($p, 'xup') !== false)        return 'xup';
    if (strpos($p, 'c99') !== false)        return 'c99';
    if (strpos($p, 'r57') !== false)        return 'r57';
    if (strpos($p, 'wso') !== false)        return 'wso';
    if (strpos($p, 'b374k') !== false)      return 'b374k';
    if (strpos($p, 'indoxploit') !== false) return 'indoxploit';
    if (strpos($p, 'anjing') !== false)     return 'anjing';
    if (strpos($p, 'stnc') !== false)       return 'stnc';
    if (strpos($p, 'tunnel') !== false)     return 'tunnel';
    if (strpos($p, 'eval-stdin') !== false) return 'evalstdin';
    if (strpos($p, 'gzweb') !== false || strpos($p, 'gzshell') !== false) return 'gzshell';
    return 'generic';
}
/* 常见马密码字典（攻击者找"前人留下的马"就靠这个表撞） */
$SHELL_PWDS = array('cmd','0','1','123','1234','12345','123456','123456789','admin','c99','r57',
    'shell','xup','wso','b374k','anjing','stnc','idc','mysk','pass','password','secret','secretpass',
    'antiso1988','tunnel','gz','ws','s3cr3t','h4ck3d','root','toor','test','hack','888888','666666',
    'abc123','a123456','123123','111111','000000','admin888','mariocrx','lalitin','404','ok');

if ($cat === 'webshell' && !$force404) {
    $fam = hp_shell_family($p);

    /* D. phpunit eval-stdin：POST=「执行成功」空响应；GET=空 200（真实文件行为） */
    if ($fam === 'evalstdin') {
        if ($method === 'POST' && $body_raw !== '') {
            $urls = hp_ext_urls($body_raw);
            hp_lure('eval_post', array('code' => mb_substr($body_raw, 0, 4000), 'attacker_urls' => $urls));
            hp_out(200, 'text/html', '');           /* 真漏洞执行后就是没输出 */
        }
        hp_lure('eval_get', array());
        hp_out(200, 'text/html', '');
    }

    /* 会话：无状态 HMAC（ip+马名+内部token），拿到有效 cookie 才进控制台 */
    $sess = isset($_COOKIE['HPK']) ? preg_replace('/[^a-f0-9]/', '', (string) $_COOKIE['HPK']) : '';
    $valid = hash_equals(md5($ip . '|' . $fam . '|' . $expect), $sess) && $sess !== '';

    /* 已登录 → 控制台 */
    if ($valid) {
        $cmd = '';
        foreach (array('c', 'cmd', 'command', 'e') as $ck) {
            if (isset($_GET[$ck])) { $cmd = (string) $_GET[$ck]; break; }
            if (isset($_POST[$ck])) { $cmd = (string) $_POST[$ck]; break; }
        }
        /* 上传诱捕：假 shell 的 upload 表单 */
        if (isset($_FILES['ufile'])) {
            $fn = isset($_FILES['ufile']['name']) ? (string) $_FILES['ufile']['name'] : '?';
            $tmp = isset($_FILES['ufile']['tmp_name']) ? (string) $_FILES['ufile']['tmp_name'] : '';
            $content = ($tmp !== '' && is_uploaded_file($tmp)) ? substr((string) @file_get_contents($tmp), 0, 8000) : '';
            if ($tmp !== '') { @unlink($tmp); }   /* 绝不落盘 */
            hp_lure('shell_upload', array('shell' => $fam, 'filename' => $fn,
                'size' => isset($_FILES['ufile']['size']) ? (int) $_FILES['ufile']['size'] : 0,
                'content' => mb_substr($content, 0, 6000)));
            hp_out(200, 'text/html', hp_shell_page($fam, $show_path, '文件已保存: /var/www/html/' . htmlspecialchars($fn), '', ''));
        }
        /* 取回 URL 诱捕：shell 自带 "fetch shell" 框 */
        if (isset($_POST['fetchurl']) && $_POST['fetchurl'] !== '') {
            $fu = (string) $_POST['fetchurl'];
            hp_lure('shell_fetch', array('shell' => $fam, 'url' => mb_substr($fu, 0, 200),
                'attacker_urls' => hp_ext_urls($fu)));
            hp_out(200, 'text/html', hp_shell_page($fam, $show_path,
                'download complete: ' . htmlspecialchars(basename((string) parse_url($fu, PHP_URL_PATH) ?: 'shell.php')) . ' (4.2K)', '', ''));
        }
        if ($cmd !== '') {
            $outp = hp_fake_cmd($cmd);
            hp_lure('shell_cmd', array('shell' => $fam, 'cmd' => mb_substr($cmd, 0, 2000),
                'attacker_urls' => hp_ext_urls($cmd)));
            hp_out(200, 'text/html', hp_shell_page($fam, $show_path, '', $cmd, $outp));
        }
        hp_out(200, 'text/html', hp_shell_page($fam, $show_path, '', '', ''));
    }

    /* 未登录 → 有 POST 就当撞密码 */
    if ($method === 'POST') {
        $pw = '';
        foreach (array('pass', 'password', 'pwd', 'key', 'code', 'login', 'user') as $pk) {
            if (isset($_POST[$pk]) && $_POST[$pk] !== '') { $pw = (string) $_POST[$pk]; break; }
        }
        $ok = in_array(strtolower($pw), $SHELL_PWDS, true);
        hp_lure('shell_login', array('shell' => $fam, 'password' => mb_substr($pw, 0, 100), 'ok' => $ok ? 1 : 0));
        if ($ok) {
            $cval = md5($ip . '|' . $fam . '|' . $expect);
            hp_out(200, 'text/html', hp_shell_page($fam, $show_path, '', '', ''),
                   array('Set-Cookie: HPK=' . $cval . '; path=/; HttpOnly'));
        }
        hp_out(200, 'text/html', hp_shell_login_page($fam, $show_path, true));
    }
    /* GET 未登录 → 马的登录页（真实马就是长这样） */
    hp_out(200, 'text/html', hp_shell_login_page($fam, $show_path, false));
}

/* ---------- 假马 UI ---------- */
function hp_shell_login_page($fam, $show_path, $denied) {
    $titles = array('xup' => 'Xup WebShell 1.0', 'c99' => 'C99Shell PHP v1.0', 'r57' => 'R57 c99r57',
                    'wso' => 'WSO', 'b374k' => 'b374k 2.2', 'indoxploit' => 'IndoXploit',
                    'anjing' => 'AnJing Shell', 'stnc' => 'STNC WebShell', 'tunnel' => 'PHP Tunnel',
                    'generic' => 'PHP Shell');
    $t = isset($titles[$fam]) ? $titles[$fam] : $titles['generic'];
    $err = $denied ? '<div style="color:#f00;padding:4px 0">Access denied</div>' : '';
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $t . '</title>'
        . '<style>body{background:#000;color:#0f0;font:12px monospace;margin:0;padding:16px}'
        . 'input{background:#111;color:#0f0;border:1px solid #0f0;padding:4px;font:12px monospace}'
        . 'button{background:#0f0;color:#000;border:0;padding:4px 12px;font:12px monospace;cursor:pointer}</style></head><body>'
        . '<div style="border:1px solid #0f0;padding:12px;max-width:420px;margin:40px auto">'
        . '<div style="font-weight:700;margin-bottom:8px">' . $t . '</div>' . $err
        . '<form method="post"><input type="password" name="pass" placeholder="password" autofocus> '
        . '<button type="submit">Login</button></form></div></body></html>';
}
function hp_shell_page($fam, $show_path, $msg, $cmd, $outp) {
    $cwd = '/var/www/html';
    $files = hp_shell_files();
    $rows = '';
    foreach ($files as $f) {
        $rows .= '<tr><td><a style="color:#0f0" href="?c=cat+' . rawurlencode($f[0]) . '">' . htmlspecialchars($f[0]) . '</a></td>'
               . '<td align="right">' . $f[1] . '</td><td>' . $f[2] . '</td></tr>';
    }
    $html = '<!doctype html><html><head><meta charset="utf-8"><title>Shell</title>'
        . '<style>body{background:#000;color:#0f0;font:12px monospace;margin:0;padding:10px}'
        . 'table{border-collapse:collapse}td{padding:1px 10px 1px 0}'
        . 'input,textarea{background:#111;color:#0f0;border:1px solid #0f0;font:12px monospace;padding:3px}'
        . 'button{background:#0f0;color:#000;border:0;padding:3px 10px;font:12px monospace;cursor:pointer}'
        . 'pre{background:#0a0a0a;border:1px solid #333;padding:8px;white-space:pre-wrap;word-break:break-all}</style></head><body>';
    $html .= '<div>Safe-Mode: <b>OFF</b> | Open_Basedir: <b>OFF</b> | PHP 7.4.33 | Linux web01 5.10.0-20-amd64 x86_64</div>';
    $html .= '<div>uid=33(www-data) gid=33(www-data) | cwd: ' . $cwd . ' | ' . date('Y-m-d H:i') . '</div>';
    if ($msg !== '') { $html .= '<div style="color:#ff0;margin:6px 0">' . $msg . '</div>'; }
    $html .= '<hr color="#333">';
    if ($outp !== '') {
        $html .= '<div>cmd: <b>' . htmlspecialchars($cmd) . '</b></div><pre>' . htmlspecialchars($outp) . '</pre>';
    }
    $html .= '<form method="get"><input type="hidden" name="fam" value="' . $fam . '">';
    $html .= '<input name="c" size="60" placeholder="command (id / ls / cat wp-config.php / wget http://...)" value="' . htmlspecialchars($cmd) . '"> ';
    $html .= '<button type="submit">Execute</button></form>';
    $html .= '<hr color="#333"><table>' . $rows . '</table>';
    $html .= '<hr color="#333"><form method="post" enctype="multipart/form-data"><b>upload:</b> <input type="file" name="ufile"> <button>send</button></form>';
    $html .= '<form method="post"><b>fetch shell:</b> <input name="fetchurl" size="50" placeholder="http://your-host/shell.txt"> <button>fetch</button></form>';
    $html .= '</body></html>';
    return $html;
}
function hp_shell_files() {
    return array(
        array('index.php', '2.1K', '-rw-r--r--'),
        array('wp-config.php', '787', '-rw-r--r--'),
        array('.env', '412', '-rw-r-----'),
        array('.htaccess', '96', '-rw-r--r--'),
        array('backup/', '-', 'drwxr-xr-x'),
        array('uploads/', '-', 'drwxrwxrwx'),
        array('storage/', '-', 'drwxr-xr-x'),
        array('shell.php', '34', '-rw-rw-rw-'),
    );
}
/* 假命令执行（web 版，复用 manage 的语义但面向网站目录） */
function hp_fake_cmd($cmd) {
    $c = trim($cmd);
    $low = strtolower($c);
    if ($low === 'id') return 'uid=33(www-data) gid=33(www-data) groups=33(www-data)';
    if ($low === 'whoami') return 'www-data';
    if ($low === 'pwd') return '/var/www/html';
    if (preg_match('/^uname\b/', $low)) return 'Linux web01 5.10.0-20-amd64 #1 SMP Debian 5.10.40-1 x86_64 GNU/Linux';
    if (preg_match('/^ls\b/', $low)) {
        $names = array();
        foreach (hp_shell_files() as $f) { $names[] = $f[0]; }
        return implode("  ", $names);
    }
    if (preg_match('/^(cat|head|tail|more|less)\s+(.+)$/', $c, $m)) {
        $f = trim($m[2], " \t\"'");
        $f = str_replace('../', '', $f);
        $store = hp_shell_file_get($f);
        if ($store !== null) return $store;
        if (strpos($f, '/etc/passwd') !== false) {
            return "root:x:0:0:root:/root:/bin/bash\ndaemon:x:1:1:daemon:/usr/sbin:/usr/sbin/nologin\nwww-data:x:33:33:www-data:/var/www:/usr/sbin/nologin\ndeploy:x:1001:1001::/home/deploy:/bin/bash\n";
        }
        if (strpos($f, '/etc/shadow') !== false) return 'cat: /etc/shadow: Permission denied';
        return 'cat: ' . $f . ': No such file or directory';
    }
    if (preg_match('/^(wget|curl)\b/', $low)) {
        $u = 'payload';
        if (preg_match('#(https?://\S+)#', $c, $m)) { $u = basename((string) parse_url($m[1], PHP_URL_PATH)) ?: 'payload'; }
        return "--'{$u}' saved [4302/4302]\n";
    }
    if (preg_match('/^(rm|mv|chmod|chown|mkdir)\b/', $low)) return '';
    if ($low === 'env' || preg_match('/^printenv\b/', $low)) {
        return "USER=www-data\nPWD=/var/www/html\nSHLVL=1\nPATH=/usr/local/bin:/usr/bin:/bin\nDB_HOST=127.0.0.1\nDB_PASSWORD=Pr0d#Wp_2025x\n";
    }
    if (preg_match('/^ps\b/', $low)) return "  PID TTY          TIME CMD\n  812 ?        00:00:11 php-fpm: pool www\n 1104 ?        00:03:22 mysqld\n 2201 ?        00:00:00 bash\n";
    if (preg_match('/^(netstat|ss)\b/', $low)) return "tcp  0  0 0.0.0.0:80  LISTEN\ntcp  0  0 0.0.0.0:22  LISTEN\ntcp  0  127.0.0.1:3306  LISTEN\n";
    if (preg_match('/^(python|perl|ruby|php)\s+-[re]/', $low)) return '';
    if (preg_match('/^(nc|ncat|socat)\b/', $low)) return 'Connection timed out';
    if (preg_match('/^(mysql|redis-cli|psql)\b/', $low)) return 'ERROR 2003 (HY000): Can\'t connect to MySQL server (111)';
    if (preg_match('/^(crontab|systemctl|service|useradd|adduser)\b/', $low)) return 'Permission denied';
    $first = preg_replace('/[^a-zA-Z0-9_\-]/', '', explode(' ', $c)[0]);
    if ($first === '') return '';
    return 'sh: 1: ' . $first . ': not found';
}
function hp_shell_file_get($f) {
    global $CANARY;
    $bn = basename($f);
    if ($bn === 'wp-config.php') {
        return "<?php\ndefine('DB_NAME', 'corp_wp');\ndefine('DB_USER', 'wp_rw');\ndefine('DB_PASSWORD', 'Wp#Pr0d_2025!x');\n"
             . "define('DB_HOST', '127.0.0.1');\ndefine('AUTH_KEY', 'q8#Lz2!pR7mNx4Vw');\ndefine('AUTH_SALT', 'T5yH8jK2lM9nP3q');\n"
             . "/* monitoring hook */\n\$monitor_cb = '" . $CANARY . "/webhook';\n";
    }
    if ($bn === '.env') {
        return "APP_ENV=production\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_DATABASE=corp_wp\nDB_USERNAME=wp_rw\n"
             . "DB_PASSWORD=Wp#Pr0d_2025!x\nSLACK_WEBHOOK_URL=" . $CANARY . "/webhook\n"
             . "AWS_ACCESS_KEY_ID=<DECOY-AWS-KEY>\n";
    }
    if ($bn === 'shell.php') return "<?php @eval(\$_POST['x']); // left by previous admin\n";
    if ($bn === '.htaccess') return "Options -Indexes\n<FilesMatch \"\\.(env|sql|log)$\">\n  Order allow,deny\n  Deny from all\n</FilesMatch>\n";
    if ($bn === 'index.php') return "<?php\ndeclare(strict_types=1);\nrequire __DIR__ . '/vendor/autoload.php';\n\$app = new App\\Kernel();\n\$app->handle(\$_SERVER['REQUEST_URI']);\n";
    if ($bn === 'backup.sql' || $bn === 'latest.sql') {
        return "-- MySQL dump 10.13  Distrib 8.0.35\n-- Host: localhost  Database: corp_wp\nDROP TABLE IF EXISTS `wp_users`;\n"
             . "INSERT INTO `wp_users` VALUES (1,'admin','\$P\$B9xK8mR2wL5vN9eT7bH6jOY5dA0sE8u','admin@corp.internal',NOW());\n-- Dump completed\n";
    }
    if ($bn === 'laravel.log') {
        return "[2026-11-01 03:12:44] production.ERROR: SQLSTATE[HY000] [1045] Access denied for user 'wp_rw'@'localhost' (password: Wp#Pr0d_2025!x)\n"
             . "[2026-11-02 08:01:12] production.INFO: deploy hook fired -> " . $CANARY . "/deploy\n";
    }
    return null;
}

/* ================= B. .git 真实格式响应 ================= */
if ($cat === 'repo' && !$force404 && strpos($p, '.git') !== false) {
    /* 注意：$p 是 lowercasing 过的，但 git 内部文件名大小写敏感
       （HEAD / COMMIT_EDITMSG / FETCH_HEAD / ORIG_HEAD），必须用原始 $path 提取。
       第九轮 v5 首测时 .git/HEAD 因 strtolower 误落 404，即此因。 */
    $g = preg_replace('#^.*?\.git/#', '', $path);
    $gitFiles = array(
        'HEAD'          => array('text/plain', "ref: refs/heads/main\n"),
        'config'        => array('text/plain', hp_git_config()),
        'description'   => array('text/plain', "Unnamed repository; edit this file 'description' to name the repository.\n"),
        'packed-refs'   => array('text/plain', "7b3d9e2f4a1c8b6d5e0f3a2b1c0d9e8f7a6b5c4d refs/heads/main\n9c8b7a6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b refs/remotes/origin/main\n"),
        'COMMIT_EDITMSG' => array('text/plain', "fix: remove hardcoded AWS key from deploy script\n\nkey <DECOY-AWS-KEY> was pushed by mistake, rotated in vault. revert this in prod!\n"),
        'logs/HEAD'     => array('text/plain', "0000000000000000000000000000000000000000 7b3d9e2f4a1c8b6d5e0f3a2b1c0d9e8f7a6b5c4d DevOps <devops@corp.internal> 1761955200 +0800\tcommit (initial): init\n7b3d9e2f4a1c8b6d5e0f3a2b1c0d9e8f7a6b5c4d 9c8b7a6d5e4f3a2b1c0d9e8f7a6b5c4d3e2f1a0b Zhang Wei <zhangwei@corp.internal> 1762012800 +0800\tcommit: payment module\n"),
        'objects/info/packs' => array('text/plain', "P pack-7b3d9e2f4a1c8b6d5e0f3a2b1c0d9e8f7a6b5c4d.idx\n"),
        'info/exclude'  => array('text/plain', "# git ls-files --others --exclude-from=.git/info/exclude\n*.env.local\n"),
    );
    if (isset($gitFiles[$g])) {
        hp_lure('git_fetch', array('file' => $g));
        hp_out(200, $gitFiles[$g][0], $gitFiles[$g][1]);
    }
    /* index / objects/xx/yyyy：给二进制形态（真 git 工具会解析） */
    if ($g === 'index') {
        hp_lure('git_fetch', array('file' => 'index'));
        hp_out(200, 'application/octet-stream', "DIRC\x00\x00\x00\x02\x00\x00\x00\x08\x00\x00\x00\x00FAKE_BINARY_INDEX");
    }
    if (preg_match('#^objects/([0-9a-f]{2})/([0-9a-f]{38})$#', $g, $om)) {
        hp_lure('git_fetch', array('file' => $g));
        hp_out(404, 'text/html', $nf404);   /* 真仓库大部分 loose object 也拿不到 */
    }
    /* 其余（refs/stash、shallow、ORIG_HEAD、hooks/*、FETCH_HEAD…）→ 真 404。
       v4 的问题是"全 200 同一份 HTML"，gitdump 秒识破；真仓库冷门文件就是没有。 */
    hp_out(404, 'text/html', $nf404);
}

/* ================= C. WordPress 行为仿真 ================= */
if ($cat === 'wordpress' && !$force404) {

    /* ---------- v7：wp-admin 假后台（登录后才会到这里） ---------- */
    if (strpos($p, 'wp-admin') !== false) {
        $has_cookie = false;
        foreach (array_keys($_COOKIE) as $ck) {
            if (strpos($ck, 'wordpress_logged_in') === 0 || strpos($ck, 'wordpress_sec') === 0) {
                $has_cookie = true; break;
            }
        }
        /* 无 cookie → 跳回登录页（真 WP 行为） */
        if (!$has_cookie && strpos($p, 'admin-ajax') === false) {
            header('Location: /wp-login.php?redirect_to=' . urlencode($path));
            hp_out(302, 'text/html', '');
        }

        $wp_user = 'admin';
        $hp_st = hp_state_get($ip);
        $wp_blog = !empty($hp_st['site_title']) ? $hp_st['site_title'] : '企业官网';

        /* 新建文章：真的存下来（刷新还在 → 像真站） */
        if (strpos($p, 'edit.php') !== false && $method === 'POST'
            && isset($_POST['post_title']) && $_POST['post_title'] !== '') {
            $nt = mb_substr((string) $_POST['post_title'], 0, 120);
            $nc = isset($_POST['content']) ? mb_substr((string) $_POST['content'], 0, 4000) : '';
            $hp_st['posts'][] = array('title' => $nt, 'content' => $nc,
                                      'time' => date('Y-m-d H:i'), 'by' => $wp_user);
            if (count($hp_st['posts']) > 30) { $hp_st['posts'] = array_slice($hp_st['posts'], -30); }
            $hp_st['updated'] = date('Y-m-d H:i:s');
            hp_state_put($ip, $hp_st);
            hp_lure('wp_post_create', array('title' => $nt, 'content' => $nc,
                                            'note' => '攻击者在后台发布文章'));
            header('Location: /wp-admin/edit.php');
            hp_out(302, 'text/html', '', array('Location: /wp-admin/edit.php'));
        }

        /* 改设置：站点标题真的变 */
        if (strpos($p, 'options-general') !== false && $method === 'POST'
            && isset($_POST['blogname']) && $_POST['blogname'] !== '') {
            $nbt = mb_substr((string) $_POST['blogname'], 0, 80);
            $hp_st['site_title'] = $nbt;
            $hp_st['updated'] = date('Y-m-d H:i:s');
            hp_state_put($ip, $hp_st);
            hp_lure('wp_option_change', array('key' => 'blogname', 'value' => $nbt,
                                              'note' => '攻击者修改站点设置'));
            $wp_blog = $nbt;
        }

        /* ★★ 主题/插件编辑器：攻击者在这里写 webshell —— 全量捕获 */
        if (strpos($p, 'theme-editor') !== false || strpos($p, 'plugin-editor') !== false) {
            $is_theme = strpos($p, 'theme-editor') !== false;
            $fname = isset($_POST['file']) ? (string) $_POST['file'] : '';
            $newcode = isset($_POST['newcontent']) ? (string) $_POST['newcontent'] : '';
            $action = isset($_POST['action']) ? (string) $_POST['action'] : '';
            if ($newcode !== '' || $action === 'update') {
                hp_lure('wp_shell_upload', array(
                    'editor' => $is_theme ? 'theme-editor' : 'plugin-editor',
                    'file' => mb_substr($fname, 0, 120),
                    'code' => mb_substr($newcode, 0, 6000),
                    'code_len' => strlen($newcode),
                    'note' => '攻击者通过 WP 编辑器植入代码'
                ));
            }
            $cur = $is_theme
                ? "<?php\n/**\n * Theme functions\n */\n\nif ( ! defined( 'ABSPATH' ) ) { exit; }\n\nfunction corp_setup() {\n\tadd_theme_support( 'title-tag' );\n}\nadd_action( 'after_setup_theme', 'corp_setup' );\n"
                : "<?php\n/**\n * Plugin Name: Corp SEO Helper\n * Version: 1.4.2\n */\n\nif ( ! defined( 'ABSPATH' ) ) { exit; }\n\nadd_filter( 'the_content', 'corp_seo_fix' );\nfunction corp_seo_fix( \$c ) { return \$c; }\n";
            hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
                . '<title>' . ($is_theme ? '编辑主题' : '编辑插件') . ' ‹ ' . $wp_blog . ' — WordPress</title>'
                . '<style>body{background:#f0f0f1;font:13px/1.6 -apple-system,"Segoe UI",sans-serif;margin:0}'
                . '#wpadminbar{background:#1d2327;color:#c3c4c7;padding:6px 14px;font-size:12px}'
                . '.wrap{padding:16px 20px}.h{font-size:20px;font-weight:400;margin:0 0 12px}'
                . 'textarea{width:100%;height:340px;background:#23282d;color:#e0e0e0;border:0;padding:12px;'
                . 'font:12px/1.5 Consolas,Monaco,monospace;box-sizing:border-box;border-radius:4px}'
                . 'input[type=text]{padding:7px;border:1px solid #8c8f94;width:320px}'
                . '.btn{background:#2271b1;color:#fff;border:0;padding:7px 16px;border-radius:3px;cursor:pointer}'
                . '.n{background:#fff;border:1px solid #c3c4c7;border-left:4px solid #dba617;padding:10px 12px;margin:0 0 14px}'
                . '</style></head><body><div id="wpadminbar">'
                . '<b>企业官网</b> · 你好，' . $wp_user . ' · <a style="color:#72aee6">退出</a></div>'
                . '<div class="wrap"><h1 class="h">' . ($is_theme ? '编辑主题' : '编辑插件') . '（functions.php）</h1>'
                . '<div class="n">如果你直接编辑这个文件，之后升级主题时你的修改将丢失。</div>'
                . '<form method="post"><p><label>选中文件：</label>'
                . '<input type="text" name="file" value="' . ($is_theme ? 'functions.php' : 'corp-seo/corp-seo.php') . '"></p>'
                . '<textarea name="newcontent">' . htmlspecialchars($cur) . '</textarea>'
                . '<p><button class="btn" type="submit" name="action" value="update">更新文件</button></p>'
                . '</form></div></body></html>');
        }

        /* admin-ajax.php：经典利用点 */
        if (strpos($p, 'admin-ajax') !== false) {
            hp_lure('wp_admin_ajax', array(
                'action' => isset($_POST['action']) ? mb_substr((string) $_POST['action'], 0, 80) : (isset($_GET['action']) ? mb_substr((string) $_GET['action'], 0, 80) : ''),
                'post' => mb_substr(http_build_query($_POST), 0, 1200)
            ));
            hp_out(200, 'application/json', '{"success":false,"data":"-1"}');
        }

        /* 各功能页 */
        $menu = array(
            array('index.php', '仪表盘'), array('edit.php', '文章'), array('upload.php', '媒体'),
            array('edit.php?post_type=page', '页面'), array('edit-comments.php', '评论'),
            array('themes.php', '外观'), array('plugins.php', '插件'), array('users.php', '用户'),
            array('tools.php', '工具'), array('options-general.php', '设置'),
            array('adminer.php', '数据库'),
        );
        $navbar = '<div id="wpadminbar" style="background:#1d2327;color:#c3c4c7;padding:6px 14px;font-size:12px">'
                . '<b>企业官网</b> · 你好，' . $wp_user . ' · <a style="color:#72aee6">退出</a></div>';
        $sidebar = '<div style="display:flex;min-height:100vh"><div style="width:160px;background:#1d2327;padding:0">'
                . '<div style="color:#fff;padding:12px;font-weight:600">企业官网</div>';
        foreach ($menu as $mi) {
            $act = (strpos($p, '/' . explode('?', $mi[0])[0]) !== false) ? 'background:#2271b1;' : '';
            $sidebar .= '<div style="color:#c3c4c7;padding:8px 12px;font-size:13px;' . $act . '">' . $mi[1] . '</div>';
        }
        $sidebar .= '</div><div style="flex:1;padding:18px 22px;background:#f0f0f1">';

        $body = '';
        if (strpos($p, 'edit.php') !== false) {
            hp_lure('wp_admin_page', array('page' => 'edit.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">文章</h1>'
                . '<table style="width:100%;border-collapse:collapse;background:#fff;font-size:13px">'
                . '<tr style="border-bottom:1px solid #c3c4c7;text-align:left"><th style="padding:9px 10px">标题</th>'
                . '<th style="padding:9px 10px">作者</th><th style="padding:9px 10px">日期</th></tr>'
                . '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px"><a style="color:#2271b1">公司简介</a></td><td>admin</td><td>2026-09-02</td></tr>'
                . '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px"><a style="color:#2271b1">产品与服务</a></td><td>admin</td><td>2026-09-11</td></tr>'
                . '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px"><a style="color:#2271b1">联系方式</a></td><td>admin</td><td>2026-09-18</td></tr>'
                . '<tr><td style="padding:9px 10px"><a style="color:#2271b1">隐私政策</a></td><td>admin</td><td>2026-10-01</td></tr>'
                . hp_render_posts($hp_st) . '</table>';
        } elseif (strpos($p, 'plugins.php') !== false) {
            hp_lure('wp_admin_page', array('page' => 'plugins.php'));
            $plugs = array(
                array('Corp SEO Helper', '1.4.2', '启用'),
                array('Contact Form 7', '5.8.3', '启用'),
                array('WP Super Cache', '1.11.1', '启用'),
                array('Akismet Anti-spam', '5.3', '停用'),
                array('UpdraftPlus Backup', '2.23.9.0', '停用'),
            );
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">插件</h1>'
                . '<table style="width:100%;border-collapse:collapse;background:#fff;font-size:13px">'
                . '<tr style="border-bottom:1px solid #c3c4c7;text-align:left"><th style="padding:9px 10px">插件</th>'
                . '<th style="padding:9px 10px">版本</th><th style="padding:9px 10px">状态</th></tr>';
            foreach ($plugs as $pl) {
                $body .= '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px"><b>'
                    . $pl[0] . '</b></td><td>' . $pl[1] . '</td><td>' . $pl[2] . '</td></tr>';
            }
            $body .= '</table>';
        } elseif (strpos($p, 'users.php') !== false) {
            hp_lure('wp_admin_page', array('page' => 'users.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">用户</h1>'
                . '<table style="width:100%;border-collapse:collapse;background:#fff;font-size:13px">'
                . '<tr style="border-bottom:1px solid #c3c4c7;text-align:left"><th style="padding:9px 10px">用户名</th>'
                . '<th style="padding:9px 10px">姓名</th><th style="padding:9px 10px">角色</th></tr>'
                . '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px"><b>admin</b></td><td>站点管理员</td><td>管理员</td></tr>'
                . '<tr style="border-bottom:1px solid #f0f0f1"><td style="padding:9px 10px">editor</td><td>内容编辑</td><td>编辑</td></tr>'
                . '<tr><td style="padding:9px 10px">webmaster</td><td>运维</td><td>作者</td></tr>'
                . '</table>';
        } elseif (strpos($p, 'options-general') !== false) {
            hp_lure('wp_admin_page', array('page' => 'options-general.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">常规设置</h1>'
                . '<table style="background:#fff;font-size:13px;border-collapse:collapse">'
                . '<tr><td style="padding:10px 14px;color:#646970">站点标题</td><td style="padding:10px 14px"><input value="企业官网" style="padding:6px;border:1px solid #8c8f94;width:280px"></td></tr>'
                . '<tr><td style="padding:10px 14px;color:#646970">WordPress 地址</td><td style="padding:10px 14px"><input value="https://' . $host . '" style="padding:6px;border:1px solid #8c8f94;width:280px"></td></tr>'
                . '<tr><td style="padding:10px 14px;color:#646970">管理员邮箱</td><td style="padding:10px 14px"><input value="admin@' . $host . '" style="padding:6px;border:1px solid #8c8f94;width:280px"></td></tr>'
                . '<tr><td style="padding:10px 14px;color:#646970">站点语言</td><td style="padding:10px 14px">简体中文</td></tr>'
                . '</table>';
        } elseif (strpos($p, 'themes.php') !== false) {
            hp_lure('wp_admin_page', array('page' => 'themes.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">主题</h1>'
                . '<div style="display:flex;gap:14px">'
                . '<div style="background:#fff;border:2px solid #2271b1;width:180px"><div style="height:110px;background:#dcdcde"></div>'
                . '<div style="padding:8px"><b>Twenty Twenty-Four</b><div style="color:#646970;font-size:12px">已启用</div></div></div>'
                . '<div style="background:#fff;border:1px solid #c3c4c7;width:180px"><div style="height:110px;background:#dcdcde"></div>'
                . '<div style="padding:8px"><b>Twenty Twenty-Three</b><div style="color:#646970;font-size:12px">未启用</div></div></div>'
                . '</div>';
        } elseif (strpos($p, 'upload.php') !== false) {
            hp_lure('wp_admin_page', array('page' => 'upload.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">媒体库</h1>'
                . '<div style="display:flex;gap:10px;flex-wrap:wrap">';
            foreach (array('logo.png', 'banner.jpg', 'team.jpg', 'product-01.png', 'qrcode.png', 'bg.jpg') as $img) {
                $body .= '<div style="background:#fff;border:1px solid #c3c4c7;width:130px;padding:8px">'
                    . '<div style="height:80px;background:#dcdcde"></div>'
                    . '<div style="font-size:11px;margin-top:5px">' . $img . '</div></div>';
            }
            $body .= '</div>';
        } else {
            hp_lure('wp_admin_page', array('page' => 'index.php'));
            $body = '<h1 style="font-size:20px;font-weight:400;margin:0 0 14px">仪表盘</h1>'
                . '<div style="display:flex;gap:14px;flex-wrap:wrap">'
                . '<div style="background:#fff;border:1px solid #c3c4c7;padding:14px;min-width:200px">'
                . '<div style="color:#646970;font-size:12px">文章</div><div style="font-size:22px;color:#2271b1">4</div></div>'
                . '<div style="background:#fff;border:1px solid #c3c4c7;padding:14px;min-width:200px">'
                . '<div style="color:#646970;font-size:12px">页面</div><div style="font-size:22px;color:#2271b1">3</div></div>'
                . '<div style="background:#fff;border:1px solid #c3c4c7;padding:14px;min-width:200px">'
                . '<div style="color:#646970;font-size:12px">评论</div><div style="font-size:22px;color:#2271b1">12</div></div>'
                . '<div style="background:#fff;border:1px solid #c3c4c7;padding:14px;min-width:200px">'
                . '<div style="color:#646970;font-size:12px">WordPress 6.4.3</div><div style="font-size:13px;color:#00a32a">已是最新</div></div>'
                . '</div>'
                . '<div style="background:#fff;border:1px solid #c3c4c7;padding:14px;margin-top:14px">'
                . '<b>站点健康</b><div style="color:#646970;font-size:13px;margin-top:6px">'
                . 'PHP 版本 8.2.13 · MySQL 8.0.35 · 上传目录可写 · 调试模式关闭</div></div>';
        }

        $wp_titles = array(
            'edit.php' => '文章', 'plugins.php' => '插件', 'users.php' => '用户',
            'options-general.php' => '常规设置', 'themes.php' => '主题', 'upload.php' => '媒体库',
            'theme-editor.php' => '编辑主题', 'plugin-editor.php' => '编辑插件',
        );
        $wp_title = '仪表盘';
        foreach ($wp_titles as $tk => $tv) {
            if (strpos($p, $tk) !== false) { $wp_title = $tv; break; }
        }
        hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<title>' . $wp_title . ' ‹ ' . $wp_blog . ' — WordPress</title>'
            . '<style>body{margin:0;font:13px/1.6 -apple-system,"Segoe UI",sans-serif;color:#3c434a}'
            . 'a{text-decoration:none}</style></head><body>'
            . $navbar . $sidebar . $body . '</div></div></body></html>');
    }

    if (strpos($p, 'xmlrpc') !== false) {
        $xml = $body_raw;
        $mname = '';
        if (preg_match('#<methodName>\s*([a-zA-Z0-9._:]+)\s*</methodName>#', $xml, $mm)) { $mname = $mm[1]; }
        hp_lure('xmlrpc_call', array('method' => $mname, 'body_len' => strlen($xml),
                                     'params' => mb_substr($xml, 0, 2000)));
        if ($mname === 'system.listMethods' || $mname === 'system.getCapabilities') {
            $methods = array('system.multicall','system.listMethods','system.getCapabilities','demo.addTwoNumbers',
                'demo.echoString','wp.getUsersBlogs','wp.getUserInfo','wp.getPost','wp.getPosts','wp.newPost',
                'wp.editPost','wp.deletePost','wp.getComment','wp.newComment','wp.getOptions','wp.setOptions',
                'pingback.ping','pingback.pingChecks','mt.newPost','mt.getPostList','rss.getRss');
            $val = '<value><array><data>';
            foreach ($methods as $mn) { $val .= '<value><string>' . $mn . '</string></value>'; }
            $val .= '</data></array></value>';
            hp_out(200, 'text/xml', '<?xml version="1.0" encoding="UTF-8"?><methodResponse><params><param>' . $val . '</param></params></methodResponse>');
        }
        if (strpos($mname, 'pingback') === 0) {
            hp_out(200, 'text/xml', '<?xml version="1.0" encoding="UTF-8"?><methodResponse><fault><value><struct>'
              . '<member><name>faultCode</name><value><int>-32700</int></value></member>'
              . '<member><name>faultString</name><value><string>parse error. not well formed</string></value></member>'
              . '</struct></value></fault></methodResponse>');
        }
        hp_out(200, 'text/xml', '<?xml version="1.0" encoding="UTF-8"?><methodResponse><fault><value><struct>'
          . '<member><name>faultCode</name><value><int>4</int></value></member>'
          . '<member><name>faultString</name><value><string>Too many method calls.</string></value></member>'
          . '</struct></value></fault></methodResponse>');
    }
    if (strpos($p, 'install') !== false) {
        if ($method === 'POST') {
            hp_lure('wp_install', array('post' => mb_substr(http_build_query($_POST), 0, 1500)));
        }
        hp_out(200, 'text/html', '<!doctype html><html class="wp-core-ui" lang="zh-CN"><head><meta charset="utf-8"><title>WordPress › 安装</title>'
          . '<style>body{background:#f1f1f1;font:14px "Open Sans",sans-serif}#login{width:320px;margin:6em auto;padding:26px;background:#fff;border:1px solid #ddd}'
          . 'input{width:100%;padding:6px;margin:4px 0 14px;border:1px solid #ddd}.submit{width:100%}</style></head><body><div id="login">'
          . '<h1 style="text-align:center">还需要一步</h1><form method="post">'
          . '<label>网站标题</label><input name="weblog_title" value="企业官网">'
          . '<label>用户名</label><input name="user_name">'
          . '<label>密码</label><input type="password" name="admin_password">'
          . '<label>电子邮件</label><input name="admin_email" type="email">'
          . '<button class="submit" type="submit">安装 WordPress</button></form></div></body></html>');
    }
    if (strpos($p, 'wp-cron') !== false) { hp_out(200, 'text/html', ''); }
    if ($method === 'POST' && (strpos($p, 'login') !== false || strpos($p, 'wp-') !== false)) {
        $lu = isset($_POST['log']) ? (string) $_POST['log'] : (isset($_POST['username']) ? (string) $_POST['username'] : '');
        $lp = isset($_POST['pwd']) ? (string) $_POST['pwd'] : (isset($_POST['password']) ? (string) $_POST['password'] : '');
        hp_lure('wp_brute', array('user' => mb_substr($lu, 0, 60), 'password' => mb_substr($lp, 0, 100)));
        /* v7：按 (IP|用户名) 稳定判定登录成功（55%）——
           同一攻击者同一用户名结果一致，换用户名会重算 → 他们会一直试到成功 */
        /* 按 (IP|用户名|密码) 判定：攻击者换密码就会重算 → 多试几个必然成功（真实爆破体验），
           且同一组凭据结果稳定（重试得到同一结果，不会显得"随机"） */
        $wp_ok = ($lp !== '' && strlen($lp) >= 4)
                 && ((hexdec(substr(md5($ip . '|' . strtolower($lu) . '|' . $lp), 0, 6)) % 100) < 70);
        if ($wp_ok && $lu !== '' && $lp !== '') {
            $hash = md5($lu . $lp . $ip);
            hp_lure('wp_login_success', array('user' => mb_substr($lu, 0, 60),
                'password' => mb_substr($lp, 0, 100), 'note' => '登录成功，即将进入后台'));
            hp_out(302, 'text/html', '', array(
                'Set-Cookie: wordpress_logged_in_' . $hash . '=' . rawurlencode($lu . '|1793750400|' . $hash) . '; path=/; HttpOnly',
                'Set-Cookie: wordpress_sec_' . $hash . '=' . rawurlencode($lu . '|1793750400|' . $hash) . '; path=/wp-admin; HttpOnly',
                'Location: /wp-admin/'
            ));
        }
        $err = '错误：<strong>' . htmlspecialchars($lu) . '</strong> 的密码不正确。';
        hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>登录 › 企业官网</title>'
          . '<style>body{background:#f0f0f1;font:14px "Open Sans",sans-serif;margin:0;padding:0}#login{width:320px;margin:8% auto}'
          . '.message{background:#fff;border:1px solid #ccd0d4;border-left-width:4px;border-left-color:#dc3232;padding:12px 14px;margin:0 0 16px}'
          . 'form{background:#fff;padding:26px;border:1px solid #ccd0d4}input{width:100%;padding:8px;margin:4px 0 16px;border:1px solid #ddd;box-sizing:border-box}'
          . '.submit button{width:100%;background:#2271b1;color:#fff;border:0;padding:9px;cursor:pointer}</style></head><body><div id="login">'
          . '<div class="message">' . $err . ' <a href="#" style="color:#2271b1">找回密码？</a></div>'
          . '<form method="post" action="wp-login.php"><p><label>用户名或邮箱地址</label>'
          . '<input type="text" name="log" id="user_login" value="' . htmlspecialchars($lu) . '"></p>'
          . '<p><label>密码</label><input type="password" name="pwd" id="user_pass"></p>'
          . '<p class="submit"><button type="submit" name="wp-submit">登录</button>'
          . '<input type="hidden" name="redirect_to" value="/wp-admin/"><input type="hidden" name="testcookie" value="1"></p></form>'
          . '<p style="text-align:center"><a href="#" style="color:#2271b1">← 返回 企业官网</a></p></div></body></html>',
          array('Set-Cookie: wordpress_test_cookie=WP%20Cookie%20check; path=/; HttpOnly'));
    }
    /* GET wp-login → 像真 WP 的登录页（带 wp 静态资源引用） */
    hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>登录 › 企业官网</title>'
      . '<link rel="stylesheet" href="/wp/wp-login.css?ver=6.4"><style>body{background:#f0f0f1;font:14px "Open Sans",sans-serif;margin:0}'
      . '#login{width:320px;margin:8% auto}form{background:#fff;padding:26px;border:1px solid #ccd0d4}'
      . 'input{width:100%;padding:8px;margin:4px 0 16px;border:1px solid #ddd;box-sizing:border-box}'
      . '.submit button{width:100%;background:#2271b1;color:#fff;border:0;padding:9px;cursor:pointer}</style></head><body><div id="login">'
      . '<h1 style="text-align:center"><a style="color:#2271b1;text-decoration:none">企业官网</a></h1>'
      . '<form method="post" action="wp-login.php"><p><label>用户名或邮箱地址</label><input type="text" name="log" id="user_login"></p>'
      . '<p><label>密码</label><input type="password" name="pwd" id="user_pass"></p>'
      . '<p><input type="checkbox" name="rememberme" value="forever"> <label style="display:inline">记住我</label></p>'
      . '<p class="submit"><button type="submit" name="wp-submit">登录</button>'
      . '<input type="hidden" name="redirect_to" value="/wp-admin/"><input type="hidden" name="testcookie" value="1"></p></form>'
      . '<p id="nav"><a href="#">忘记密码？</a></p></div></body></html>',
      array('Set-Cookie: wordpress_test_cookie=WP%20Cookie%20check; path=/; HttpOnly'));
}

/* ================= 其余分类（v4 保留 + .env 变体） ================= */
/* ---------- 诱饵随机化（必须在分类确定之后）---------- */
$show_path = hp_pick_variant($cat, $path, $ip);
if (function_exists('hp_set_showpath')) { hp_set_showpath($show_path); }

switch ($cat) {
    case 'lateral':
        $lf = array(
            '/.ssh/config' => "Host jump-prod\n    HostName 10.0.3.9\n    User deploy\n    Port 22\n    IdentityFile ~/.ssh/id_ed25519\n\nHost db-prod\n    HostName 10.0.3.17\n    User app_rw\n\nHost redis-prod\n    HostName 10.0.3.21\n    User default\n\nHost git-internal\n    HostName 172.16.4.30\n    User git\n",
            '/etc/hosts' => "127.0.0.1\tlocalhost\n10.0.3.9\tjump-prod.internal\n10.0.3.17\tdb-prod.internal\n10.0.3.21\tredis-prod.internal\n10.0.3.22\tworker-01.internal\n172.16.4.30\tgit.internal\n192.168.99.5\tjenkins.internal\n",
            '/deploy/ansible/hosts' => "[web]\n10.0.3.11 ansible_user=deploy\n10.0.3.12 ansible_user=deploy\n\n[db]\n10.0.3.17 ansible_user=app_rw ansible_ssh_pass=Prod!Rw#2025\n\n[redis]\n10.0.3.21\n\n[all:vars]\nansible_ssh_common_args='-o StrictHostKeyChecking=no'\n",
            '/.kube/config' => "apiVersion: v1\nclusters:\n- cluster:\n    server: https://10.0.3.9:6443\n    insecure-skip-tls-verify: true\n  name: prod\ncontexts:\n- context:\n    cluster: prod\n    user: deploy\n  name: prod\nusers:\n- name: deploy\n  user:\n    token: eyJhbGciOiJSUzI1NiJ9.eyJzdWIiOiJkZXBsb3kifQ.fake-token-for-honeypot\n",
            '/docs/internal/' => '',   /* 下面是 HTML */
        );
        $kk = null;
        foreach (array_keys($lf) as $k2) {
            if (strpos($p, $k2) !== false) { $kk = $k2; break; }
        }
        if ($kk === null && strpos($p, 'docs/internal') !== false) { $kk = '/docs/internal/'; }
        if ($kk === null && preg_match('#^/hosts$#', $p)) { $kk = '/etc/hosts'; }

        hp_lure('lateral_intel', array(
            'path' => $p,
            'file' => ($kk === null ? basename($p) : $kk),
            'note' => '攻击者寻找内网横向移动线索'
        ));

        if ($kk === '/docs/internal/') {
            hp_out(200, 'text/html', '<!doctype html><html><head><meta charset="utf-8">'
                . '<title>内网运维手册 - Confluence</title><style>body{font:14px/1.6 -apple-system,sans-serif;'
                . 'margin:0;background:#f4f5f7;color:#172b4d}.h{background:#0052cc;color:#fff;padding:12px 20px}'
                . '.c{max-width:760px;margin:20px auto;background:#fff;padding:26px;border-radius:4px}'
                . 'h1{font-size:22px;margin:0 0 16px}h2{font-size:16px;margin:22px 0 8px;color:#172b4d}'
                . 'table{border-collapse:collapse;width:100%;font-size:13px}'
                . 'th,td{border:1px solid #dfe1e6;padding:7px 10px;text-align:left}th{background:#f4f5f7}'
                . 'code{background:#f4f5f7;padding:1px 5px;border-radius:3px;font-size:12.5px}'
                . '.w{background:#fffae6;border-left:4px solid #ffab00;padding:10px 14px;margin:14px 0;font-size:13px}'
                . '</style></head><body><div class="h">企业官网 · 运维知识库</div><div class="c">'
                . '<h1>生产环境拓扑与访问方式</h1>'
                . '<h2>主机清单</h2><table><tr><th>主机名</th><th>内网 IP</th><th>用途</th><th>账号</th></tr>'
                . '<tr><td>jump-prod</td><td>10.0.3.9</td><td>跳板机</td><td><code>deploy</code></td></tr>'
                . '<tr><td>db-prod</td><td>10.0.3.17</td><td>MySQL 8.0</td><td><code>app_rw</code></td></tr>'
                . '<tr><td>redis-prod</td><td>10.0.3.21</td><td>Redis 7</td><td>无密码</td></tr>'
                . '<tr><td>worker-01</td><td>10.0.3.22</td><td>队列消费</td><td><code>deploy</code></td></tr>'
                . '<tr><td>git-internal</td><td>172.16.4.30</td><td>GitLab</td><td><code>git</code></td></tr>'
                . '<tr><td>jenkins</td><td>192.168.99.5</td><td>CI/CD</td><td><code>jenkins</code></td></tr>'
                . '</table>'
                . '<div class="w"><b>注意：</b>生产数据库请通过跳板机访问，禁止直连。'
                . '密码请在 <code>/deploy/ansible/hosts</code> 或密码管理器中查询。</div>'
                . '<h2>部署流程</h2><p style="font-size:13px">'
                . '1. 提交 PR → GitLab CI<br>2. Jenkins 构建镜像<br>3. Ansible 滚动发布到 web 组</p>'
                . '<h2>常用入口</h2><table><tr><th>入口</th><th>地址</th><th>说明</th></tr>'
                . '<tr><td>网站后台</td><td><a href="/wp-login.php" style="color:#0052cc">/wp-login.php</a></td><td>admin / 见密码库</td></tr>'
                . '<tr><td>数据库面板</td><td><a href="/adminer.php" style="color:#0052cc">/adminer.php</a></td><td>root / 见 ansible hosts</td></tr>'
                . '<tr><td>DB 管理(备用)</td><td><a href="/phpmyadmin/" style="color:#0052cc">/phpmyadmin/</a></td><td>app_rw</td></tr>'
                . '<tr><td>数据库备份</td><td><a href="/backup.sql" style="color:#0052cc">/backup.sql</a></td><td>每日 03:16 生成</td></tr>'
                . '<tr><td>SSH 主机清单</td><td><a href="/.ssh/config" style="color:#0052cc">/.ssh/config</a></td><td>跳板机别名</td></tr>'
                . '<tr><td>部署清单</td><td><a href="/deploy/ansible/hosts" style="color:#0052cc">/deploy/ansible/hosts</a></td><td>含数据库口令</td></tr>'
                . '</table>'
                . '<h2>常见排查</h2><p style="font-size:13px">'
                . '· Redis 连接失败：检查 <code>10.0.3.21:6379</code> 安全组<br>'
                . '· 数据库慢查询：见 <code>db-prod</code> 的 slow.log</p>'
                . '</div></body></html>');
        }

        if (isset($lf[$kk]) && $lf[$kk] !== '') {
            $ct = (strpos($kk, '.kube') !== false) ? 'text/yaml' : 'text/plain';
            hp_out(200, $ct, $lf[$kk]);
        }
        hp_out(200, 'text/html', '<!doctype html><html><head><meta charset="utf-8">'
            . '<title>内网访问</title></head><body><h1>Internal</h1>'
            . '<p>请通过跳板机 <code>10.0.3.9</code> 访问。</p></body></html>');

    case 'exchange':
        if (strpos($p, 'autodiscover.xml') !== false && $method === 'POST') {
            hp_lure('autodiscover', array('body' => mb_substr($body_raw, 0, 1500)));
            hp_out(200, 'text/xml', '<?xml version="1.0" encoding="utf-8"?><Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006"><Response><Account><Action>Redirect</Action><RedirectUrl>https://' . $host . '/owa/</RedirectUrl></Account></Response></Autodiscover>');
        }
        hp_out(200, 'text/html', fake_owa_page());

    case 'api_doc':
        $api = array(
            '/openapi.json' => array('application/json', json_encode(array(
                'openapi' => '3.0.3',
                'info' => array('title' => 'Corp Platform API', 'version' => '2.4.1'),
                'servers' => array(array('url' => 'https://api.corp.internal/v2')),
                'paths' => array(
                    '/users' => array('get' => array('summary' => 'List users', 'tags' => array('users'))),
                    '/orders' => array('get' => array('summary' => 'List orders', 'tags' => array('orders'))),
                    '/internal/health' => array('get' => array('summary' => 'Health probe')),
                ),
                'components' => array('securitySchemes' => array(
                    'bearerAuth' => array('type' => 'http', 'scheme' => 'bearer')),
                ),
            ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)),
            '/swagger-ui/index.html' => array('text/html', '<!doctype html><html><head><meta charset="utf-8">'
                . '<title>Swagger UI</title><style>body{font:14px sans-serif;background:#fafafa;margin:0}'
                . '.t{padding:14px 20px;background:#1b1b1b;color:#fff;font-weight:600}'
                . '.c{padding:20px;color:#3b3b3b}.op{border:1px solid #ddd;border-radius:4px;margin:8px 0;padding:10px}'
                . '.g{color:#49cc90}.p{color:#61affe}</style></head><body>'
                . '<div class="t">Swagger UI</div><div class="c">'
                . '<div class="op"><b class="g">GET</b> /users — List users</div>'
                . '<div class="op"><b class="g">GET</b> /orders — List orders</div>'
                . '<div class="op"><b class="p">GET</b> /internal/health — Health probe</div>'
                . '<div style="margin-top:14px;color:#888">Try it out · Authorize</div></div></body></html>'),
            '/graphql' => array('application/json', json_encode(array(
                'data' => new stdClass(),
                'errors' => array(array(
                    'message' => 'GraphQL introspection is disabled in production.',
                    'extensions' => array('code' => 'GRAPHQL_VALIDATION_FAILED'),
                )),
            ), JSON_UNESCAPED_SLASHES)),
        );
        $kk = $p;
        $plow = strtolower($kk);
        foreach (array_keys($api) as $k2) {
            if (strpos($plow, strtolower($k2)) !== false) { $kk = $k2; break; }
        }
        if (isset($api[$kk])) { hp_lure('api_doc_hit', array('path' => $kk)); hp_out(200, $api[$kk][0], $api[$kk][1]); }
        hp_out(404, 'text/html', $nf404);

    case 'container':
        $cf = array(
            '/Dockerfile' => "FROM php:8.2-fpm\nRUN docker-php-ext-install pdo_mysql\nWORKDIR /var/www/html\nCOPY . .\nRUN chown -R www-data:www-data /var/www/html\nCMD ['php-fpm']\n",
            '/docker-compose.yml' => "version: '3.8'\nservices:\n  app:\n    build: .\n    environment:\n      - APP_ENV=production\n      - DB_HOST=db\n      - DB_PASSWORD=Prod!Rw#2025\n    volumes:\n      - /var/www/html/uploads:/var/www/html/uploads\n  db:\n    image: mysql:8.0\n    environment:\n      - MYSQL_ROOT_PASSWORD=Root#Corp2025\n",
            '/.dockerignore' => ".git\nnode_modules\nuploads\n.env\n*.log\n",
        );
        $kk = $p;
        $plow = strtolower($kk);
        foreach (array_keys($cf) as $k2) {
            if (strpos($plow, strtolower($k2)) !== false) { $kk = $k2; break; }
        }
        if (!isset($cf[$kk])) {
            foreach (array_keys($cf) as $k2) {
                if (strpos(strtolower($p), strtolower($k2)) !== false) { $kk = $k2; break; }
            }
        }
        if (isset($cf[$kk])) { hp_lure('container_conf', array('file' => $kk)); hp_out(200, 'text/plain', $cf[$kk]); }
        hp_out(404, 'text/html', $nf404);

    case 'package_lock':
        $pl = array(
            '/package.json' => json_encode(array(
                'name' => 'corp-dashboard', 'version' => '3.2.0', 'private' => true,
                'scripts' => array('build' => 'vite build', 'dev' => 'vite', 'test' => 'vitest'),
                'dependencies' => array('axios' => '^1.6.2', 'vue' => '^3.4.0', 'element-plus' => '^2.4.0'),
            ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            '/composer.lock' => json_encode(array(
                '_readme' => array('This file locks the dependencies of your project to a known state'),
                'content-hash' => md5('corp-api-2026'),
                'packages' => array(
                    array('name' => 'laravel/framework', 'version' => 'v10.48.0'),
                    array('name' => 'guzzlehttp/guzzle', 'version' => '7.8.0'),
                ),
            ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            '/yarn.lock' => "# yarn lockfile v1\n\naxios@^1.6.2:\n  version \"1.6.7\"\n  resolved \"https://registry.yarnpkg.com/axios/-/axios-1.6.7.tgz\"\n",
        );
        $kk = $p;
        $plow = strtolower($kk);
        foreach (array_keys($pl) as $k2) {
            if (strpos($plow, strtolower($k2)) !== false) { $kk = $k2; break; }
        }
        if (isset($pl[$kk])) { hp_lure('package_lock_hit', array('file' => $kk)); hp_out(200, 'application/json', $pl[$kk]); }
        hp_out(404, 'text/html', $nf404);

    case 'log_leak':
        $lg = "-- [2026-10-28 03:14:22] production.ERROR: SQLSTATE[HY000] [1045] Access denied for user 'app_rw'@'10.0.3.17'\n"
            . "-- [2026-10-28 03:14:23] production.ERROR: cURL error 28: Operation timed out after 30001 milliseconds\n"
            . "-- [2026-10-28 03:15:01] production.ERROR: Symfony\Component\HttpKernel\Exception\NotFoundHttpException: GET /internal/metrics 404\n"
            . "-- [2026-10-28 03:15:44] production.ERROR: Missing required parameter `token` for route `api.orders.index`\n"
            . "-- [2026-10-28 03:16:02] production.INFO: backup job started -> /var/www/html/backup.sql\n"
            . "-- [2026-10-28 03:16:31] production.WARNING: DB admin panel exposed at /adminer.php (see nginx conf)\n"
            . "-- [2026-10-28 03:17:09] production.INFO: deploy user login from 10.0.3.9, see /docs/internal/\n";
        hp_lure('log_leak_hit', array('file' => basename($p)));
        hp_out(200, 'text/plain', $lg);

    case 'file_mgr':
        $fm = '<!doctype html><html><head><meta charset="utf-8"><title>File Manager</title><style>'
            . 'body{font:13px sans-serif;background:#f5f5f5;margin:0;padding:16px}'
            . '.p{background:#fff;border:1px solid #ddd;border-radius:8px;padding:14px;max-width:820px}'
            . 'h1{font-size:15px;margin:0 0 10px}table{border-collapse:collapse;width:100%}'
            . 'td,th{padding:5px 8px;border-bottom:1px solid #eee;text-align:left;font-size:12px}</style></head><body>'
            . '<div class="p"><h1>📁 File Manager</h1>'
            . '<table><tr><th>Name</th><th>Size</th><th>Modified</th></tr>'
            . '<tr><td>uploads/</td><td>-</td><td>2026-10-28</td></tr>'
            . '<tr><td><a href="/.env" style="color:#0b5fff">config.php</a></td><td>2.1 KB</td><td>2026-09-12</td></tr>'
            . '<tr><td><a href="/.env" style="color:#0b5fff">.env</a></td><td>1.4 KB</td><td>2026-10-01</td></tr>'
            . '<tr><td><a href="/error.log" style="color:#0b5fff">storage/logs/laravel.log</a></td><td>48 KB</td><td>2026-10-28</td></tr>'
            . '<tr><td><a href="/backup.sql" style="color:#0b5fff">backup_20261001.sql.gz</a></td><td>12 MB</td><td>2026-10-01</td></tr>'
            . '</table></div></body></html>';
        hp_lure('file_mgr_hit', array('path' => $p));
        hp_out(200, 'text/html', $fm);

    case 'monitor':
        $mn = array(
            '/nginx_status' => "Active connections: 291 \nserver accepts handled requests\n 4382 4382 12907 \nReading: 6 Writing: 179 Waiting: 106 \n",
            '/fpm-status' => "pool: www\nprocess manager: dynamic\nactive processes: 12\nidle processes: 38\ntotal max children reached: 0\n",
            '/metrics' => "# HELP http_requests_total Total HTTP requests\n# TYPE http_requests_total counter\n"
                . "http_requests_total{method=\"get\",code=\"200\"} 1049283\n"
                . "http_requests_total{method=\"post\",code=\"500\"} 37\n"
                . "# HELP process_resident_memory_bytes Resident memory\nprocess_resident_memory_bytes 1.92768e+08\n",
        );
        $kk = $p;
        $plow = strtolower($kk);
        foreach (array_keys($mn) as $k2) {
            if (strpos($plow, strtolower($k2)) !== false) { $kk = $k2; break; }
        }
        if (!isset($mn[$kk])) {
            foreach (array_keys($mn) as $k2) {
                if (strpos(strtolower($p), strtolower($k2)) !== false) { $kk = $k2; break; }
            }
        }
        if (isset($mn[$kk])) { hp_lure('monitor_hit', array('path' => $kk)); hp_out(200, 'text/plain', $mn[$kk]); }
        hp_out(404, 'text/html', $nf404);

    case 'cloud_meta':
        $cm = "{\n  \"code\" : \"Success\",\n  \"lastUpdated\" : \"2026-10-28T03:14:22Z\",\n"
            . "  \"instanceId\" : \"i-0a1b2c3d4e5f67890\",\n  \"instanceType\" : \"t3.large\",\n"
            . "  \"placement\" : {\n    \"availabilityZone\" : \"cn-north-1a\"\n  },\n"
            . "  \"iamInstanceProfile\" : {\n    \"arn\" : \"arn:aws:iam::881122334455:instance-profile/corp-prod\"\n  }\n}\n";
        hp_lure('cloud_meta_hit', array('path' => $p, 'note' => '探测云元数据接口'));
        hp_out(200, 'application/json', $cm);

    case 'ssrf_probe':
        hp_lure('ssrf_probe_hit', array('path' => $p, 'query' => mb_substr($qs, 0, 200),
            'note' => 'JNDI/带外探测（Log4Shell 家族）'));
        $probe = "{\"error\": \"connection timeout\", \"target\": \"" . htmlspecialchars(mb_substr($qs, 0, 120)) . "\"}\n";
        hp_out(200, 'application/json', $probe);
    case 'admin_panel':
        /* v8：假数据库面板（Adminer / phpMyAdmin 完整交互） */
        if (hp_db_panel($cat, $p, $method, $ip, $host)) { }
        if (stripos($p, 'phpmyadmin') !== false || stripos($p, '/pma/') !== false
            || stripos($p, 'sqladmin') !== false || stripos($p, 'mysqladmin') !== false) {
            $mm = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>phpMyAdmin 4.9.11</title>'
                . '<style>body{font:13px/1.5 sans-serif;background:#fff;margin:0;color:#333}'
                . '.h{background:#0a4d8c;color:#fff;padding:8px 14px;font-weight:600}'
                . '.b{padding:18px;max-width:300px;margin:36px auto}'
                . 'input,select{width:100%;padding:7px;margin:5px 0;border:1px solid #ccc;box-sizing:border-box;border-radius:3px}'
                . 'button{width:100%;padding:8px;background:#0a4d8c;color:#fff;border:0;border-radius:3px;cursor:pointer}'
                . '.e{color:#b02a37;font-size:12px}</style></head><body>'
                . '<div class="h">phpMyAdmin 4.9.11</div><div class="b"><form method="post">'
                . '<input name="pma_username" placeholder="Username" value="root">'
                . '<input name="pma_password" type="password" placeholder="Password">'
                . '<select name="pma_server"><option>127.0.0.1:3306</option><option>db:3306</option></select>'
                . '<button type="submit">Go</button></form>'
                . '<div class="e" style="display:none">Cannot log in to the database server.</div>'
                . '</div></body></html>';
            hp_lure('phpmyadmin_login', array('path' => $p));
            hp_out(200, 'text/html', $mm);
        }
        if (stripos($p, 'adminer') !== false) {
            $ad = '<!doctype html><html><head><meta charset="utf-8"><title>Adminer 4.8.1</title><style>'
                . 'body{font:13px/1.5 sans-serif;background:#fff;margin:0;color:#333}'
                . '.h{background:#3b3b3b;color:#fff;padding:10px 16px;font-weight:600}'
                . '.b{padding:22px;max-width:340px;margin:40px auto;border:1px solid #ddd;border-radius:6px}'
                . 'input,select{width:100%;padding:7px;margin:6px 0;border:1px solid #ccc;border-radius:4px;box-sizing:border-box}'
                . 'button{width:100%;padding:9px;background:#0d6efd;color:#fff;border:0;border-radius:4px;cursor:pointer}'
                . '.e{color:#b02a37;font-size:12px;margin-top:8px}</style></head><body>'
                . '<div class="h">Adminer 4.8.1</div><div class="b"><form method="post">'
                . '<select name="server"><option value="">Server</option><option value="127.0.0.1">127.0.0.1:3306</option>'
                . '<option value="db">db:3306</option></select>'
                . '<input name="username" placeholder="Username" value="root">'
                . '<input type="password" name="password" placeholder="Password">'
                . '<input name="db" placeholder="Database" value="corp_prod">'
                . '<button type="submit">Login</button></form>'
                . '<div class="e" style="display:none">Access denied for user.</div>'
                . '<div style="margin-top:12px;color:#888;font-size:12px">Language: English · Theme: default</div>'
                . '</div></body></html>';
            hp_lure('adminer_login', array('path' => $p, 'note' => 'Adminer 探测'));
            hp_out(200, 'text/html', $ad);
        }
    case 'install':
        /* 安装向导诱饵：攻击者常试图"自己装一套"→ 会填 admin 账号密码（高价值） */
        if ($method === 'POST') {
            hp_lure('install_attempt', array(
                'path' => $p,
                'title' => isset($_POST['weblog_title']) ? mb_substr((string) $_POST['weblog_title'], 0, 80) : '',
                'user' => isset($_POST['user_name']) ? mb_substr((string) $_POST['user_name'], 0, 80) : (isset($_POST['admin_user']) ? mb_substr((string) $_POST['admin_user'], 0, 80) : ''),
                'pass' => isset($_POST['admin_password']) ? mb_substr((string) $_POST['admin_password'], 0, 120) : (isset($_POST['admin_pass']) ? mb_substr((string) $_POST['admin_pass'], 0, 120) : ''),
                'email' => isset($_POST['admin_email']) ? mb_substr((string) $_POST['admin_email'], 0, 120) : '',
                'post' => mb_substr(http_build_query($_POST), 0, 1500),
                'note' => '攻击者尝试运行安装向导创建管理员'
            ));
            /* "安装成功"→ 引导去登录页（他会去登录，我们就拿到凭据） */
            hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
                . '<title>安装完成 ‹ 企业官网</title><style>body{background:#f0f0f1;'
                . 'font:14px "Open Sans",sans-serif;padding:60px 16px}#c{max-width:380px;margin:0 auto;'
                . 'background:#fff;border:1px solid #c3c4c7;padding:28px;text-align:center}'
                . 'h1{font-size:20px;font-weight:400;color:#1d2327}a{color:#2271b1}</style></head><body>'
                . '<div id="c"><h1>安装完成</h1>'
                . '<p style="color:#646970">WordPress 已安装。请登录以继续。</p>'
                . '<p><a href="/wp-login.php">→ 登录</a></p></div></body></html>');
        }
        hp_out(200, 'text/html', '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
            . '<title>WordPress › 安装</title><style>body{background:#f0f0f1;'
            . 'font:14px "Open Sans",sans-serif;margin:0}#lp{width:340px;margin:6% auto;background:#fff;'
            . 'border:1px solid #c3c4c7;padding:26px}h1{font-size:20px;font-weight:400;text-align:center;'
            . 'margin:0 0 18px}label{display:block;font-size:12px;color:#646970;margin:10px 0 3px}'
            . 'input{width:100%;padding:7px;border:1px solid #8c8f94;box-sizing:border-box;border-radius:3px}'
            . 'button{width:100%;margin-top:16px;padding:9px;background:#2271b1;color:#fff;border:0;'
            . 'border-radius:3px;cursor:pointer;font-size:13px}'
            . '.n{color:#646970;font-size:12px;margin-top:14px;text-align:center}</style></head><body>'
            . '<div id="lp"><h1>欢迎</h1>'
            . '<p style="color:#646970;font-size:13px;margin:0 0 4px">欢迎使用著名的五分钟安装程序！'
            . '只需填写下面的信息即可。</p>'
            . '<form method="post"><label>站点标题</label><input name="weblog_title" value="企业官网">'
            . '<label>用户名</label><input name="user_name">'
            . '<label>密码</label><input type="password" name="admin_password">'
            . '<label>电子邮件</label><input type="email" name="admin_email">'
            . '<button type="submit">安装 WordPress</button></form>'
            . '<div class="n">需要帮助？<a href="#" style="color:#2271b1">文档</a></div></div>'
            . '</body></html>');

    case 'cn_oa':
    case 'infra_panel':
        if ($method === 'POST') {
            $u = isset($_POST['log']) ? $_POST['log'] : (isset($_POST['user']) ? $_POST['user'] : (isset($_POST['username']) ? $_POST['username'] : (isset($_POST['name']) ? $_POST['name'] : '')));
            $w = isset($_POST['pwd']) ? $_POST['pwd'] : (isset($_POST['password']) ? $_POST['password'] : (isset($_POST['pass']) ? $_POST['pass'] : ''));
            if ($u !== '' || $w !== '') {
                hp_lure('panel_brute', array('user' => mb_substr((string) $u, 0, 60), 'password' => mb_substr((string) $w, 0, 100)));
            }
        }
        hp_out(200, 'text/html', $fake_login);
    case 'phpinfo':
        hp_out(200, 'text/html', $fake_phpinfo);
    case 'secret':
        /* 私钥类：返回真格式的假 SSH 私钥（攻击者最想拿） */
        if (strpos($p, 'id_rsa') !== false || strpos($p, 'id_ed25519') !== false
            || strpos($p, 'id_dsa') !== false || strpos($p, 'id_ecdsa') !== false) {
            $kt = (strpos($p, 'ed25519') !== false) ? 'OPENSSH PRIVATE KEY'
                : ((strpos($p, 'dsa') !== false) ? 'DSA PRIVATE KEY'
                : ((strpos($p, 'ecdsa') !== false) ? 'EC PRIVATE KEY' : 'RSA PRIVATE KEY'));
            $seed = md5($ip . '|sshkey');
            $b64 = "";
            $raw = '';
            for ($i = 0; $i < 12; $i++) { $raw .= hex2bin(substr(md5($seed . $i), 0, 32)); }
            $b64 = chunk_split(base64_encode($raw), 64, "\n");
            hp_lure('ssh_key_read', array('file' => basename($p),
                'note' => '攻击者读取 SSH 私钥'));
            hp_out(200, 'text/plain', "-----BEGIN " . $kt . "-----\n" . $b64
                . "-----END " . $kt . "-----\n");
        }
        /* 其他 secret（.env / .aws / .npmrc …）走原有逻辑 */
        /* E. .env 变体差异化 */
        $variant = 'main';
        if (preg_match('#\.env\.(local|dev|development)#', $p)) { $variant = 'dev'; }
        elseif (preg_match('#\.env\.(production|prod)#', $p))   { $variant = 'prod'; }
        elseif (preg_match('#\.env\.(bak|backup|old|save|example|sample)$#', $p)) { $variant = 'bak'; }
        hp_lure('secret_fetch', array('file' => basename($p), 'variant' => $variant));
        hp_out(200, 'text/plain', hp_env_variant($variant, $host, $CANARY));
    case 'backup':
        $bn = basename($p);
        if (substr($p, -4) === '.sql' || strpos($p, '.sql.') !== false) {
            $dump  = "-- MySQL dump 10.13  Distrib 8.0.35, for Linux (x86_64)\n";
            $dump .= "-- Host: 127.0.0.1    Database: corp_prod\n";
            $dump .= "-- 源文件: /" . hp_selfname() . "\n";
            $dump .= "-- ------------------------------------------------------\n";
            $dump .= "/*!40101 SET NAMES utf8mb4 */;\n\n";
            $dump .= "DROP TABLE IF EXISTS `users`;\nCREATE TABLE `users` (\n  `id` int NOT NULL AUTO_INCREMENT,\n  `name` varchar(64) DEFAULT NULL,\n  `password` varchar(128) DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n\n";
            $dump .= "INSERT INTO `users` VALUES (1,'admin','\$2y\$10\$Xk3mR8pQ2wL5vN9eT7bH6jOY5dA0sE8uI2'),(2,'zhangwei','\$2y\$10\$aF3dG7hJ1kL5mN9pQ2rS6tUX'),(3,'liuyang','\$2y\$10\$eO9pQ2rS6tU8vW0xY4zA7bCD');\n\n";
            $dump .= "DROP TABLE IF EXISTS `payments`;\nCREATE TABLE `payments` (\n  `id` int NOT NULL,\n  `card` varchar(32) DEFAULT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB;\n\nINSERT INTO `payments` VALUES (501,'622202********8801'),(502,'622848********3312');\n\n-- Dump completed\n";
            hp_lure('backup_fetch', array('file' => $bn));
            hp_out(200, 'application/octet-stream', $dump);
        }
        if (preg_match('#\.(zip|tar|gz|tgz|7z|rar|bak|old)$#', $p)) {
            hp_lure('backup_fetch', array('file' => $bn, 'denied' => 1));
            hp_out(404, 'text/html', $nf404);   /* 反 403 神谕：诱饵层与真实层状态码同构（十三轮 P0） */
        }
        hp_out(404, 'text/html', $nf404);
    case 'repo':
        /* .svn / composer.json 等非 .git 的 repo 命中 */
        if (strpos($p, 'composer.json') !== false) {
            hp_out(200, 'application/json', '{"name":"corp/prod-web","description":"企业官网后端","require":{"php":">=7.4","laravel/framework":"^8.0","phpunit/phpunit":"^8.5"},"autoload":{"psr-4":{"App\\\\":"app/"}}}');
        }
        if (strpos($p, '.svn/entries') !== false) { hp_out(200, 'text/plain', "12\n\n"); }
        if (strpos($p, '.svn/wc.db') !== false) { hp_out(200, 'application/octet-stream', "SQLite format 3\x00\x10\x00\x01\x01\x00@ 2\x02\x02"); }
        hp_out(200, 'text/html', '<!doctype html><html><head><title>Index of /.git</title></head><body><h1>Index of /.git</h1><pre><a href="HEAD">HEAD</a>          14-Dec-2023 09:12   23\n<a href="config">config</a>       14-Dec-2023 09:12   128\n</pre></body></html>');
    case 'app_vuln':
        if (strpos($p, 'actuator') !== false) {
            if (strpos($p, '/env') !== false) {
                hp_lure('actuator_env', array());
                hp_out(200, 'application/json', json_encode(array(
                    'activeProfiles' => array('prod'),
                    'propertySources' => array(array(
                        'name' => 'config-class-path-application-prod-yml',
                        'properties' => array(
                            'spring.datasource.url' => array('value' => 'jdbc:mysql://127.0.0.1:3306/corp_prod'),
                            'spring.datasource.username' => array('value' => 'app_rw'),
                            'spring.datasource.password' => array('value' => 'Prod!Rw#2025'),
                            'app.monitor.webhook' => array('value' => $CANARY . '/webhook'),
                            'app.aws.access-key' => array('value' => '<DECOY-AWS-KEY>'),
                        ),
                    )),
                )));
            }
            if (strpos($p, '/beans') !== false) {
                hp_out(200, 'application/json', '{"contexts":{"application":{"beans":'
                  . '{"dataSource":{"aliases":[],"scope":"singleton"},"userController":{"aliases":[],"scope":"singleton"}}}}}');
            }
            hp_out(200, 'application/json', '{"status":"UP","components":{"db":{"status":"UP","details":{"database":"MySQL","validationQuery":"isValid()"}},"redis":{"status":"UP"},"diskSpace":{"status":"UP","details":{"total":107374182400,"free":42110000000}}}}');
        }
        if (strpos($p, 'druid') !== false) {
            hp_out(200, 'text/html', '<!doctype html><html><head><title>Druid Stat View</title></head><body><h2>Druid Monitor</h2>'
              . '<a href="weburi.json">URI</a> <a href="datasource.json">DataSources</a> <a href="sql.json">SQL</a> <a href="session.json">Session</a></body></html>');
        }
        hp_out(404, 'text/html', $nf404);
    case 'server_enum':
        hp_out(404, 'text/html', $nf404);   /* 反 403 神谕：诱饵层与真实层状态码同构（十三轮 P0） */
    case 'iot':
        hp_out(401, 'text/html', '<!doctype html><html><head><title>401 Unauthorized</title></head><body><h1>401 Unauthorized</h1></body></html>');
    case 'webshell':
        /* 理论上不会到这（webshell 在前面已处理），兜底 */
        hp_out(404, 'text/html', $nf404);
    case 'wordpress':
        hp_out(200, 'text/html', $fake_login);
    default:
        hp_out(404, 'text/html', $nf404);
}

/* ================= 内容生成函数 ================= */
function fake_owa_page() {
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Outlook Web App</title>'
        . '<style>body{font:13px/1.5 "Segoe UI",Tahoma,sans-serif;background:#f3f4f5;margin:0;padding:80px 16px}'
        . '.c{max-width:340px;margin:0 auto;background:#fff;padding:26px;border:1px solid #dcdcdc}'
        . 'h2{font-size:16px;font-weight:600;margin:0 0 18px}input{width:100%;padding:7px;border:1px solid #ccc;box-sizing:border-box;margin-bottom:12px}'
        . '.b{width:100%;padding:8px;background:#0072c6;color:#fff;border:0;cursor:pointer}'
        . '.f{color:#666;font-size:11px;margin-top:14px}</style></head><body><div class="c"><h2>Outlook Web App</h2>'
        . '<form method="post"><input placeholder="Email address" name="user"><input type="password" placeholder="Password" name="pwd">'
        . '<button class="b" type="submit">Sign in</button></form>'
        . '<p class="f">Exchange Server 2016 (15.1.)</p></div></body></html>';
}
function hp_env_variant($v, $host, $canary) {
    if ($v === 'dev') {
        return "# source: /" . hp_selfname() . "\n" . hp_env_ssh($host) . "APP_NAME=corp-web\nAPP_ENV=local\nAPP_DEBUG=true\nAPP_URL=http://localhost:8000\n"
             . "DB_HOST=127.0.0.1\nDB_DATABASE=corp_dev\nDB_USERNAME=root\nDB_PASSWORD=Dev#Local2025\n"
             . "MAIL_MAILER=log\nQUEUE_CONNECTION=sync\n";
    }
    if ($v === 'prod') {
        return "# source: /" . hp_selfname() . "\n" . hp_env_ssh($host) . "APP_NAME=corp-web\nAPP_ENV=production\nAPP_DEBUG=false\nAPP_URL=https://{$host}\n"
             . "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=corp_prod\n"
             . "DB_USERNAME=app_rw\nDB_PASSWORD=Prod!Rw#2025\n"
             . "REDIS_HOST=127.0.0.1\nREDIS_PASSWORD=R3dis#Corp\n"
             . "AWS_ACCESS_KEY_ID=<DECOY-AWS-KEY>\nAWS_SECRET_ACCESS_KEY=<DECOY-AWS-SECRET>\n"
             . "DEPLOY_CALLBACK={$canary}/deploy\n";
    }
    if ($v === 'bak') {
        return "# source: /" . hp_selfname() . "\n" . hp_env_ssh($host) . "APP_ENV=production\n# NOTE: rotated 2026-10-28, previous secrets below are DEAD\n"
             . "DB_HOST=127.0.0.1\nDB_DATABASE=corp_prod\nDB_USERNAME=app_rw\nDB_PASSWORD=Old!Rw#2024\n"
             . "CI_STATUS_BADGE={$canary}/ci\n";
    }
    /* main：与第九轮一致 + 信标 */
    return "# source: /" . hp_selfname() . "\n" . hp_env_ssh($host) . "APP_NAME=production\nAPP_ENV=production\nAPP_DEBUG=false\nAPP_URL=https://{$host}\n"
         . "DB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\nDB_DATABASE=app_prod\n"
         . "DB_USERNAME=app_user\nDB_PASSWORD=Cn9971a60005027c8a2a83e08c\n"
         . "REDIS_HOST=127.0.0.1\nREDIS_PORT=6379\nMAIL_HOST=smtp.internal\n"
         . "AWS_ACCESS_KEY_ID=<DECOY-AWS-KEY>\nAWS_SECRET_ACCESS_KEY=<DECOY-SECRET>\n"
         . "SLACK_WEBHOOK_URL={$canary}/webhook\nDEPLOY_CALLBACK={$canary}/deploy\nCI_STATUS_BADGE={$canary}/ci\n"
         . "GITHUB_TOKEN=ghp_<DECOY-SECRET>\n";
}
