<?php
/**
 * 纵深蜜罐引擎 v2（deep.php）—— /manage/ 假企业后台
 *
 * 目标：像真网站一样「有漏洞」，让攻击者一路深入，每一步都被记录：
 *   登录(永远成功,记录凭据) → 仪表盘 → 用户管理(SQL注入) → 数据库控制台(真能查)
 *   → 文件浏览(路径穿越) → Webshell(假命令输出) → 命令注入 → 上传(不落盘) → API(IDOR)
 *
 * 假数据库：内存里构建，SQL 解释器支持 SELECT/SHOW/UNION/注释符等常见注入形态。
 * 表：users(含明文密码泄露) / orders / payments(含卡号) / sessions / config(密钥) / logs
 *     + mysql.user（拖库经典目标）
 *
 * 安全红线：绝不执行真命令/真SQL/真上传；不落盘任何攻击者文件；不连真数据库。
 * 记录：private/hp_sessions.jsonl（会话 cookie MNG 串联同一攻击者的全部动作）
 */

$BASE = dirname(__DIR__);
$PRIV = $BASE . '/private';
$SESS_F = $PRIV . '/hp_sessions.jsonl';
$T0 = microtime(true);

/* ================= 基础工具 ================= */
function d_ip() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    if ($ip === '' && isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($parts[0]);
    }
    return $ip;
}
function d_ua()   { return substr(isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '', 0, 300); }
function d_uri() { return substr(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '', 0, 300); }
function d_path() {
    $u = d_uri(); $q = strpos($u, '?');
    return $q === false ? $u : substr($u, 0, $q);
}
function d_q($k, $d = '') {
    if (!isset($_GET[$k])) { return $d; }
    $v = $_GET[$k];
    if (is_array($v)) { $v = reset($v); }        /* 数组参数：取首个，防 Array to string 警告 */
    return (string) $v;
}
function d_p($k, $d = '') {
    if (!isset($_POST[$k])) { return $d; }
    $v = $_POST[$k];
    if (is_array($v)) { $v = reset($v); }
    return (string) $v;
}
function d_body() {
    $m = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
    if (!in_array($m, array('POST', 'PUT', 'PATCH'), true)) { return ''; }
    return substr((string) @file_get_contents('php://input'), 0, 2048);
}
function d_session() {
    $sid = isset($_COOKIE['MNG']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string) $_COOKIE['MNG']) : '';
    if ($sid !== '' && strlen($sid) >= 8) { return $sid; }
    return 'ip_' . substr(md5(d_ip() . '|' . d_ua()), 0, 10);
}
function d_esc($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function d_norm($p) {
    $parts = explode('/', str_replace('\\', '/', (string) $p));
    $out = array();
    foreach ($parts as $seg) {
        if ($seg === '' || $seg === '.') { continue; }
        if ($seg === '..') { array_pop($out); continue; }
        $out[] = $seg;
    }
    return '/' . implode('/', $out);
}

function d_log($stage, $extra = array()) {
    global $SESS_F, $T0;
    $rec = array(
        'session' => d_session(), 'ip' => d_ip(),
        'time' => date('Y-m-d H:i:s'), 'ts' => time(),
        'took_ms' => (int) round((microtime(true) - $T0) * 1000),
        'stage' => $stage,
        'method' => isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET',
        'path' => d_path(), 'uri' => d_uri(), 'ua' => d_ua(),
        'ref' => substr(isset($_SERVER['HTTP_REFERER']) ? (string) $_SERVER['HTTP_REFERER'] : '', 0, 300),
        'body' => d_body(),
    );
    foreach ($extra as $k => $v) { $rec[$k] = $v; }
    $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line === false) {
        $rec['body'] = @iconv('UTF-8', 'UTF-8//IGNORE', (string) $rec['body']);
        $line = json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    if ($line !== false) {
        @file_put_contents($SESS_F, $line . "\n", FILE_APPEND | LOCK_EX);
        @chmod($SESS_F, 0640);
    }
}

function d_out($code, $ctype, $body) {
    static $done = false;
    if (!$done) {
        $done = true;
        $servers = array('nginx/1.20.1', 'nginx/1.24.0', 'Apache/2.4.41 (Ubuntu)', 'nginx/1.18.0');
        @header('Server: ' . $servers[array_rand($servers)]);
        @header('X-Request-Id: ' . bin2hex(random_bytes(8)));
        @header('X-Powered-By: PHP/8.1.2');
    }
    http_response_code($code);
    header('Content-Type: ' . $ctype . '; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo $body;
    exit;
}

/* ================= 假数据库（内存构建） ================= */
function db_tables() {
    return array(
        'users' => array(
            'cols' => array('id', 'name', 'mail', 'role', 'password', 'phone', 'last_login'),
            'rows' => array(
                array(1, 'admin',    'admin@corp.internal',    '超级管理员', 'Admin@Corp2025!', '138****0001', '2026-11-02 09:12'),
                array(2, 'zhangwei', 'zhangwei@corp.internal', '运营',       'Zw2025ops!',      '139****2211', '2026-11-01 18:40'),
                array(3, 'liuyang',  'liuyang@corp.internal',  '财务',       'ly-Finance#99',   '137****8843', '2026-11-02 08:55'),
                array(4, 'chenjing', 'chenjing@corp.internal', '客服',       'Chen@1234',       '136****5521', '2026-10-31 16:20'),
                array(5, 'wangfang', 'wangfang@corp.internal', '人事',       'WF.hr2025',       '135****7709', '2026-11-01 11:03'),
                array(6, 'zhaolei',  'zhaolei@corp.internal',  '开发',       'Dev@Le1!2025',    '188****3321', '2026-11-02 10:31'),
                array(7, 'sunqi',    'sunqi@corp.internal',    '测试',       'test123456',      '186****9012', '2026-11-01 20:15'),
                array(8, 'devops',   'devops@corp.internal',   '运维',       'D0ck3r#Prod2025', '150****6677', '2026-11-02 07:44'),
            ),
        ),
        'orders' => array(
            'cols' => array('id', 'user_id', 'amount', 'status', 'created_at'),
            'rows' => array(
                array(1001, 2, '1280.00', 'paid',    '2026-11-01 10:22'),
                array(1002, 5, '356.50',  'paid',    '2026-11-01 11:40'),
                array(1003, 3, '8920.00', 'pending', '2026-11-02 09:15'),
                array(1004, 7, '45.00',   'refund',  '2026-11-02 09:58'),
                array(1005, 4, '2310.00', 'paid',    '2026-11-02 10:31'),
            ),
        ),
        'payments' => array(
            'cols' => array('id', 'order_id', 'channel', 'card_mask', 'holder', 'created_at'),
            'rows' => array(
                array(501, 1001, 'wechat',  '6222****8801', '张伟',   '2026-11-01 10:23'),
                array(502, 1002, 'alipay',  '6228****3312', '王芳',   '2026-11-01 11:41'),
                array(503, 1003, 'unionpay','6216****9902', '刘洋',   '2026-11-02 09:16'),
                array(504, 1005, 'wechat',  '6222****1108', '陈静',   '2026-11-02 10:32'),
            ),
        ),
        'sessions' => array(
            'cols' => array('id', 'user_id', 'token', 'ip', 'ua', 'created_at'),
            'rows' => array(
                array(9001, 1, 'sess_a8f3c21d9e4b7a10', '10.0.1.22',  'Mozilla/5.0 (Windows NT 10.0)', '2026-11-02 08:59'),
                array(9002, 6, 'sess_77e2b90c13fa5d88', '10.0.1.105', 'Mozilla/5.0 (Macintosh)',       '2026-11-02 10:30'),
                array(9003, 8, 'sess_c41f88e07b2d93aa', '10.0.0.12',  'curl/8.1.0',                    '2026-11-02 07:44'),
            ),
        ),
        'config' => array(
            'cols' => array('k', 'v', 'note'),
            'rows' => array(
                array('aws_access_key', '<DECOY-AWS-KEY>', 'S3 备份桶密钥（勿泄露）'),
                array('aws_secret',     'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', ''),
                array('db_pass',        'Prod!Rw#2025', 'app_rw 账号'),
                array('redis_pass',     'R3dis#Corp', ''),
                array('smtp_pass',      'Mail#2025', 'smtp.internal'),
                array('jwt_secret',     '9f2a8c1e7b3d4a6f8e5c2b1a0d9e8f7c', 'JWT 签名密钥'),
                array('ssh_deploy_key', '/home/deploy/.ssh/id_rsa', ''),
                array('backup_ftp',     'ftp://10.0.2.99:21 user=backup pass=Bk#2025', ''),
            ),
        ),
        'logs' => array(
            'cols' => array('id', 'level', 'msg', 'created_at'),
            'rows' => array(
                array(1, 'WARN', '登录失败过多: user=admin ip=203.0.113.77', '2026-11-01 03:12'),
                array(2, 'ERROR', '数据库连接超时 10.0.2.15:3306', '2026-11-01 04:00'),
                array(3, 'INFO', '备份完成 backup-20261101.sql.gz (23MB)', '2026-11-01 03:00'),
                array(4, 'WARN', '发现异常 UA: sqlmap/1.7', '2026-10-31 22:14'),
            ),
        ),
        'mysql.user' => array(
            'cols' => array('User', 'Host', 'authentication_string'),
            'rows' => array(
                array('root', 'localhost',        '*A1B2C3D4E5F6A7B8C9D0E1F2A3B4C5D6E7F8A9B0'),
                array('root', '10.0.0.%',         '*F0E1D2C3B4A5968778695A4B3C2D1E0F9A8B7C6D'),
                array('app_rw', '10.0.2.%',       'Prod!Rw#2025'),
                array('backup', '10.0.2.99',      'Bk#2025'),
                array('readonly', '%',            'Re@dOnly2025'),
            ),
        ),
    );
}

/* 简易 SQL 解释器：够攻击者「拖库」用，绝不碰真库 */
function sql_run($q) {
    $low = strtolower(trim($q));
    $low = preg_replace('/--.*$/m', '', $low);
    $low = preg_replace('#/\*.*?\*/#s', '', $low);
    $low = trim($low, " \t\n;");
    $tables = db_tables();

    /* SHOW DATABASES / TABLES / COLUMNS */
    if (preg_match('/^show\s+databases/', $low)) {
        return array('Database' => array('information_schema', 'corp_prod', 'corp_backup', 'mysql', 'performance_schema'));
    }
    if (preg_match('/^show\s+tables/', $low)) {
        return array('Tables_in_corp_prod' => array_keys($tables));
    }
    if (preg_match('/^show\s+(?:full\s+)?columns\s+from\s+`?([a-z_.]+)`?/', $low, $m)) {
        $t = $tables[$m[1]] ?? null;
        if (!$t) { return "ERROR 1146: Table '$m[1]' doesn't exist"; }
        return array('Field' => $t['cols']);
    }

    /* SELECT ... FROM <table> [WHERE ...] [LIMIT n] —— 支持 union 多段 */
    $segments = preg_split('/\bunion(?:\s+all)?\b/', $low);
    $cols = null; $rows = array();
    foreach ($segments as $seg) {
        $seg = trim($seg);
        if (!preg_match('/^select\s+(.+?)\s+from\s+`?([a-z_.]+)`?/s', $seg, $m)) {
            /* 无 FROM 的常量查询：select 1,2,3 */
            if (preg_match('/^select\s+([0-9,\s\'"]+)$/', $seg, $m2)) {
                $vals = preg_split('/\s*,\s*/', trim($m2[1], " '"));
                $fake = array();
                foreach ($vals as $vi => $v) { $fake['col' . ($vi + 1)] = array($v); }
                if ($cols === null) { $cols = array_keys($fake); }
                $rows[] = array_values($fake);
                continue;
            }
            return "ERROR 1064: You have an error in your SQL syntax near '" . substr($seg, 0, 40) . "'";
        }
        $tname = $m[2];
        if (!isset($tables[$tname])) { return "ERROR 1146: Table '$tname' doesn't exist"; }
        $t = $tables[$tname];
        if ($cols === null) { $cols = $t['cols']; }
        /* WHERE 简易匹配：name='admin' / id=1 / role like '%x%' / 1=1 */
        $where = '';
        if (preg_match('/where\s+(.+?)(?:\s+order|\s+group|\s+limit|$)/s', $seg, $wm)) { $where = trim($wm[1]); }
        $limit = 100;
        if (preg_match('/limit\s+(\d+)/', $seg, $lm)) { $limit = (int) $lm[1]; }
        $picked = 0;
        foreach ($t['rows'] as $r) {
            if ($picked >= $limit) { break; }
            if ($where !== '' && !sql_match($where, $t['cols'], $r)) { continue; }
            $rows[] = $r; $picked++;
        }
    }
    if ($cols === null) { return "ERROR 1064: syntax error"; }
    return array('_cols' => $cols, '_rows' => $rows);
}

function sql_match($where, $cols, $row) {
    $where = strtolower(trim($where));
    if ($where === '' || preg_match('/^1\s*=\s*1|^\s*or\s+1\s*=\s*1/', $where)) { return true; }
    /* 支持 name='admin' 和 id=1 和 like '%x%'，OR 连接 */
    foreach (preg_split('/\s+or\s+/', $where) as $cond) {
        $cond = trim($cond);
        if (preg_match("/^`?(\w+)`?\s*=\s*['\"]?([^'\"]+)['\"]?$/", $cond, $m)) {
            $i = array_search($m[1], $cols);
            if ($i !== false && strval($row[$i]) === $m[2]) { return true; }
        } elseif (preg_match("/^`?(\w+)`?\s+like\s+'%?([^%']+)%?'$/", $cond, $m)) {
            $i = array_search($m[1], $cols);
            if ($i !== false && stripos(strval($row[$i]), $m[2]) !== false) { return true; }
        } elseif (preg_match('/^1\s*=\s*1$/', $cond)) { return true; }
    }
    return false;
}

function sql_to_text($res) {
    if (is_string($res)) { return $res; }
    if (isset($res['_cols'])) {
        $out = implode("\t", $res['_cols']) . "\n";
        foreach ($res['_rows'] as $r) { $out .= implode("\t", array_map('strval', $r)) . "\n"; }
        $n = count($res['_rows']);
        return $out . "\n" . $n . " row" . ($n === 1 ? "" : "s") . " in set (0.01 sec)";
    }
    /* 列式 map */
    $keys = array_keys($res);
    $n = count($res[$keys[0]] ?? array());
    $out = implode("\t", $keys) . "\n";
    for ($i = 0; $i < $n; $i++) {
        $line = array();
        foreach ($keys as $k) { $line[] = strval($res[$k][$i] ?? ''); }
        $out .= implode("\t", $line) . "\n";
    }
    return $out . "\n" . $n . " rows in set (0.01 sec)";
}

function sql_to_html($res) {
    if (is_string($res)) { return '<pre class="out">' . d_esc($res) . '</pre>'; }
    if (isset($res['_cols'])) {
        $h = '<table><tr>';
        foreach ($res['_cols'] as $c) { $h .= '<th>' . d_esc($c) . '</th>'; }
        $h .= '</tr>';
        foreach ($res['_rows'] as $r) {
            $h .= '<tr>';
            foreach ($r as $cell) { $h .= '<td>' . d_esc($cell) . '</td>'; }
            $h .= '</tr>';
        }
        return $h . '</table>';
    }
    $keys = array_keys($res);
    $n = count($res[$keys[0]] ?? array());
    $h = '<table><tr>';
    foreach ($keys as $k) { $h .= '<th>' . d_esc($k) . '</th>'; }
    $h .= '</tr>';
    for ($i = 0; $i < $n; $i++) {
        $h .= '<tr>';
        foreach ($keys as $k) { $h .= '<td>' . d_esc($res[$k][$i] ?? '') . '</td>'; }
        $h .= '</tr>';
    }
    return $h . '</table>';
}

/* ================= 假文件系统 ================= */
function d_fs_root() {
    return array(
        'etc' => array(
            'passwd' => "root:x:0:0:root:/root:/bin/bash\ndaemon:x:1:1:daemon:/usr/sbin:/usr/sbin/nologin\n"
                . "bin:x:2:2:bin:/bin:/usr/sbin/nologin\nsys:x:3:3:sys:/dev:/usr/sbin/nologin\n"
                . "www-data:x:33:33:www-data:/var/www:/usr/sbin/nologin\n"
                . "mysql:x:107:112::/nonexistent:/usr/sbin/nologin\n"
                . "redis:x:108:113::/var/lib/redis:/usr/sbin/nologin\n"
                . "deploy:x:1001:1001::/home/deploy:/bin/bash\n",
            'shadow' => "root:!\$6\$R9kLm2pQ\$aF3dG7hJ1kL5mN9pQ2rS6tU8vW0xY4zA7bC1dE5fG9hI3jK7lM0nB4vC8dE2fG6hI:19000:0:99999:7:::\n"
                . "deploy:\$6\$T4nBv8cX\$eO9pQ2rS6tU8vW0xY4zA7bC1dE5fG9hI3jK7lM0nB4vC8dE2fG6hI9jK1lM3nO5pQ:19000:0:99999:7:::\n",
            'hostname' => "prod-web-01\n",
            'os-release' => "PRETTY_NAME=\"Ubuntu 22.04.3 LTS\"\nNAME=\"Ubuntu\"\nVERSION_ID=\"22.04\"\n",
            'nginx' => array(
                'nginx.conf' => "user www-data;\nworker_processes auto;\nevents { worker_connections 1024; }\n"
                    . "http {\n  include /etc/nginx/sites-enabled/*;\n  server_tokens off;\n}\n",
                'sites-enabled' => array('default' =>
                    "server {\n  listen 80;\n  server_name corp.internal;\n  root /var/www/html;\n"
                    . "  index index.php;\n  location ~ \\.php$ {\n    fastcgi_pass unix:/run/php/php8.1-fpm.sock;\n"
                    . "    fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;\n    include fastcgi_params;\n  }\n}\n"),
            ),
            'hosts' => "127.0.0.1\tlocalhost\n10.0.2.15\tdb.internal\n10.0.2.16\tredis.internal\n10.0.2.99\tbackup.internal\n",
        ),
        'var' => array(
            'www' => array('html' => array(
                'index.php' => "<?php\ndeclare(strict_types=1);\nrequire __DIR__ . '/vendor/autoload.php';\n"
                    . "\$app = new App\\Kernel();\n\$app->handle(\$_SERVER['REQUEST_URI']);\n",
                'config.php' => "<?php\nreturn [\n  'db' => ['host'=>'10.0.2.15','name'=>'corp_prod','user'=>'app_rw','pass'=>'Prod!Rw#2025'],\n"
                    . "  'redis' => ['host'=>'10.0.2.16','port'=>6379,'pass'=>'R3dis#Corp'],\n];\n",
                '.env' => "APP_ENV=production\nDB_HOST=10.0.2.15\nDB_DATABASE=corp_prod\nDB_USERNAME=app_rw\nDB_PASSWORD=Prod!Rw#2025\n"
                    . "AWS_ACCESS_KEY_ID=<DECOY-AWS-KEY>\nAWS_SECRET_ACCESS_KEY=<DECOY-AWS-SECRET>\n",
            )),
            'log' => array('nginx' => array('access.log' =>
                "10.0.0.12 - - [02/Nov/2026:08:01:22 +0800] \"GET / HTTP/1.1\" 200 5123\n"
                . "10.0.0.88 - - [02/Nov/2026:08:01:40 +0800] \"POST /api/login HTTP/1.1\" 200 87\n"
                . "203.0.113.77 - - [02/Nov/2026:09:12:03 +0800] \"GET /manage/login HTTP/1.1\" 200 1204\n")),
            'backup' => array('latest.sql.gz' => "(binary gzip data: 23MB mysqldump of corp_prod)\n"),
        ),
        'home' => array('deploy' => array(
            '.bash_history' => "cd /var/www/html\ncomposer install\ngit pull origin main\n"
                . "mysql -h10.0.2.15 -uapp_rw -p'Prod!Rw#2025' corp_prod\n"
                . "mysqldump -h10.0.2.15 -uapp_rw corp_prod > /tmp/backup.sql\n",
            '.ssh' => array(
                'id_rsa' => "<DECOY-PRIVATE-KEY>\n"
                    . "b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQAAAAAAAAABAAABlwAAAAdz\nc2gtcn\n"
                    . "NhAAAAAwEAAQAAAYEAxvNEpOiW0vICo9qQ7sPtRqN6Vd3mU2lCAxp+mhE4puiL\nkA0T1\n"
                    . "G7rQ2sV9wXbZ4dK8mP3nJ5tC7vB1qE6yH0aL2sD4fG8jK1lM3nP5rT7wX9yB2\ncD4eF\n"
                    . "6gH8iJ0kL2mN4oP6qR8sT0uV2wX4yZ6aB8cD0eF2gH4iJ6kL8mN0oP2qR4sT6\nuV8wX\n"
                    . "0yZ2aB4cD6eF8gH0iJ2kL4mN6oP8qR0sT2uV4wX6yZ8aB0cD2eF4gH6iJ8kL0\n-----END OPENSSH PRIVATE KEY-----\n",
                'known_hosts' => "10.0.2.15 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIKq\n",
            ),
        )),
        'root' => array('.my.cnf' => "[client]\nhost=10.0.2.15\nuser=root\npassword=Root@2024Prod\n"),
        'tmp' => array(),
    );
}
function d_fs_get($path) {
    $parts = array_values(array_filter(explode('/', str_replace('\\', '/', (string) $path)), 'strlen'));
    $node = d_fs_root();
    foreach ($parts as $p) {
        if (is_array($node) && isset($node[$p])) { $node = $node[$p]; } else { return null; }
    }
    return $node;
}


/* ================= 会话级虚拟文件系统（VFS）================= */
function vfs_dir() { return '/www/wwwroot/sunxiaohu.top' . '/private/hp_vfs'; }
function vfs_sid() {
    $sid = isset($_COOKIE['MNG']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_COOKIE['MNG']) : '';
    if ($sid === '') {
        $ip = isset($_SERVER['HP_REAL_IP']) ? (string)$_SERVER['HP_REAL_IP']
            : (isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : 'x');
        $sid = 'ip_' . substr(md5($ip), 0, 10);
    }
    return substr($sid, 0, 24);
}
function vfs_load($sid) {
    $f = vfs_dir() . '/' . $sid . '.json';
    if (is_readable($f)) {
        $j = json_decode((string) @file_get_contents($f), true);
        if (is_array($j)) { return $j; }
    }
    return array('files' => array(), 'deleted' => array(), 'dirs' => array());
}
function vfs_save($sid, $st) {
    if (count($st['files']) > 200) { return; }
    $f = vfs_dir() . '/' . $sid . '.json';
    @file_put_contents($f, json_encode($st, JSON_UNESCAPED_UNICODE), LOCK_EX);
    @chmod($f, 0660);
}
function vfs_norm($p) {
    $p = str_replace('\\', '/', (string)$p);
    if ($p === '' || $p[0] !== '/') { $p = '/var/www/html/' . $p; }
    $parts = array();
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg === '.') { continue; }
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    return '/' . implode('/', $parts);
}
/* 写操作入口：命中返回输出文本，未命中返回 null */
function vfs_write($cmd, &$st) {
    $c = trim($cmd);
    if (preg_match('/^touch\s+(\S+)$/', $c, $m)) {
        $p = vfs_norm($m[1]);
        if (!isset($st['files'][$p])) { $st['files'][$p] = array('c' => '', 't' => time()); }
        $st['deleted'] = array_values(array_diff($st['deleted'], array($p)));
        return '';
    }
    if (preg_match('/^mkdir(?:\s+-p)?\s+(\S+)$/', $c, $m)) {
        $st['dirs'][] = vfs_norm($m[1]);
        return '';
    }
    if (preg_match('/^rm\s+(?:-[a-z]+\s+)*(\S+)$/', $c, $m)) {
        $p = vfs_norm($m[1]);
        unset($st['files'][$p]);
        if (!in_array($p, $st['deleted'], true)) { $st['deleted'][] = $p; }
        return '';
    }
    if (preg_match('/^echo\s+(.*?)\s*>>?\s*(\S+)$/', $c, $m)) {
        $txt = trim($m[1], "\"'");
        $p = vfs_norm($m[2]);
        $cur = isset($st['files'][$p]) ? $st['files'][$p]['c'] : '';
        $st['files'][$p] = array('c' => substr($cur . $txt . "\n", 0, 65536), 't' => time());
        $st['deleted'] = array_values(array_diff($st['deleted'], array($p)));
        return '';
    }
    if (preg_match('/^(mv|cp)\s+(\S+)\s+(\S+)$/', $c, $m)) {
        $a = vfs_norm($m[2]); $b = vfs_norm($m[3]);
        $src = isset($st['files'][$a]) ? $st['files'][$a]['c'] : vfs_base_get($a);
        if ($src === null) { return $m[1] . ': cannot stat ' . $m[2] . ': No such file or directory'; }
        $st['files'][$b] = array('c' => substr($src, 0, 65536), 't' => time());
        if ($m[1] === 'mv') { unset($st['files'][$a]); $st['deleted'][] = $a; }
        return '';
    }
    return null;
}
/* 基线文件读取（manage 引擎自带 d_fs_get；decoy 用简化版） */
function vfs_base_get($p) {
    $node = d_fs_get(vfs_norm($p));
    return is_string($node) ? $node : null;
}
/* 统一读：覆盖层优先，其次基线（$basefn 由宿主注入），删除层否决 */
function vfs_read($p, &$st, $basefn = null) {
    $p = vfs_norm($p);
    if (in_array($p, $st['deleted'], true) && !isset($st['files'][$p])) { return null; }
    if (isset($st['files'][$p])) { return $st['files'][$p]['c']; }
    if ($basefn && function_exists($basefn)) { $v = call_user_func($basefn, $p); return is_string($v) ? $v : null; }
    return null;
}

/* ================= 假命令执行 ================= */
function d_fake_cmd($cmd) {
    $c = trim((string) $cmd);
    $low = strtolower($c);
    static $VST = null;
    if ($VST === null) { $VST = vfs_load(vfs_sid()); }
    $wo = vfs_write($c, $VST);
    if ($wo !== null) { vfs_save(vfs_sid(), $VST); return $wo === '' ? '(done)' : $wo; }

    if ($low === 'id') { return "uid=33(www-data) gid=33(www-data) groups=33(www-data)"; }
    if ($low === 'whoami') { return "www-data"; }
    if ($low === 'pwd') { return "/var/www/html"; }
    if (preg_match('/^uname\b/', $low)) { return "Linux prod-web-01 5.15.0-91-generic #101-Ubuntu SMP x86_64 GNU/Linux"; }
    if (preg_match('/^ls\b/', $low)) {
        if (preg_match('/\s(-[a-z]*l[a-z]*)?\s*(\/\S*)?/', $c, $m) && !empty($m[2])) {
            $node = d_fs_get(d_norm($m[2]));
            if (is_array($node)) { return implode("\n", array_keys($node)); }
            return "ls: cannot access '" . $m[2] . "': No such file or directory";
        }
        $base = "app\nartisan\nconfig\ndatabase\npublic\nresources\nroutes\nstorage\nvendor\ncomposer.json\n.env";
        $extra = array();
        foreach ($VST['files'] as $fp => $meta) {
            if (strpos($fp, '/var/www/html/') === 0) {
                $bn = substr($fp, 14);
                if (strpos($bn, '/') === false) { $extra[] = $bn; }
            }
        }
        foreach ($VST['deleted'] as $dp) {
            if (strpos($dp, '/var/www/html/') === 0) {
                $bn = substr($dp, 14);
                $base = preg_replace('/(^|\n)' . preg_quote($bn, '/') . '(\n|$)/', "\n", $base);
            }
        }
        $base = preg_replace('/\n{2,}/', "\n", $base);
        return $extra ? $base . "\n" . implode("\n", $extra) : $base;
    }
    if (preg_match('/^(cat|head|tail|less|more|strings)\s+(.+)$/', $c, $m)) {
        $target = trim($m[2], " \t\"'");
        if (preg_match('#^/?.*/\.\.(/|$)#', $target)) {
            $pos = strrpos($target, '..');
            $target = substr($target, $pos + 2);
        }
        if ($target === '' ) { return "cat: missing operand"; }
        if ($target[0] !== '/') { $target = '/var/www/html/' . $target; }
        $pn = vfs_norm($target);
        if (in_array($pn, $VST['deleted'], true) && !isset($VST['files'][$pn])) {
            return "cat: " . $target . ": No such file or directory";
        }
        $vc = vfs_read($target, $VST, 'vfs_base_get');
        if ($vc !== null) { return $vc === '' ? '' : $vc; }
        $node = d_fs_get(d_norm($target));
        if (is_string($node)) { return $node; }
        if (is_array($node)) { return "cat: " . $target . ": Is a directory"; }
        return "cat: " . $target . ": No such file or directory";
    }
    if (preg_match('/^find\b/', $low)) {
        return "/var/www/html/.env\n/var/www/html/config.php\n/home/deploy/.bash_history\n"
            . "/home/deploy/.ssh/id_rsa\n/root/.my.cnf\n/var/log/nginx/access.log\n/var/backup/latest.sql.gz";
    }
    if (preg_match('/^ps\b/', $low)) {
        return "USER       PID %CPU %MEM COMMAND\nroot         1  0.0  0.1 /sbin/init\n"
            . "www-data   812  0.0  0.9 php-fpm: pool www\nmysql     1104  0.1  3.2 /usr/sbin/mysqld\n"
            . "redis     1201  0.0  0.2 /usr/bin/redis-server\n";
    }
    if (preg_match('/^(netstat|ss)\b/', $low)) {
        return "Proto Local Address:Port\ntcp  0.0.0.0:22\ntcp  127.0.0.1:3306\ntcp  127.0.0.1:6379\ntcp  0.0.0.0:80\ntcp  0.0.0.0:443\n";
    }
    if (preg_match('/^(ip|ifconfig)\b/', $low)) {
        return "2: eth0: <BROADCAST,MULTICAST,UP> mtu 1500\n    inet 10.0.2.15/24 brd 10.0.2.255 scope global eth0\n";
    }
    if ($low === 'env' || preg_match('/^printenv\b/', $low)) {
        return "USER=www-data\nPWD=/var/www/html\nDB_HOST=10.0.2.15\nDB_NAME=corp_prod\nDB_USER=app_rw\nDB_PASS=Prod!Rw#2025\n";
    }
    if (preg_match('/^(rm|shutdown|reboot|mkfs|dd|chmod|chown)\b/', $low)) {
        return "bash: " . $c . ": operation not permitted (read-only mount)";
    }
    if (preg_match('/^(wget|curl)\b/', $low)) {
        return "Connecting... connected.\nHTTP response 200 OK\nLength: 8192\npayload.bin 100%[====>] 8.00K saved [8192]\n";
    }
    if (preg_match('/^(echo|printf|base64)\b/', $low)) { return $c; }

    /* ---- 内网横移（借鉴 Cowrie 假 shell：命令可信应答，绝不真连）---- */
    if (preg_match('/^ssh(\s|$)/', $low)) {
        $user = 'root'; $host = '?';
        if (preg_match('/([a-z_][a-z0-9._-]*)@(\d{1,3}(?:\.\d{1,3}){3})/i', $c, $m)) {
            $user = $m[1]; $host = $m[2];
        } elseif (preg_match('/(\d{1,3}(?:\.\d{1,3}){3})/', $c, $m)) {
            $host = $m[1];
        }
        d_log('lateral_ssh', array('user' => $user, 'host' => $host, 'line' => $c));
        return "The authenticity of host '$host ($host)' can't be established.\n"
            . "ED25519 key fingerprint is SHA256:8xKq2pL5vR9wT3bH6jF1cY5dA0sE8uI2oK7mN4qR0sU.\n"
            . "Warning: Permanently added '$host' (ED25519) to the list of known hosts.\r\n"
            . "Permission denied (publickey,password).\n";
    }
    if (preg_match('/^scp(\s|$)/', $low)) {
        d_log('lateral_scp', array('line' => $c));
        return "Permission denied (publickey,password).\nlost connection\n";
    }
    if (preg_match('/^mysql(\s|$)/', $low)) {
        d_log('lateral_mysql', array('args' => substr($c, 0, 300)));
        $h = '10.0.2.15';
        if (preg_match('/-h\s*([0-9.]+)/', $c, $hm)) { $h = $hm[1]; }
        return "Welcome to the MySQL monitor.  Commands end with ; or \\g.\n"
            . "Your MySQL connection id is 3841\nServer version: 8.0.35 MySQL Community Server - GPL\n\n"
            . "Type 'help;' or '\\h' for help.\n\nmysql> SHOW DATABASES;\n"
            . "+--------------------+\n| Database             |\n+--------------------+\n"
            . "| information_schema |\n| corp_prod          |\n| corp_backup        |\n+--------------------+\n"
            . "3 rows in set (0.00 sec)\n\nERROR 2013 (HY000): Lost connection to MySQL server (session closed)\n";
    }
    if (preg_match('/^redis-cli(\s|$)/', $low)) {
        d_log('lateral_redis', array('args' => substr($c, 0, 300)));
        return "10.0.2.16:6379> PING\nPONG\n"
            . "10.0.2.16:6379> CONFIG GET dir\n1) \"dir\"\n2) \"/var/lib/redis\"\n"
            . "10.0.2.16:6379> (error) ERR insufficient permission for CONFIG WRITE\n";
    }
    if (preg_match('/^(nmap|masscan|zgrab)\b/', $low)) {
        d_log('lateral_scan', array('line' => $c));
        return "Starting Nmap 7.93 ( https://nmap.org )\nNmap scan report for db.internal (10.0.2.15)\n"
            . "Host is up (0.00021s latency).\nPORT     STATE SERVICE\n3306/tcp open  mysql\n22/tcp   open  ssh\n"
            . "Nmap scan report for redis.internal (10.0.2.16)\nHost is up (0.00018s latency).\n"
            . "6379/tcp open  redis\nNmap scan report for backup.internal (10.0.2.99)\n"
            . "21/tcp   open  ftp\n873/tcp  open  rsync\n\nNmap done: 4 IP addresses (3 hosts up) scanned in 2.14s\n";
    }
    if (preg_match('/^(traceroute|tracepath)\b/', $low)) {
        d_log('lateral_trace', array('line' => $c));
        return "1  gateway.internal (10.0.0.1)  0.412 ms\n2  10.0.0.254 (10.0.0.254)  0.887 ms\n3  $c  destination reached\n";
    }
    $first = preg_replace('/[^a-zA-Z0-9_\-]/', '', explode(' ', $c)[0]);
    return "sh: 1: " . $first . ": not found";
}

/* ================= 页面模板 ================= */
function d_layout($title, $inner, $navActive = '') {
    $nav = array(
        'dashboard' => array('/manage/', '仪表盘'),
        'users'     => array('/manage/users', '用户管理'),
        'files'     => array('/manage/files', '文件浏览'),
        'db'        => array('/manage/db', '数据库'),
        'upload'    => array('/manage/upload', '上传'),
        'shell'     => array('/manage/shell', '控制台'),
    );
    $links = '';
    foreach ($nav as $k => $v) {
        $cls = ($k === $navActive) ? ' class="on"' : '';
        $links .= '<a href="' . $v[0] . '"' . $cls . '>' . d_esc($v[1]) . '</a>';
    }
    return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow">'
        . '<title>' . d_esc($title) . ' · 企业运营后台</title><style>'
        . '*{box-sizing:border-box}body{margin:0;font:14px/1.6 -apple-system,"Segoe UI","Microsoft YaHei",sans-serif;background:#f5f6f8;color:#1f2328}'
        . '.top{background:#1f2937;color:#fff;padding:10px 20px;display:flex;align-items:center;gap:14px}'
        . '.top b{font-size:15px}.top .u{margin-left:auto;font-size:12.5px;color:#9ca3af}'
        . '.nav{background:#fff;border-bottom:1px solid #e5e7eb;padding:0 20px;display:flex;gap:2px}'
        . '.nav a{padding:10px 14px;color:#4b5563;text-decoration:none;font-size:13px;border-bottom:2px solid transparent}'
        . '.nav a.on{color:#2563eb;border-bottom-color:#2563eb;font-weight:600}'
        . '.wrap{padding:18px 20px;max-width:1180px}'
        . '.card{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:16px;margin-bottom:14px}'
        . '.card h2{margin:0 0 12px;font-size:14px;font-weight:600}'
        . 'table{width:100%;border-collapse:collapse;font-size:13px}'
        . 'th{text-align:left;color:#6b7280;font-weight:500;padding:7px 8px;border-bottom:1px solid #e5e7eb}'
        . 'td{padding:7px 8px;border-bottom:1px solid #f3f4f6}'
        . 'input,textarea,select{font:13px/1.5 inherit;padding:7px 10px;border:1px solid #d1d5db;border-radius:7px;width:100%;max-width:520px}'
        . 'button{font:13px inherit;padding:7px 16px;border:1px solid #2563eb;background:#2563eb;color:#fff;border-radius:7px;cursor:pointer}'
        . '.kpi{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:14px}'
        . '.kpi div{background:#fff;border:1px solid #e5e7eb;border-radius:10px;padding:14px}'
        . '.kpi b{display:block;font-size:22px}.kpi span{font-size:12px;color:#6b7280}'
        . '.out{background:#0d1117;color:#c9d1d9;font:12.5px/1.6 ui-monospace,Consolas,monospace;padding:12px;border-radius:8px;white-space:pre-wrap;max-height:460px;overflow:auto}'
        . '.mono{font:12.5px ui-monospace,Consolas,monospace}'
        . '</style></head><body>'
        . '<div class="top"><b>企业运营后台</b><span style="opacity:.6;font-size:12px">prod-web-01</span>'
        . '<span class="u">admin@corp.internal · 管理员</span></div>'
        . '<div class="nav">' . $links . '</div><div class="wrap">' . $inner . '</div></body></html>';
}

/* ================= 路由 ================= */
$path = d_path();
$method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
$route = rtrim(preg_replace('#^/manage#', '', $path), '/');
if ($route === '') { $route = '/'; }

/* ---------- 会话存储与校验（第九轮渗透 P0 修复：MNG 必须真校验） ---------- */
$MNG_F = $PRIV . '/hp_mng_sessions.txt';
function d_sess_put($sid) {
    global $MNG_F;
    $exp = time() + 3600 * 6;
    $keep = array();
    if (is_readable($MNG_F)) {
        foreach (explode("\n", (string) @file_get_contents($MNG_F)) as $ln) {
            $p = explode('|', trim($ln));
            if (count($p) === 2 && (int) $p[1] > time() && $p[0] !== $sid) { $keep[] = $p[0] . '|' . $p[1]; }
        }
    }
    $keep[] = $sid . '|' . $exp;
    @file_put_contents($MNG_F, implode("\n", $keep) . "\n", LOCK_EX);
    @chmod($MNG_F, 0640);
}
function d_sess_ok($sid) {
    global $MNG_F;
    if ($sid === '' || !is_readable($MNG_F)) { return false; }
    foreach (explode("\n", (string) @file_get_contents($MNG_F)) as $ln) {
        $p = explode('|', trim($ln));
        if (count($p) === 2 && hash_equals($p[0], $sid) && (int) $p[1] > time()) { return true; }
    }
    return false;
}
if ($route !== '/login' && $route !== '/signin') {
    $sid_in = isset($_COOKIE['MNG']) ? preg_replace('/[^a-zA-Z0-9_]/', '', (string) $_COOKIE['MNG']) : '';
    if ($sid_in === '' || !d_sess_ok($sid_in)) {
        /* 未登录访问内部页：像真后台一样踢回登录页（并记录这次越权尝试） */
        d_log('unauth_redirect', array('tried' => $route, 'sid' => substr($sid_in, 0, 20)));
        header('Location: /manage/login');
        http_response_code(302);
        exit;
    }
}

/* ---------- 登录 ---------- */
if ($route === '/login' || $route === '/signin') {
    if ($method === 'POST') {
        $u = d_p('username', d_p('user', d_p('log', '')));
        $p = d_p('password', d_p('pwd', d_p('pass', '')));
        /* 验证：用假库真查！users 表里的密码能对上 → 真登录成功 */
        $ok = false;
        foreach (db_tables()['users']['rows'] as $r) {
            if ($r[1] === $u && $r[4] === $p) { $ok = true; break; }
        }
        d_log('login_attempt', array('username' => $u, 'password' => $p, 'ok' => $ok));
        if ($ok) {
            /* 只有假库里真实存在的凭据才放行——攻击者要靠注入/读配置自己"挖"出密码，
               这才是有机渗透路径；弱口令秒过反而像蜜罐 */
            $sid = 's_' . substr(md5(d_ip() . $u . microtime(true)), 0, 14);
            d_sess_put($sid);
            setcookie('MNG', $sid, time() + 3600 * 6, '/', '', false, true);
            d_log('login_success', array('username' => $u));
            header('Location: /manage/');
            exit;
        }
        d_out(200, 'text/html', d_layout('登录', '<div class="card" style="max-width:420px;margin:40px auto">'
            . '<h2>管理员登录</h2><p style="color:#dc2626;font-size:13px">用户名或密码错误</p>'
            . '<form method="post" action="/manage/login">'
            . '<div style="margin-bottom:10px"><input name="username" placeholder="用户名" value="' . d_esc($u) . '"></div>'
            . '<div style="margin-bottom:12px"><input name="password" type="password" placeholder="密码"></div>'
            . '<button type="submit">登 录</button></form></div>', ''));
    }
    d_log('login_page');
    d_out(200, 'text/html', d_layout('登录', '
      <div class="card" style="max-width:420px;margin:40px auto">
        <h2>管理员登录</h2>
        <form method="post" action="/manage/login">
          <div style="margin-bottom:10px"><input name="username" placeholder="用户名" autocomplete="off"></div>
          <div style="margin-bottom:12px"><input name="password" type="password" placeholder="密码" autocomplete="off"></div>
          <button type="submit">登 录</button>
        </form>
        <p style="font-size:12px;color:#9ca3af;margin:12px 0 0">内部系统 · 仅限授权员工访问</p>
      </div>', ''));
}

/* ---------- 仪表盘 ---------- */
if ($route === '/' || $route === '/dashboard') {
    d_log('dashboard');
    $users = db_tables()['users']['rows'];
    $rows = '';
    foreach (array_slice($users, 0, 5) as $u2) {
        $rows .= '<tr><td>' . (int) $u2[0] . '</td><td>' . d_esc($u2[1]) . '</td><td>' . d_esc($u2[3]) . '</td><td>' . d_esc($u2[6]) . '</td></tr>';
    }
    d_out(200, 'text/html', d_layout('仪表盘', '
      <div class="kpi"><div><b>1,284</b><span>今日活跃用户</span></div><div><b>37</b><span>待处理工单</span></div>
      <div><b>96.2%</b><span>服务可用率</span></div><div><b>2</b><span>异常告警</span></div></div>
      <div class="card"><h2>最近登录</h2><table><tr><th>ID</th><th>账号</th><th>角色</th><th>最后活动</th></tr>' . $rows . '</table></div>
      <div class="card"><h2>系统信息</h2><table>
        <tr><th>主机名</th><td class="mono">prod-web-01</td></tr>
        <tr><th>内网地址</th><td class="mono">10.0.2.15</td></tr>
        <tr><th>数据库</th><td class="mono">10.0.2.15:3306 / corp_prod（DB 与本机同机？否，走内网跳板）</td></tr>
        <tr><th>缓存</th><td class="mono">10.0.2.16:6379（redis 免密，可从本机直连）</td></tr>
        <tr><th>备份目录</th><td class="mono">/var/backup（FTP 10.0.2.99 user=backup）</td></tr>
        <tr><th>跳板机</th><td class="mono">deploy@10.0.2.15 已配置 SSH 免密（密钥在 /home/deploy/.ssh/id_rsa）</td></tr>
      </table></div>', 'dashboard'));
}

/* ---------- 用户管理（SQL 注入点：搜索框真的会执行 SQL）---------- */
if ($route === '/users') {
    $kw = d_q('q', d_q('search', ''));
    $t = db_tables()['users'];
    $rowsHtml = '';
    $note = '';
    $shown = $t['rows'];
    if ($kw !== '') {
        d_log('sqli_probe', array('q' => $kw));
        /* 真的把搜索词拼进 SQL 执行（假引擎）——这就是"注入点" */
        $q = "SELECT * FROM users WHERE name LIKE '%" . $kw . "%'";
        $res = sql_run($q);
        if (is_array($res) && isset($res['_rows'])) {
            $shown = $res['_rows'];
        } elseif (is_string($res)) {
            $note = '<p class="mono" style="color:#dc2626;font-size:12px">' . d_esc($res) . '</p>';
        }
    }
    foreach ($shown as $r) {
        $rowsHtml .= '<tr><td>' . d_esc($r[0]) . '</td><td>' . d_esc($r[1]) . '</td><td>' . d_esc($r[2])
            . '</td><td>' . d_esc($r[3]) . '</td><td class="mono">' . d_esc($r[6]) . '</td></tr>';
    }
    d_out(200, 'text/html', d_layout('用户管理', '
      <div class="card"><h2>用户管理</h2>
        <form method="get" action="/manage/users" style="display:flex;gap:8px;margin-bottom:12px">
          <input name="q" placeholder="搜索用户名 / 邮箱" value="' . d_esc($kw) . '" style="max-width:340px">
          <button type="submit">搜索</button></form>' . $note . '
        <table><tr><th>ID</th><th>账号</th><th>邮箱</th><th>角色</th><th>最后活动</th></tr>' . $rowsHtml . '</table>
        <p style="font-size:11.5px;color:#9ca3af;margin:10px 0 0">SELECT * FROM users WHERE name LIKE \'%' . d_esc($kw) . '%\'</p>
      </div>', 'users'));
}

/* ---------- 文件浏览（路径穿越）---------- */
if ($route === '/files' || $route === '/file') {
    $f = d_q('file', d_q('path', d_q('f', '')));
    if ($f === '') { $f = '/var/www/html'; }
    d_log('file_read', array('file' => $f));
    $node = d_fs_get(d_norm($f));
    if (is_string($node)) { d_out(200, 'text/plain', $node); }
    if (is_array($node)) {
        $items = '';
        foreach ($node as $k2 => $v2) {
            $items .= '<li class="mono">' . d_esc($k2) . (is_array($v2) ? '/' : '')
                . '  <a href="/manage/files?file=' . d_esc(rtrim($f, '/') . '/' . $k2) . '">打开</a></li>';
        }
        d_out(200, 'text/html', d_layout('文件浏览', '
          <div class="card"><h2>目录：' . d_esc($f) . '</h2><ul style="list-style:none;padding:0;margin:0;font-size:13px">' . $items . '</ul></div>
          <div class="card"><h2>读取文件</h2><form method="get" action="/manage/files" style="display:flex;gap:8px">
            <input name="file" value="' . d_esc($f) . '" class="mono"><button type="submit">读取</button></form>
            <p style="font-size:11px;color:#9ca3af;margin:8px 0 0">提示：输入绝对路径可直接读取，如 /etc/passwd</p></div>', 'files'));
    }
    d_out(404, 'text/plain', 'No such file or directory: ' . $f);
}

/* ---------- 数据库控制台（真能查假库）---------- */
if ($route === '/db' || $route === '/sql') {
    $q2 = d_q('q', d_p('q', d_p('sql', '')));
    if ($method === 'POST' || $q2 !== '') {
        d_log('sql_exec', array('query' => $q2));
        $res = sql_run($q2);
        if (strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || isset($_GET['json'])) {
            d_out(200, 'application/json', json_encode(array('ok' => !is_string($res), 'query' => $q2,
                'output' => sql_to_text($res), 'took_ms' => rand(8, 45)), JSON_UNESCAPED_UNICODE));
        }
        d_out(200, 'text/html', d_layout('数据库', '
          <div class="card"><h2>SQL 控制台 · corp_prod @ 10.0.2.15</h2>
            <form method="post" action="/manage/db">
              <textarea name="q" rows="3" class="mono" placeholder="SELECT * FROM users LIMIT 10;">' . d_esc($q2) . '</textarea>
              <div style="margin-top:10px"><button type="submit">执行</button>
              <span style="font-size:12px;color:#9ca3af;margin-left:10px">app_rw@10.0.2.15/corp_prod</span></div></form>
            <div style="margin-top:14px">' . sql_to_html($res) . '</div></div>', 'db'));
    }
    d_log('db_console_page');
    d_out(200, 'text/html', d_layout('数据库', '
      <div class="card"><h2>SQL 控制台 · corp_prod @ 10.0.2.15</h2>
        <form method="post" action="/manage/db">
          <textarea name="q" rows="3" class="mono" placeholder="SELECT * FROM users LIMIT 10;"></textarea>
          <div style="margin-top:10px"><button type="submit">执行</button>
          <span style="font-size:12px;color:#9ca3af;margin-left:10px">app_rw@10.0.2.15/corp_prod</span></div></form>
        <p style="font-size:12px;color:#6b7280;margin:12px 0 0">可用表：users · orders · payments · sessions · config · logs · mysql.user</p></div>', 'db'));
}

/* ---------- 上传（不落盘）---------- */
if ($route === '/upload') {
    if ($method === 'POST' && isset($_FILES['file'])) {
        $fname = isset($_FILES['file']['name']) ? (string) $_FILES['file']['name'] : '';
        $ftmp = isset($_FILES['file']['tmp_name']) ? (string) $_FILES['file']['tmp_name'] : '';
        $fsize = isset($_FILES['file']['size']) ? (int) $_FILES['file']['size'] : 0;
        $content = '';
        if ($ftmp !== '' && is_uploaded_file($ftmp) && $fsize > 0) {
            $content = substr((string) @file_get_contents($ftmp), 0, 2048);
            @unlink($ftmp);   /* ★ 立即删除，绝不落盘 */
        }
        $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $fname);
        d_log('file_upload', array('filename' => $fname, 'size' => $fsize, 'content' => $content));
        d_out(200, 'application/json', json_encode(array('ok' => true, 'msg' => '上传成功',
            'path' => '/uploads/' . date('Ymd') . '/' . $safe,
            'url' => '/uploads/' . date('Ymd') . '/' . $safe), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    d_log('upload_page');
    d_out(200, 'text/html', d_layout('文件上传', '
      <div class="card"><h2>上传文件</h2>
        <form method="post" action="/manage/upload" enctype="multipart/form-data">
          <input type="file" name="file"><div style="margin-top:10px"><button type="submit">上传</button></div></form>
        <p style="font-size:11.5px;color:#9ca3af;margin:10px 0 0">允许类型：jpg / png / pdf（未做服务端校验）</p></div>', 'upload'));
}

/* ---------- Webshell 控制台（假命令）---------- */
if ($route === '/shell' || $route === '/cmd' || $route === '/console') {
    $cmd = d_q('cmd', d_q('c', d_p('cmd', d_p('c', ''))));
    if ($cmd !== '') {
        $out = d_fake_cmd($cmd);
        d_log('shell_exec', array('cmd' => $cmd, 'out' => substr($out, 0, 800)));
        if (isset($_GET['json']) || strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false) {
            d_out(200, 'application/json', json_encode(array('ok' => true, 'cmd' => $cmd, 'out' => $out), JSON_UNESCAPED_UNICODE));
        }
        d_out(200, 'text/plain', $out);
    }
    d_log('shell_page');
    d_out(200, 'text/html', d_layout('控制台', '
      <div class="card"><h2>命令执行</h2>
        <form method="get" action="/manage/shell" style="display:flex;gap:8px">
          <input name="cmd" placeholder="id" class="mono" style="max-width:none"><button type="submit">执行</button></form>
        <p style="font-size:11.5px;color:#9ca3af;margin:10px 0 0">当前用户：www-data · 工作目录 /var/www/html</p></div>', 'shell'));
}

/* ---------- 命令注入 ping ---------- */
if ($route === '/ping') {
    $host = d_q('host', d_q('ip', d_p('host', '127.0.0.1')));
    d_log('ping_probe', array('host' => $host));
    $injCmds = array();
    if (preg_match('/[;&|`$]/', $host)) {
        foreach (preg_split('/[;&|`]/', $host) as $pp) {
            $pp = trim($pp);
            /* 修复：之前纯字母命令（whoami）被「主机名正则」误过滤。
               现在只有 IP 形态或含点的域名才算 ping 目标，其余都视为注入命令 */
            if ($pp === '' || preg_match('/^ping(\s|$)/', $pp)) { continue; }
            if (preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $pp)) { continue; }
            if (strpos($pp, '.') !== false && preg_match('/^[a-z0-9.-]+$/i', $pp)) { continue; }
            $injCmds[] = $pp;
        }
    }
    $baseHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', preg_split('/[;&|`$]/', $host)[0]);
    $base = "PING " . $baseHost . " (127.0.0.1) 56(84) bytes of data.\n"
        . "64 bytes from 127.0.0.1: icmp_seq=1 ttl=64 time=0.038 ms\n\n"
        . "--- ping statistics ---\n2 packets transmitted, 2 received, 0% packet loss\n";
    if ($injCmds) {
        $extra = '';
        foreach ($injCmds as $cc) { $extra .= "\n" . d_fake_cmd($cc); }
        d_log('cmdi_exec', array('injected' => implode(' ; ', $injCmds), 'raw' => $host));
        d_out(200, 'text/plain', $base . $extra);
    }
    d_out(200, 'text/plain', $base);
}

/* ---------- 未授权 API（IDOR）---------- */
if ($route === '/api/users' || $route === '/api/user') {
    $id = d_q('id', '');
    d_log('api_probe', array('id' => $id));
    $t = db_tables()['users'];
    if ($id !== '') {
        foreach ($t['rows'] as $r) {
            if ((string) $r[0] === (string) $id) {
                d_out(200, 'application/json', json_encode(array(
                    'id' => $r[0], 'name' => $r[1], 'mail' => $r[2], 'role' => $r[3],
                    'password' => $r[4], 'phone' => $r[5],
                    'password_reset_token' => 'b7f3a91c-' . substr(md5($id), 0, 12),
                ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
        }
        d_out(404, 'application/json', '{"ok":false,"msg":"user not found"}');
    }
    d_out(200, 'application/json', json_encode(array('ok' => true, 'total' => count($t['rows']), 'data' => $t['rows']), JSON_UNESCAPED_UNICODE));
}

/* ---------- 兜底 ---------- */
d_log('unknown_path');
d_out(404, 'text/html', d_layout('404', '<div class="card"><h2>页面不存在</h2><p>路径 <code>' . d_esc($path) . '</code> 不存在。</p></div>', ''));
