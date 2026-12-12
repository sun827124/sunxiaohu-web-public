<?php
/**
 * 留言板 API
 *
 * GET    /api/comment.php?limit=20&before=N   - 游标分页获取留言（隐藏的、置顶的都不返回）
 * GET    /api/comment.php?pinned=1&limit=3    - 只取置顶留言（前台渲染在列表最上方）
 * POST   /api/comment.php              - 提交留言 {nick, text}
 * POST   /api/comment.php  {action:'reply', id, reply}          - 回复（管理员）
 * POST   /api/comment.php  {action:'setflags', id, pinned?, hidden?} - 置顶/隐藏开关（管理员）
 * DELETE /api/comment.php?id=N&secret=  - 删除指定留言（仅管理员）
 *
 * 为什么置顶单独开一个接口：前台用 keyset（游标）分页，靠 `id` 严格递减翻页。
 * 若把 pinned 塞进同一条 ORDER BY，游标就不成立了（置顶项会被反复取到）。
 * 所以置顶单独查一次、渲染在顶部固定区，游标流里排除 pinned=1，两者互不干扰。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mn_mail.php'; /* CMT-MAIL */

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    json_out(array('ok' => false, 'list' => array(), 'note' => 'db not ready'));
}
$mysqli->set_charset('utf8mb4');

/* 行 → 接口返回结构（统一一处，避免两个分支格式不一致） */
function cmt_row($row) {
    return array(
        'id'       => (int)$row['id'],
        'nick'     => $row['nick'],
        'article_id' => isset($row['article_id']) ? (int) $row['article_id'] : 0,
        'text'     => $row['text'],
        'reply'    => $row['reply'],
        'reply_at' => $row['reply_at'],
        'likes'    => isset($row['likes']) ? (int)$row['likes'] : 0,
        'time'     => date('Y-m-d H:i', strtotime($row['created_at'])),
    );
}

/* 查询用的列清单，每个请求只算一次。
   likes 是 2026-10-22 新加的列，靠后台的幂等迁移 ALTER 出来；万一线上刚部署、
   后台还没被打开过（列还不存在），这里自动退回不带 likes 的写法 ——
   宁可点赞数读成 0，也不能让整个留言列表 500。 */
