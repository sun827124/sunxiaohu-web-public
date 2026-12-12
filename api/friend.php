<?php
/**
 * 求加好友 + 一次性链接池 API（光遇等「链接只能用一次」的游戏）
 *
 * 公开：
 *   GET  /api/friend.php?game=光遇
 *        -> {ok, can_request, pool_left, need_email}
 *   POST /api/friend.php {action:'request', game, nickname, contact, msg}
 *        -> 提交加好友申请，成功后邮件通知号主（提醒去垃圾箱找）
 *   POST /api/friend.php {action:'claim', game}
 *        -> 领取一条未用链接（同 IP 同游戏只发一条，可重复查看自己那条）
 *
 * 管理（需 secret，同其它接口）：
 *   POST {action:'admin_list',   game?}          -> 申请列表
 *   POST {action:'admin_status', id, status}     -> 0待处理 1已加 2忽略
 *   POST {action:'admin_del',    id}             -> 删除申请
 *   POST {action:'admin_links',  game}           -> 该游戏链接池（含已用）
 *   POST {action:'admin_addlink', game, urls}    -> 批量入池（换行/逗号分隔）
 *   POST {action:'admin_dellink', id}            -> 删一条链接
 */
require __DIR__ . '/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'];
$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) { json_err('数据库不可用', 503); }
$mysqli->set_charset('utf8mb4');

