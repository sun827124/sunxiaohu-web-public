<?php
/**
 * 友链申请
 * POST /api/linkreq.php  {name, url, descr, email}   公开提交（同 IP 每 10 分钟最多 3 条）
 * GET  /api/linkreq.php?secret=...&list=1            管理员查看
 * POST /api/linkreq.php?secret=... {action:'approve'|'reject', id}  管理员审核
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mn_mail.php';

$cfg = db_config();
$m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($m && !$m->connect_errno) { $m->set_charset('utf8mb4'); }
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

function lr_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
}

try {
    /* ---- 管理员：查看 / 审核 ---- */
    if (admin_authed()) {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) { $data = $_POST; }
        $action = isset($data['action']) ? (string) $data['action'] : '';

        if ($action === 'approve' || $action === 'reject') {
            $id = isset($data['id']) ? (int) $data['id'] : 0;
            if ($id <= 0) { json_err('参数错误'); }
            $st = 'approve' === $action ? 1 : 2;
            $q = $m->prepare("UPDATE mn_link_req SET status=? WHERE id=?");
            $q->bind_param('ii', $st, $id); $q->execute(); $q->close();

            /* 通过时写入链接池（供 friend/links 页面展示） */
            if ($st === 1) {
                $g = $m->prepare("SELECT name, url FROM mn_link_req WHERE id=?");
                $g->bind_param('i', $id); $g->execute();
                $row = $g->get_result()->fetch_assoc(); $g->close();
                if ($row) {
                    $nm = mb_substr((string) $row['name'], 0, 32);
                    $u  = (string) $row['url'];
                    $q2 = $m->prepare("INSERT INTO mn_link_pool (game, url, used) VALUES (?,?,0)");
                    $q2->bind_param('ss', $nm, $u); $q2->execute(); $q2->close();
                }
            }
            json_out(array('ok' => true, 'id' => $id, 'status' => $st));
        }

        $rs = $m->query("SELECT id, name, url, descr, email, status, ip, created_at FROM mn_link_req ORDER BY status ASC, id DESC LIMIT 200");
        $out = array();
        while ($r = $rs->fetch_assoc()) {
            $out[] = array('id' => (int) $r['id'], 'name' => $r['name'], 'url' => $r['url'],
                           'descr' => $r['descr'], 'email' => $r['email'],
                           'status' => (int) $r['status'], 'ip' => $r['ip'], 'at' => $r['created_at']);
        }
        json_out(array('ok' => true, 'list' => $out));
    }

    /* ---- 公开提交 ---- */
    if ($method !== 'POST') { json_err('不支持的请求方法', 405); }
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) { $data = $_POST; }

    $name = clean_text(isset($data['name']) ? $data['name'] : '', 80);
    $url  = trim((string) (isset($data['url']) ? $data['url'] : ''));
    $descr = clean_text(isset($data['descr']) ? $data['descr'] : '', 200);
    $email = trim((string) (isset($data['email']) ? $data['email'] : ''));
    if ($name === '') { json_err('名称不能为空'); }
    /* 用 parse_url 校验，避免正则定界符与字符类里的 # 冲突 */
    $u = @parse_url($url);
    if (!is_array($u) || empty($u['scheme']) || empty($u['host'])
        || !in_array(strtolower((string) $u['scheme']), array('http', 'https'), true)
        || strlen($url) > 250
        || !preg_match('/^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', (string) $u['host'])) {
        json_err('网址格式不正确（需 http/https 且为域名）');
    }
    if ($email !== '' && !mn_is_email($email)) { json_err('邮箱格式不正确'); }

    /* 限流：同 IP 10 分钟最多 3 条 */
    $ip = lr_ip();
    $cnt = 0;
    $q = $m->prepare("SELECT COUNT(*) FROM mn_link_req WHERE ip=? AND created_at > NOW() - INTERVAL 10 MINUTE");
    $q->bind_param('s', $ip); $q->execute();
    $q->bind_result($cnt); $q->fetch(); $q->close();
    if ($cnt >= 3) { json_err('提交太频繁，请稍后再试', 429); }

    $st = $m->prepare("INSERT INTO mn_link_req (name, url, descr, email, ip) VALUES (?,?,?,?,?)");
    $st->bind_param('sssss', $name, $url, $descr, $email, $ip);
    $st->execute();
    $id = $st->insert_id;
    $st->close();
    json_out(array('ok' => true, 'id' => (int) $id, 'msg' => '已提交，审核通过后会出现在链接页'));
} catch (Throwable $e) {
    json_err('服务器错误', 500);
}