function cmt_cols($mysqli) {
    static $cols = null;
    if ($cols !== null) return $cols;
    $cols = 'id, nick, text, reply, reply_at, created_at, article_id';
    $res  = @$mysqli->query("SHOW COLUMNS FROM `mn_comments` LIKE 'likes'");
    if ($res && $res->num_rows > 0) $cols .= ', likes';
    return $cols;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'DELETE') {
    if (!is_admin()) json_err('需要管理员密钥', 403);
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) json_err('缺少 id');
    $stmt = $mysqli->prepare("DELETE FROM mn_comments WHERE id=?");
    if (!$stmt) json_err('预处理失败', 500);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    json_out(array('ok' => true, 'deleted' => $affected));
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!$data) $data = $_POST;

    /* 管理员回复：{action:'reply', id, reply}，需 secret 鉴权 */
    if (isset($data['action']) && $data['action'] === 'reply') {
        if (!is_admin()) json_err('需要管理员密钥', 403);
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        $reply = isset($data['reply']) ? clean_text($data['reply'], 500) : '';
        if ($id <= 0) json_err('缺少 id');
        if ($reply === '') json_err('回复内容不能为空');
        $stmt = $mysqli->prepare("UPDATE mn_comments SET reply=?, reply_at=NOW() WHERE id=?");
        if (!$stmt) json_err('预处理失败', 500);
        $stmt->bind_param('si', $reply, $id);
        if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
        $affected = $stmt->affected_rows;
        $stmt->close();

        /* CMT-MAIL: 回复后通知留了邮箱的访客（只通知一次） */
        if ($affected > 0) {
            $rs = $mysqli->prepare("SELECT nick, text, email, notified FROM mn_comments WHERE id=?");
            $rs->bind_param('i', $id); $rs->execute();
            $row = $rs->get_result()->fetch_assoc();
            $rs->close();
            if ($row && $row['email'] !== '' && !(int) $row['notified'] && mn_is_email($row['email'])) {
                $up = $mysqli->prepare("UPDATE mn_comments SET notified=1 WHERE id=?");
                $up->bind_param('i', $id); $up->execute(); $up->close();
                @mn_mail($row['email'], '你在我名片上的留言被回复了',
                         "你好「" . $row['nick'] . "」：\n\n"
                         . "你的留言：" . mb_substr($row['text'], 0, 200) . "\n\n"
                         . "号主回复：" . mb_substr($reply, 0, 400) . "\n\n"
                         . "再看看：https://sunxiaohu.top/message.html\n\n"
                         . "—— 这是一封自动通知邮件；不想再收到可以不理会，号主不会拿到你的其他信息。",
                         'sun@sunxiaohu.top', '我是一个社恐的人');
            }
        }
        json_out(array('ok' => true, 'updated' => $affected, 'reply' => $reply));
    }

    /* 管理员：置顶 / 隐藏 开关（传哪个改哪个；两个都传就一起改） */
    if (isset($data['action']) && $data['action'] === 'setflags') {
        if (!is_admin()) json_err('需要管理员密钥', 403);
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) json_err('缺少 id');

        $has_pin  = isset($data['pinned']);
        $has_hide = isset($data['hidden']);
        if (!$has_pin && !$has_hide) json_err('没有要修改的字段');
        $pv = $has_pin  ? (((int)$data['pinned']) ? 1 : 0) : 0;
        $hv = $has_hide ? (((int)$data['hidden']) ? 1 : 0) : 0;

        if ($has_pin && $has_hide) {
            $stmt = $mysqli->prepare("UPDATE mn_comments SET pinned=?, hidden=? WHERE id=?");
            if ($stmt) $stmt->bind_param('iii', $pv, $hv, $id);
        } elseif ($has_pin) {
            $stmt = $mysqli->prepare("UPDATE mn_comments SET pinned=? WHERE id=?");
            if ($stmt) $stmt->bind_param('ii', $pv, $id);
        } else {
            $stmt = $mysqli->prepare("UPDATE mn_comments SET hidden=? WHERE id=?");
            if ($stmt) $stmt->bind_param('ii', $hv, $id);
        }
        if (!$stmt) json_err('预处理失败', 500);
        if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
        $affected = $stmt->affected_rows;
        $stmt->close();
        json_out(array('ok' => true, 'updated' => $affected,
                       'pinned' => $has_pin ? $pv : null,
                       'hidden' => $has_hide ? $hv : null));
    }

    /* 点赞：{action:'like', id} —— 公开动作，不需要鉴权。
       用 `likes=likes+1` 让数据库自己算，避免「读了再加写回去」丢更新。
       前端用 localStorage 记住点过哪些，同一浏览器不会重复计数；
       换浏览器还能再点一次，这里不额外拦（就一个心情表达，不值得建表）。 */
    if (isset($data['action']) && $data['action'] === 'like') {
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) json_err('缺少 id');

        $stmt = $mysqli->prepare("UPDATE mn_comments SET likes = likes + 1 WHERE id = ? AND hidden = 0");
        if (!$stmt) json_err('预处理失败', 500);
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) json_err('点赞失败', 500);
        $hit = $stmt->affected_rows;
        $stmt->close();

        $likes = 0;
        $r = $mysqli->query("SELECT likes FROM mn_comments WHERE id = " . $id);
        if ($r) { $row = $r->fetch_assoc(); $likes = (int)$row['likes']; }
        json_out(array('ok' => true, 'likes' => $likes, 'counted' => $hit > 0));
    }

    $nick = isset($data['nick']) ? clean_text($data['nick'], 16) : '';
    $text = isset($data['text']) ? clean_text($data['text'], 500) : '';
    if ($nick === '') $nick = '匿名';
    if ($text === '') json_err('留言内容不能为空');
    if (mb_strlen($text, 'UTF-8') < 2) json_err('留言太短了');

    /* 简单频控：同 IP 1 分钟内最多 3 条 */
    $ip = client_ip();
    $stmt = $mysqli->prepare("SELECT COUNT(*) c FROM mn_comments WHERE ip=? AND created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
    if ($stmt) {
        $stmt->bind_param('s', $ip);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ((int)$row['c'] >= 3) json_err('留言太频繁，稍后再试', 429);
    }

    /* 简单关键词黑名单（防注入/广告） */
    $bad = array('<script', 'javascript:', 'onerror=', 'onload=', 'vbscript:', 'data:text/html');
    $lc = strtolower($text);
    foreach ($bad as $b) {
        if (strpos($lc, $b) !== false) json_err('留言包含不允许的内容');
    }

    /* CMT-MAIL: 访客可留邮箱，用于「被回复时通知」 */
    /* 反垃圾（2026-11-04）：隐藏字段被填 = 机器人；同 IP 10 分钟最多 5 条 */
    $hp_field = isset($data['website']) ? trim((string) $data['website']) : '';
    if ($hp_field !== '') {
        json_out(array('ok' => true, 'id' => 0, 'note' => 'ok'));   /* 静默丢弃，不给机器人反馈 */
    }
    $aid = isset($data['article_id']) ? (int) $data['article_id'] : 0;
    if ($aid < 0) { $aid = 0; }
    $__ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $__st = $mysqli->prepare("SELECT COUNT(*) FROM mn_comments WHERE ip=? AND created_at > NOW() - INTERVAL 10 MINUTE");
    if ($__st) {
        $__st->bind_param('s', $__ip); $__st->execute();
        $__st->bind_result($__rc); $__st->fetch(); $__st->close();
        if ((int) $__rc >= 5) { json_err('留言太频繁，请稍后再试', 429); }
    }
    $email = isset($data['email']) ? trim((string) $data['email']) : '';
    if ($email !== '' && (!mn_is_email($email) || strlen($email) > 120)) { $email = ''; }
    /* 楼中楼 + 订阅（2026-11-05） */
    $parent = isset($data['parent_id']) ? (int) $data['parent_id'] : 0;
    if ($parent < 0) { $parent = 0; }
    $sub = !empty($data['sub']) ? 1 : 0;
    $stmt = $mysqli->prepare("INSERT INTO mn_comments (nick, text, ip, ua, email, article_id, parent_id, sub) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    if (!$stmt) json_err('预处理失败', 500);
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 250, 'UTF-8') : '';
    $stmt->bind_param('sssssiii', $nick, $text, $ip, $ua, $email, $aid, $parent, $sub);
    if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
    $id = $stmt->insert_id;
    $stmt->close();

    /* 通知号主（失败不影响留言提交） */
    @mn_mail('<REDACTED-EMAIL>', '[新留言] ' . mb_substr($text, 0, 24),
             "访客「{$nick}」留下了新留言。\n\n"
             . "内容：" . mb_substr($text, 0, 400) . "\n"
             . "时间：" . date('Y-m-d H:i') . "\n"
             . ($email !== '' ? "对方邮箱：{$email}（回复后会自动通知 TA）\n" : "对方未留邮箱\n")
             . "\n处理：https://sunxiaohu.top/admin/\n"
             . "\n⚠ 没收到请检查「垃圾邮件 / 拦截邮件」。");

    /* 订阅通知：同一篇文章下留过邮箱且勾了订阅的人（最多 20 个，避免群发） */
    if ($aid > 0 && $email !== '') {
        try {
            $qs = $mysqli->prepare("SELECT DISTINCT email FROM mn_comments WHERE article_id=? AND sub=1 AND email<>'' AND email<>? AND hidden=0 LIMIT 20");
            if ($qs) {
                $qs->bind_param('is', $aid, $email);
                $qs->execute();
                $rs = $qs->get_result();
                $mails = array();
                while ($r = $rs->fetch_assoc()) { $mails[] = $r['email']; }
                $qs->close();
                /* 【2026-12-09】文章功能已下线（articles.html / article.html / api/articles.php 全删），
                   这里不再查 mn_articles（那张表还在库里当历史数据，但站内无入口）。
                   楼中楼通知改为指向留言板，避免拼出已经 404 的 article.html 链接。 */
                foreach ($mails as $to) {
                    if (!mn_is_email($to)) { continue; }
                    @mn_mail($to, '你参与的留言有新回复',
                             "你在留言板参与的那条有了新回复。\n\n"
                             . "「{$nick}」说：" . mb_substr($text, 0, 300) . "\n\n"
                             . "去看看：https://sunxiaohu.top/message.html\n\n"
                             . "—— 自动通知；不想再收到可以忽略。",
                             'sun@sunxiaohu.top', '我是一个社恐的人');
                }
            }
        } catch (Throwable $e) { /* 通知失败不影响留言 */ }
    }

    json_out(array(
        'ok' => true,
        'id'  => $id,
        'item' => array(
            'id' => $id,
            'nick' => $nick,
            'text' => $text,
            'article_id' => $aid,
            'parent_id' => $parent,
            'sub' => $sub,
            'time' => date('Y-m-d H:i'),
        ),
    ));
}