/* 自动建表（与 install.php 同思路，避免额外部署步骤） */
$mysqli->query("CREATE TABLE IF NOT EXISTS mn_friend_req (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game VARCHAR(32) NOT NULL DEFAULT '',
  nickname VARCHAR(48) NOT NULL DEFAULT '',
  contact VARCHAR(64) NOT NULL DEFAULT '',
  msg VARCHAR(255) NOT NULL DEFAULT '',
  ip VARCHAR(45) NOT NULL DEFAULT '',
  status TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id), KEY idx_game (game, status), KEY idx_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$mysqli->query("CREATE TABLE IF NOT EXISTS mn_link_pool (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  game VARCHAR(32) NOT NULL DEFAULT '',
  url VARCHAR(255) NOT NULL DEFAULT '',
  used TINYINT(1) NOT NULL DEFAULT 0,
  claimed_ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  used_at DATETIME NULL,
  PRIMARY KEY (id), KEY idx_game_used (game, used)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/* ---------- 工具 ---------- */
function fr_clean($s, $max) { return clean_text((string)$s, $max); }

function fr_notify($subject, $body) {
    $to = '<REDACTED-EMAIL>';
    $from = 'admin@sunxiaohu.top';
    $hdr = "From: =?UTF-8?B?" . base64_encode('数字名片') . "?= <{$from}>\r\n"
         . "Reply-To: {$from}\r\n"
         . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n"
         . "Content-Type: text/plain; charset=UTF-8\r\n"
         . "Content-Transfer-Encoding: 8bit\r\n";
    @mail($to, '', $body, $hdr);
}

function fr_game_exists($mysqli, $game) {
    $st = $mysqli->prepare("SELECT id FROM mn_games WHERE name = ? LIMIT 1");
    $st->bind_param('s', $game);
    $st->execute();
    $st->bind_result($id);
    $found = $st->fetch() === true;
    $st->close();
    return $found;
}

/* ---------- GET：查询状态 ---------- */
if ($method === 'GET') {
    $game = fr_clean($_GET['game'] ?? '', 32);
    if ($game === '') { json_err('缺少 game'); }
    $ip = client_ip();

    $left = 0;
    $st = $mysqli->prepare("SELECT COUNT(*) FROM mn_link_pool WHERE game = ? AND used = 0");
    $st->bind_param('s', $game); $st->execute(); $st->bind_result($left); $st->fetch(); $st->close();

    $mine = null;
    /* TTL 回收：领取 30 分钟内的同 IP 重取返回原链接；超时视为放弃，链接不再绑定 */
    $st = $mysqli->prepare("SELECT url FROM mn_link_pool WHERE game = ? AND claimed_ip = ? AND used = 1 AND used_at > NOW() - INTERVAL 30 MINUTE ORDER BY used_at DESC LIMIT 1");
    $st->bind_param('ss', $game, $ip); $st->execute(); $st->bind_result($u);
    if ($st->fetch() === true) { $mine = $u; }
    $st->close();

    $recent = 0;
    $st = $mysqli->prepare("SELECT COUNT(*) FROM mn_friend_req WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $st->bind_param('s', $ip); $st->execute(); $st->bind_result($recent); $st->fetch(); $st->close();

    json_out(array(
        'ok' => true,
        'game' => $game,
        'pool_left' => (int) $left,
        'my_link' => $mine,
        'can_request' => $recent < 3,
        'need_email' => true,
    ));
}

if ($method !== 'POST') { json_err('不支持的请求方法', 405); }

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) { $data = $_POST; }
$action = isset($data['action']) ? (string) $data['action'] : '';

/* ---------- 提交申请 ---------- */
if ($action === 'request') {
    $game = fr_clean($data['game'] ?? '', 32);
    $nick = fr_clean($data['nickname'] ?? '', 48);
    $contact = fr_clean($data['contact'] ?? '', 64);
    $msg = fr_clean($data['msg'] ?? '', 255);
    if ($game === '' || $nick === '') { json_err('游戏和昵称不能为空'); }
    if (!fr_game_exists($mysqli, $game)) { json_err('游戏不存在'); }

    $ip = client_ip();
    $st = $mysqli->prepare("SELECT COUNT(*) FROM mn_friend_req WHERE ip = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $st->bind_param('s', $ip); $st->execute(); $st->bind_result($n); $st->fetch(); $st->close();
    if ($n >= 3) { json_err('提交太频繁，请稍后再试', 429); }

    $st = $mysqli->prepare("INSERT INTO mn_friend_req (game, nickname, contact, msg, ip) VALUES (?,?,?,?,?)");
    $st->bind_param('sssss', $game, $nick, $contact, $msg, $ip);
    if (!$st->execute()) { json_err('提交失败', 500); }
    $new_id = $mysqli->insert_id;
    $st->close();

    fr_notify("[加好友] {$game}：{$nick}",
        "有访客想加你好友。\n\n"
        . "游戏：{$game}\n"
        . "昵称：{$nick}\n"
        . ($contact !== '' ? "联系方式：{$contact}\n" : "")
        . ($msg !== '' ? "留言：{$msg}\n" : "")
        . "时间：" . date('Y-m-d H:i') . "\n"
        . "编号：#{$new_id}\n\n"
        . "处理：https://sunxiaohu.top/admin/index.php\n"
        . "⚠ 没收到？请检查「垃圾邮件 / 拦截邮件」，并把 sunxiaohu.top 加入白名单。");

    json_out(array('ok' => true, 'id' => $new_id, 'msg' => '已送达，等号主加你'));
}

/* ---------- 领取一次性链接 ---------- */
if ($action === 'claim') {
    $game = fr_clean($data['game'] ?? '', 32);
    if ($game === '') { json_err('缺少 game'); }
    $ip = client_ip();

    /* TTL 回收：领取 30 分钟内的同 IP 重取返回原链接；超时视为放弃，链接不再绑定 */
    $st = $mysqli->prepare("SELECT url FROM mn_link_pool WHERE game = ? AND claimed_ip = ? AND used = 1 AND used_at > NOW() - INTERVAL 30 MINUTE ORDER BY used_at DESC LIMIT 1");
    $st->bind_param('ss', $game, $ip); $st->execute(); $st->bind_result($u);
    $got = null;
    if ($st->fetch() === true) { $got = $u; }
    $st->close();
    if ($got !== null) { json_out(array('ok' => true, 'url' => $got, 'again' => true)); }

    $mysqli->begin_transaction();
    $lid = null;
    $st = $mysqli->prepare("SELECT id FROM mn_link_pool WHERE game = ? AND used = 0 ORDER BY id ASC LIMIT 1 FOR UPDATE");
    $st->bind_param('s', $game); $st->execute(); $st->bind_result($lid);
    $found = $st->fetch() === true;
    $st->close();
    if (!$found) { $mysqli->rollback(); json_err('链接已领完，请留言申请', 409); }

    $st = $mysqli->prepare("UPDATE mn_link_pool SET used = 1, claimed_ip = ?, used_at = NOW() WHERE id = ?");
    $st->bind_param('si', $ip, $lid);
    if (!$st->execute()) { $mysqli->rollback(); json_err('领取失败', 500); }
    $st->close();

    $st = $mysqli->prepare("SELECT url FROM mn_link_pool WHERE id = ?");
    $st->bind_param('i', $lid); $st->execute(); $st->bind_result($url); $st->fetch(); $st->close();
    $mysqli->commit();

    fr_notify("[加好友] {$game} 有人领取了邀请链接",
        "访客已领取一条一次性邀请链接。\n\n游戏：{$game}\n时间：" . date('Y-m-d H:i') . "\n\n"
        . "⚠ 没收到？请检查「垃圾邮件 / 拦截邮件」。");

    json_out(array('ok' => true, 'url' => $url, 'again' => false));
}

/* ================= 以下均为管理员操作 ================= */
/* 兼容三种凭证：后台 Cookie、?secret、JSON body 里的 secret */
if (!admin_authed()) {
    $s = isset($data['secret']) ? (string) $data['secret'] : '';
    if ($s === '' || !hash_equals(ADMIN_SECRET, $s)) { json_err('需要管理员登录', 403); }
}

if ($action === 'admin_list') {
    $game = fr_clean($data['game'] ?? '', 32);
    $where = $game !== '' ? "WHERE r.game = ?" : "";
    $sql = "SELECT r.id, r.game, r.nickname, r.contact, r.msg, r.status, r.created_at,
                   (SELECT COUNT(*) FROM mn_friend_req r2 WHERE r2.game = r.game AND r2.status = 0) AS pending
            FROM mn_friend_req r {$where} ORDER BY r.status ASC, r.id DESC LIMIT 200";
    $res = $game !== '' ? null : $mysqli->query($sql);
    if ($game !== '') {
        $st = $mysqli->prepare($sql);
        $st->bind_param('s', $game); $st->execute(); $res = $st->get_result();
    }
    $list = $res ? $res->fetch_all(MYSQLI_ASSOC) : array();
    json_out(array('ok' => true, 'list' => $list, 'count' => count($list)));
}

if ($action === 'admin_status') {
    $id = (int) ($data['id'] ?? 0);
    $status = (int) ($data['status'] ?? -1);
    if ($id <= 0 || $status < 0 || $status > 2) { json_err('参数错误'); }
    $st = $mysqli->prepare("UPDATE mn_friend_req SET status = ? WHERE id = ?");
    $st->bind_param('ii', $status, $id);
    if (!$st->execute()) { json_err('保存失败', 500); }
    json_out(array('ok' => true));
}

if ($action === 'admin_del') {
    $id = (int) ($data['id'] ?? 0);
    if ($id <= 0) { json_err('缺少 id'); }
    $st = $mysqli->prepare("DELETE FROM mn_friend_req WHERE id = ?");
    $st->bind_param('i', $id);
    if (!$st->execute()) { json_err('删除失败', 500); }
    json_out(array('ok' => true));
}

if ($action === 'admin_links') {
    $game = fr_clean($data['game'] ?? '', 32);
    if ($game === '') { json_err('缺少 game'); }
    $st = $mysqli->prepare("SELECT id, url, used, claimed_ip, used_at FROM mn_link_pool WHERE game = ? ORDER BY used ASC, id DESC LIMIT 500");
    $st->bind_param('s', $game); $st->execute();
    $res = $st->get_result();
    $list = $res ? $res->fetch_all(MYSQLI_ASSOC) : array();
    $st->close();
    json_out(array('ok' => true, 'list' => $list, 'left' => count(array_filter($list, function ($x) { return !$x['used']; }))));
}

if ($action === 'admin_addlink') {
    $game = fr_clean($data['game'] ?? '', 32);
    $urls = isset($data['urls']) ? (string) $data['urls'] : '';
    if ($game === '' || trim($urls) === '') { json_err('缺少 game 或 urls'); }
    $parts = preg_split('/[\r\n,;]+/u', $urls);
    $added = 0; $skipped = 0;
    $chk = $mysqli->prepare("SELECT id FROM mn_link_pool WHERE game = ? AND url = ? LIMIT 1"); /* DUPCHK */
    $st = $mysqli->prepare("INSERT INTO mn_link_pool (game, url) VALUES (?,?)");
    foreach ($parts as $u) {
        $u = trim($u);
        if ($u === '' || strlen($u) > 250) { continue; }
        if (!preg_match('#^https?://#i', $u)) { continue; }
        $chk->bind_param('ss', $game, $u);
        $chk->execute();
        $chk->store_result();
        if ($chk->num_rows > 0) { $skipped++; $chk->free_result(); continue; }
        $chk->free_result();
        $st->bind_param('ss', $game, $u);
        if ($st->execute()) { $added++; }
    }
    $st->close();
    $chk->close();
    json_out(array('ok' => true, 'added' => $added, 'skipped_duplicate' => $skipped));
}

if ($action === 'admin_dellink') {
    $id = (int) ($data['id'] ?? 0);
    if ($id <= 0) { json_err('缺少 id'); }
    $st = $mysqli->prepare("DELETE FROM mn_link_pool WHERE id = ?");
    $st->bind_param('i', $id);
    if (!$st->execute()) { json_err('删除失败', 500); }
    json_out(array('ok' => true));
}

json_err('未知 action');
