<?php
/**
 * 文章 API（v2，2026-11-05）
 *
 * GET  /api/articles.php                       列表（分页 + 排序 + 标签 + 草稿）
 *        ?page=1&limit=10&sort=new|old|views|likes&tag=xxx&drafts=1(管理员)
 * GET  /api/articles.php?slug=xxx              详情（含上下篇/相关/点赞/修订）
 * GET  /api/articles.php?tags=1                标签聚合
 * GET  /api/articles.php?archive=1             按月归档
 * GET  /api/articles.php?export=md             导出（管理员）
 * GET  /api/articles.php?revs=<id>             修订历史（管理员）
 * POST /api/articles.php  {action:'like', id}                点赞（公开）
 * POST /api/articles.php  {action:'save'|'del'|'bulk_del'|'restore'|'publish'}  （管理员）
 */
require __DIR__ . '/bootstrap.php';

$cfg = db_config();
$m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($m && !$m->connect_errno) { $m->set_charset('utf8mb4'); }
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

function art_excerpt($s, $n = 110) {
    $s = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $s)));
    return mb_substr($s, 0, $n);
}
/* 公开可见条件：已发布 且 到达发布时间 */
/* 表情计票 */
function art_reacts($m, $aid, $ip) {
    $out = array();
    $kinds = array('👍', '❤️', '😂', '🤔');
    $rs = $m->query("SELECT kind, COUNT(*) c FROM mn_article_react WHERE article_id=" . (int) $aid . " GROUP BY kind");
    $cnt = array();
    if ($rs) { while ($r = $rs->fetch_assoc()) { $cnt[$r['kind']] = (int) $r['c']; } }
    $mine = array();
    $q = $m->prepare("SELECT kind FROM mn_article_react WHERE article_id=? AND ip=?");
    $q->bind_param('is', $aid, $ip); $q->execute();
    $rr = $q->get_result();
    while ($r = $rr->fetch_assoc()) { $mine[] = $r['kind']; }
    $q->close();
    foreach ($kinds as $k) {
        $out[] = array('kind' => $k, 'count' => isset($cnt[$k]) ? $cnt[$k] : 0,
                       'mine' => in_array($k, $mine, true) ? 1 : 0);
    }
    return $out;
}

function art_visible_sql($alias = '') {
    $p = $alias ? $alias . '.' : '';
    return "({$p}status=1 AND ({$p}publish_at IS NULL OR {$p}publish_at <= NOW()))";
}