/* ---------- GET：置顶留言（独立通道） ----------
   ?pinned=1&limit=3
   置顶不进游标流，前台单独渲染在列表最上方，所以这里单独查一次。 */
if (isset($_GET['pinned']) && (int)$_GET['pinned'] === 1) {
    $plim = isset($_GET['limit']) ? (int)$_GET['limit'] : 3;
    if ($plim < 1) $plim = 3;
    if ($plim > 5) $plim = 5;
    $plist = array();
    $stmt = $mysqli->prepare("SELECT " . cmt_cols($mysqli) . " FROM mn_comments WHERE hidden=0 AND pinned=1 ORDER BY id DESC LIMIT ?");
    if ($stmt) {
        $stmt->bind_param('i', $plim);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res) { while ($row = $res->fetch_assoc()) $plist[] = cmt_row($row); }
        $stmt->close();
    }
    json_out(array('ok' => true, 'list' => $plist, 'count' => count($plist)));
}

/* ---------- GET：游标分页（keyset） ----------
   ?limit=20              取最新一页
   ?limit=20&before=N     取 id 比 N 小的一页（N = 上一页最后一条的 id）
   返回 { list, count, total, limit, before, has_more }
     before = 下一页游标（has_more 为 false 时无意义）

   为什么不用 offset：翻页期间若有人新留言，offset 会把整条时间线往后推，
   导致重复或漏掉某条。以「最后一条的 id」作游标则完全不受新增影响。
   上限 100 条，防止被一次性拖库。
   隐藏（hidden=1）与置顶（pinned=1）都不进入本流：前者不该被看到，
   后者由上面的独立通道渲染在顶部固定区。 */
$limit  = isset($_GET['limit'])  ? (int)$_GET['limit']  : 20;
$before = isset($_GET['before']) ? (int)$_GET['before'] : 0;
if ($limit  < 1)   $limit  = 20;
if ($limit  > 100) $limit  = 100;
if ($before < 0)   $before = 0;

$total = 0;
$r = $mysqli->query("SELECT COUNT(*) c FROM mn_comments WHERE hidden=0 AND pinned=0");
if ($r) { $row = $r->fetch_assoc(); $total = (int)$row['c']; }

/* 多取一条即可判断「还有没有下一页」，无需额外查询 */
$fetch = $limit + 1;
$rows  = array();
$stmt  = null;
if ($before > 0) {
    $stmt = $mysqli->prepare("SELECT " . cmt_cols($mysqli) . " FROM mn_comments WHERE hidden=0 AND pinned=0 AND id < ? ORDER BY id DESC LIMIT ?");
    if ($stmt) $stmt->bind_param('ii', $before, $fetch);
} else {
    $stmt = $mysqli->prepare("SELECT " . cmt_cols($mysqli) . " FROM mn_comments WHERE hidden=0 AND pinned=0 ORDER BY id DESC LIMIT ?");
    if ($stmt) $stmt->bind_param('i', $fetch);
}
if ($stmt) {
    $stmt->execute();
    $res = $stmt->get_result();
    if ($res) { while ($row = $res->fetch_assoc()) $rows[] = $row; }
    $stmt->close();
}
$has_more = count($rows) > $limit;
if ($has_more) array_pop($rows);

$list = array();
foreach ($rows as $row) {
    $list[] = cmt_row($row);
}
$next = empty($list) ? 0 : (int)$list[count($list) - 1]['id'];

json_out(array(
    'ok'       => true,
    'list'     => $list,
    'count'    => count($list),
    'total'    => $total,
    'limit'    => $limit,
    'before'   => $next,
    'has_more' => $has_more,
));