try {
    if ($method === 'GET') {

        /* ---- 修订历史 ---- */
        if (isset($_GET['revs'])) {
            if (!admin_authed()) { json_err('需要管理员权限', 403); }
            $aid = (int) $_GET['revs'];
            $st = $m->prepare("SELECT id, title, body, saved_at FROM mn_article_rev WHERE article_id=? ORDER BY saved_at DESC LIMIT 20");
            $st->bind_param('i', $aid); $st->execute();
            $rs = $st->get_result();
            $out = array();
            while ($r = $rs->fetch_assoc()) {
                $out[] = array('id' => (int) $r['id'], 'title' => $r['title'],
                               'body' => $r['body'], 'at' => $r['saved_at']);
            }
            $st->close();
            json_out(array('ok' => true, 'list' => $out));
        }

        /* ---- 标签聚合 ---- */
        if (isset($_GET['tags'])) {
            $rs = $m->query("SELECT tags FROM mn_articles WHERE " . art_visible_sql());
            $cnt = array();
            while ($r = $rs->fetch_assoc()) {
                foreach (preg_split('/[,，]/u', (string) $r['tags']) as $tg) {
                    $tg = trim($tg);
                    if ($tg !== '') { $cnt[$tg] = (isset($cnt[$tg]) ? $cnt[$tg] : 0) + 1; }
                }
            }
            arsort($cnt);
            $out = array();
            foreach ($cnt as $k => $v) { $out[] = array('tag' => $k, 'count' => $v); }
            json_out(array('ok' => true, 'tags' => $out));
        }

        /* ---- 归档 ---- */
        if (isset($_GET['archive'])) {
            $rs = $m->query("SELECT slug, title, DATE_FORMAT(created_at,'%Y-%m') ym FROM mn_articles WHERE "
                          . art_visible_sql() . " ORDER BY created_at DESC LIMIT 500");
            $groups = array();
            while ($r = $rs->fetch_assoc()) {
                $ym = $r['ym'];
                if (!isset($groups[$ym])) { $groups[$ym] = array('ym' => $ym, 'count' => 0, 'items' => array()); }
                $groups[$ym]['count']++;
                $groups[$ym]['items'][] = array('slug' => $r['slug'], 'title' => $r['title']);
            }
            json_out(array('ok' => true, 'groups' => array_values($groups)));
        }

        /* ---- 导出 Markdown ---- */
        if (isset($_GET['export'])) {
            if (!admin_authed()) { json_err('需要管理员权限', 403); }
            $rs = $m->query("SELECT title, body, tags, created_at FROM mn_articles ORDER BY created_at DESC");
            $md = "# sunxiaohu.top 文章导出\n\n";
            while ($r = $rs->fetch_assoc()) {
                $md .= "## " . $r['title'] . "\n\n";
                if ($r['tags'] !== '') { $md .= "> 标签：" . $r['tags'] . "\n> 时间：" . $r['created_at'] . "\n\n"; }
                $md .= $r['body'] . "\n\n---\n\n";
            }
            header('Content-Type: text/markdown; charset=utf-8');
            header('Content-Disposition: attachment; filename="articles.md"');
            header('Cache-Control: no-store');
            echo $md;
            exit;
        }

        /* ---- 详情 ---- */
        $slug = isset($_GET['slug']) ? trim((string) $_GET['slug']) : '';
        if ($slug !== '') {
            $isAdmin = admin_authed();
            $st = $m->prepare("SELECT id, slug, title, body, tags, views, likes, cover, status, publish_at, created_at, updated_at FROM mn_articles WHERE slug=? LIMIT 1");
            $st->bind_param('s', $slug); $st->execute();
            $row = $st->get_result()->fetch_assoc(); $st->close();
            if (!$row) { json_err('文章不存在', 404); }
            /* 预览令牌：admin/articles.php 生成的 ?pv=<exp>-<sig>，可分享给人看草稿 */
            $pvOK = false;
            if (isset($_GET['pv'])) {
                $pv = (string) $_GET['pv'];
                $parts = explode('-', $pv, 2);
                if (count($parts) === 2) {
                    $exp = (int) $parts[0];
                    $sig = $parts[1];
                    if ($exp > time() && hash_equals(md5($slug . '|' . $exp . '|' . ADMIN_SECRET), $sig)) {
                        $pvOK = true;
                    }
                }
            }
            $visible = ((int) $row['status'] === 1)
                && ($row['publish_at'] === null || strtotime($row['publish_at']) <= time());
            if (!$visible && !$isAdmin && !$pvOK) { json_err('文章不存在', 404); }

            if ($visible) { $m->query("UPDATE mn_articles SET views=views+1 WHERE id=" . (int) $row['id']); }

            /* 上下篇（双键，只看已发布） */
            $prev = $next = null;
            $cond = art_visible_sql();
            $q1 = $m->prepare("SELECT slug, title FROM mn_articles WHERE ($cond) AND (created_at < ? OR (created_at = ? AND id < ?)) ORDER BY created_at DESC, id DESC LIMIT 1");
            $q1->bind_param('ssi', $row['created_at'], $row['created_at'], $row['id']);
            $q1->execute(); $rp = $q1->get_result()->fetch_assoc(); $q1->close();
            if ($rp) { $prev = array('slug' => $rp['slug'], 'title' => $rp['title']); }
            $q2 = $m->prepare("SELECT slug, title FROM mn_articles WHERE ($cond) AND (created_at > ? OR (created_at = ? AND id > ?)) ORDER BY created_at ASC, id ASC LIMIT 1");
            $q2->bind_param('ssi', $row['created_at'], $row['created_at'], $row['id']);
            $q2->execute(); $rn = $q2->get_result()->fetch_assoc(); $q2->close();
            if ($rn) { $next = array('slug' => $rn['slug'], 'title' => $rn['title']); }

            /* 相关文章：按标签重合度 */
            $related = array();
            $tags = array_filter(array_map('trim', preg_split('/[,，]/u', (string) $row['tags'])));
            if ($tags) {
                $likeParts = array();
                foreach ($tags as $tg) { $likeParts[] = "tags LIKE '%" . $m->real_escape_string($tg) . "%'"; }
                $sqlR = "SELECT slug, title FROM mn_articles WHERE id<>" . (int) $row['id']
                      . " AND ($cond) AND (" . implode(' OR ', $likeParts) . ")"
                      . " ORDER BY created_at DESC LIMIT 4";
                $rsR = $m->query($sqlR);
                if ($rsR) {
                    while ($r = $rsR->fetch_assoc()) { $related[] = array('slug' => $r['slug'], 'title' => $r['title']); }
                }
            }

            /* 点赞状态 */
            $ipx = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
            $liked = 0;
            $q4 = $m->prepare("SELECT 1 FROM mn_article_likes WHERE article_id=? AND ip=? LIMIT 1");
            $q4->bind_param('is', $row['id'], $ipx); $q4->execute();
            if ($q4->get_result()->fetch_row()) { $liked = 1; }
            $q4->close();

            json_out(array('ok' => true, 'item' => array(
                'id' => (int) $row['id'], 'slug' => $row['slug'], 'title' => $row['title'],
                'body' => $row['body'], 'tags' => $row['tags'],
                'views' => (int) $row['views'] + ($visible ? 1 : 0),
                'likes' => (int) $row['likes'], 'liked' => $liked,
                'cover' => $row['cover'], 'status' => (int) $row['status'],
                'publish_at' => $row['publish_at'],
                'prev' => $prev, 'next' => $next, 'related' => $related,
                'reacts' => art_reacts($m, (int) $row['id'], $ipx),
                'at' => $row['created_at'], 'at2' => $row['updated_at'],
            )));
        }

        /* ---- 列表（分页 + 排序）---- */
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 10;
        if ($limit < 1) { $limit = 10; } elseif ($limit > 50) { $limit = 50; }
        $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        if ($page < 1) { $page = 1; }
        $offset = ($page - 1) * $limit;

        $sortMap = array('new' => 'created_at DESC', 'old' => 'created_at ASC',
                         'views' => 'views DESC', 'likes' => 'likes DESC');
        $sortKey = isset($_GET['sort']) ? (string) $_GET['sort'] : 'new';
        $orderBy = isset($sortMap[$sortKey]) ? $sortMap[$sortKey] : 'created_at DESC';

        $tag = isset($_GET['tag']) ? trim((string) $_GET['tag']) : '';
        $drafts = (isset($_GET['drafts']) && admin_authed()) ? true : false;

        $where = $drafts ? "1=1" : art_visible_sql();
        $params = '';
        $types = '';
        $bind = array();
        if ($tag !== '') {
            $where .= " AND tags LIKE ?";
            $params = '%' . $tag . '%';
            $types .= 's';
            $bind[] = $params;
        }
        if ($drafts && isset($_GET['only_drafts']) && (int) $_GET['only_drafts'] === 1) {
            $where .= " AND status=0";
        }

        /* 计数 */
        $cntSql = "SELECT COUNT(*) FROM mn_articles WHERE $where";
        if ($types) {
            $cs = $m->prepare($cntSql); $cs->bind_param($types, ...$bind); $cs->execute();
            $cs->bind_result($total); $cs->fetch(); $cs->close();
        } else {
            $total = (int) $m->query($cntSql)->fetch_row()[0];
        }

        $listSql = "SELECT id, slug, title, body, tags, views, likes, cover, status, publish_at, created_at"
                 . " FROM mn_articles WHERE $where ORDER BY pinned DESC, $orderBy LIMIT $limit OFFSET $offset";
        if ($types) {
            $ls = $m->prepare($listSql); $ls->bind_param($types, ...$bind); $ls->execute();
            $rs = $ls->get_result();
        } else {
            $rs = $m->query($listSql);
        }
        $out = array();
        while ($r = $rs->fetch_assoc()) {
            $out[] = array('id' => (int) $r['id'], 'slug' => $r['slug'], 'title' => $r['title'],
                           'excerpt' => art_excerpt($r['body']), 'tags' => $r['tags'],
                           'views' => (int) $r['views'], 'likes' => (int) $r['likes'],
                           'cover' => $r['cover'], 'status' => (int) $r['status'],
                           'publish_at' => $r['publish_at'], 'at' => $r['created_at']);
        }
        /* 列表可短缓存：20 秒，兼顾「发完就能看到」与少打库 */
        $etag = md5($total . '|' . $page . '|' . $limit . '|' . $sortKey . '|' . $tag);
        header('ETag: "' . $etag . '"');
        header('Cache-Control: public, max-age=20');
        /* PHP 端处理条件请求：FastCGI 响应 nginx 不会自动 304 */
        $inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH'], " \t\"") : '';
        if ($inm !== '' && $inm === $etag) {
            http_response_code(304);
            header('Content-Length: 0');
            exit;
        }
        json_out(array('ok' => true, 'list' => $out, 'total' => (int) $total,
                       'page' => $page, 'limit' => $limit,
                       'pages' => (int) max(1, ceil($total / $limit))), 200, 'public, max-age=20');
    }

    /* ================= POST ================= */
    $raw0 = file_get_contents('php://input');
    $d0 = json_decode($raw0, true);
    if (!is_array($d0)) { $d0 = $_POST; }
    $action = isset($d0['action']) ? (string) $d0['action'] : 'save';

    /* 点赞（公开） */
    if ($action === 'like') {
        $aid = isset($d0['id']) ? (int) $d0['id'] : 0;
        if ($aid <= 0) { json_err('参数错误'); }
        $ipx = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $st = $m->prepare("INSERT IGNORE INTO mn_article_likes (article_id, ip) VALUES (?,?)");
        $st->bind_param('is', $aid, $ipx); $st->execute();
        $added = $st->affected_rows; $st->close();
        if ($added > 0) { $m->query("UPDATE mn_articles SET likes=likes+1 WHERE id=" . $aid); }
        $q = $m->prepare("SELECT likes FROM mn_articles WHERE id=?");
        $q->bind_param('i', $aid); $q->execute(); $q->bind_result($lk); $q->fetch(); $q->close();
        json_out(array('ok' => true, 'likes' => (int) $lk, 'added' => (int) $added));
    }

    /* 表情（公开，同 IP 同一表情只算一次） */
    if ($action === 'react') {
        $aid = isset($d0['id']) ? (int) $d0['id'] : 0;
        $kind = isset($d0['kind']) ? (string) $d0['kind'] : '';
        $allow = array('👍', '❤️', '😂', '🤔');
        if ($aid <= 0 || !in_array($kind, $allow, true)) { json_err('参数错误'); }
        $ipx = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $st = $m->prepare("INSERT IGNORE INTO mn_article_react (article_id, kind, ip) VALUES (?,?,?)");
        $st->bind_param('iss', $aid, $kind, $ipx); $st->execute(); $st->close();
        json_out(array('ok' => true, 'reacts' => art_reacts($m, $aid, $ipx)));
    }

    /* 以下是管理员（支持 URL 参数、Cookie、JSON body 三种传法） */
    if (!admin_authed_body($d0)) { json_err('需要管理员权限', 403); }

    /* 批量删除 */
    if ($action === 'bulk_del') {
        $ids = isset($d0['ids']) && is_array($d0['ids']) ? $d0['ids'] : array();
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) { json_err('没有选中项'); }
        $in = implode(',', $ids);
        $m->query("DELETE FROM mn_articles WHERE id IN ($in)");
        json_out(array('ok' => true, 'deleted' => count($ids)));
    }

    /* 删除 */
    if ($action === 'del') {
        $id = isset($d0['id']) ? (int) $d0['id'] : 0;
        if ($id <= 0) { json_err('参数错误'); }
        $st = $m->prepare("DELETE FROM mn_articles WHERE id=?");
        $st->bind_param('i', $id); $st->execute(); $st->close();
        /* 级联清理关联数据，避免孤儿累积（号主：所有东西都要可删除） */
        foreach (array(
            "DELETE FROM mn_article_rev WHERE article_id=?",
            "DELETE FROM mn_article_likes WHERE article_id=?",
            "DELETE FROM mn_article_react WHERE article_id=?",
            "DELETE FROM mn_comments WHERE article_id=?") as $sql) {
            $cs = $m->prepare($sql);
            if ($cs) { $cs->bind_param('i', $id); $cs->execute(); $cs->close(); }
        }
        json_out(array('ok' => true, 'deleted' => $id));
    }

    /* 恢复修订 */
    if ($action === 'restore') {
        $rev = isset($d0['rev']) ? (int) $d0['rev'] : 0;
        if ($rev <= 0) { json_err('参数错误'); }
        $st = $m->prepare("SELECT article_id, title, body FROM mn_article_rev WHERE id=?");
        $st->bind_param('i', $rev); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) { json_err('修订不存在', 404); }
        $up = $m->prepare("UPDATE mn_articles SET title=?, body=?, updated_at=NOW() WHERE id=?");
        $up->bind_param('ssi', $r['title'], $r['body'], $r['article_id']);
        $up->execute(); $up->close();
        json_out(array('ok' => true, 'restored' => (int) $r['article_id']));
    }

    /* 生成预览链接（草稿也能看） */
    if ($action === 'preview') {
        $id = isset($d0['id']) ? (int) $d0['id'] : 0;
        if ($id <= 0) { json_err('参数错误'); }
        $st = $m->prepare("SELECT slug FROM mn_articles WHERE id=?");
        $st->bind_param('i', $id); $st->execute();
        $r = $st->get_result()->fetch_assoc(); $st->close();
        if (!$r) { json_err('文章不存在', 404); }
        $exp = time() + 7 * 86400;
        $sig = md5($r['slug'] . '|' . $exp . '|' . ADMIN_SECRET);
        json_out(array('ok' => true, 'url' => '/article.html?slug=' . rawurlencode($r['slug'])
                     . '&pv=' . $exp . '-' . $sig, 'exp' => $exp));
    }

    /* 快速发布/转草稿 */
    if ($action === 'publish') {
        $id = isset($d0['id']) ? (int) $d0['id'] : 0;
        $st2 = isset($d0['status']) ? (int) $d0['status'] : 1;
        if ($id <= 0) { json_err('参数错误'); }
        $up = $m->prepare("UPDATE mn_articles SET status=?, publish_at=NULL WHERE id=?");
        $up->bind_param('ii', $st2, $id); $up->execute(); $up->close();
        json_out(array('ok' => true, 'id' => $id, 'status' => $st2));
    }

    /* 保存 */
    $id = isset($d0['id']) ? (int) $d0['id'] : 0;
    $title = mb_substr(trim((string) ($d0['title'] ?? '')), 0, 200);
    $body = (string) ($d0['body'] ?? '');
    $tags = mb_substr(trim((string) ($d0['tags'] ?? '')), 0, 200);
    $pinned = !empty($d0['pinned']) ? 1 : 0;
    $cover = mb_substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($d0['cover'] ?? '')), 0, 40);
    $status = isset($d0['status']) ? ((int) $d0['status'] === 0 ? 0 : 1) : 1;
    $publishAt = trim((string) ($d0['publish_at'] ?? ''));
    if ($publishAt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $publishAt)) {
        $publishAt = '';
    }
    if ($publishAt !== '' && strlen($publishAt) === 10) { $publishAt .= ' 00:00:00'; }
    $slug = trim((string) ($d0['slug'] ?? ''));
    if ($title === '') { json_err('标题不能为空'); }
    if (trim($body) === '') { json_err('正文不能为空'); }
    if (mb_strlen($body) > 200000) { json_err('正文过长'); }
    if ($slug === '') {
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $title), '-'));
        if ($slug === '') { $slug = 'a' . time(); }
    }
    $slug = mb_substr(preg_replace('/[^a-zA-Z0-9\-_]/', '', $slug), 0, 120);
    if ($slug === '') { $slug = 'a' . time(); }
    $paSql = $publishAt === '' ? null : $publishAt;

    if ($id > 0) {
        /* 先存一份修订（旧内容） */
        $old = $m->prepare("SELECT title, body FROM mn_articles WHERE id=?");
        $old->bind_param('i', $id); $old->execute();
        $o = $old->get_result()->fetch_assoc(); $old->close();
        if ($o && (trim((string) $o['body']) !== trim($body) || (string) $o['title'] !== $title)) {
            $rv = $m->prepare("INSERT INTO mn_article_rev (article_id, title, body) VALUES (?,?,?)");
            $rv->bind_param('iss', $id, $o['title'], $o['body']);
            $rv->execute(); $rv->close();
            $m->query("DELETE FROM mn_article_rev WHERE article_id=" . $id
                    . " AND id NOT IN (SELECT id FROM (SELECT id FROM mn_article_rev WHERE article_id="
                    . $id . " ORDER BY saved_at DESC LIMIT 20) t)");
        }
        $st = $m->prepare("UPDATE mn_articles SET slug=?, title=?, body=?, tags=?, pinned=?, cover=?, status=?, publish_at=?, updated_at=NOW() WHERE id=?");
        $st->bind_param('ssssisisi', $slug, $title, $body, $tags, $pinned, $cover, $status, $paSql, $id);
        $st->execute(); $st->close();
        json_out(array('ok' => true, 'id' => $id, 'slug' => $slug));
    }

    $st = $m->prepare("SELECT id FROM mn_articles WHERE slug=? LIMIT 1");
    $st->bind_param('s', $slug); $st->execute();
    if ($st->get_result()->fetch_assoc()) { $slug .= '-' . substr(md5((string) microtime(true)), 0, 4); }
    $st->close();

    $st = $m->prepare("INSERT INTO mn_articles (slug, title, body, tags, pinned, cover, status, publish_at) VALUES (?,?,?,?,?,?,?,?)");
    $st->bind_param('ssssisis', $slug, $title, $body, $tags, $pinned, $cover, $status, $paSql);
    $st->execute();
    $newid = $st->insert_id;
    $st->close();
    json_out(array('ok' => true, 'id' => $newid, 'slug' => $slug));

} catch (Throwable $e) {
    json_err('服务器错误', 500);
}
