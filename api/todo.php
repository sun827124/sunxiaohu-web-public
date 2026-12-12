<?php
/**
 * 待办备忘录（2026-12-09，E5）
 *
 * 复用 mn_notes 表（title / body / tags / pinned / created_at），但**语义不同**：
 *   · 随手记是给访客看的（api/notes.php 的 GET 是公开的）
 *   · 待办是纯私人的，全部端点都要号主登录
 *
 * 为了不新增表，用 tags 字段承载状态：
 *   tags 里带 "todo:open" / "todo:done"，其余标签照常（逗号分隔）
 *   优先级用 pinned（1=置顶=重要）
 *
 * 端点（全部仅号主）：
 *   GET  a=list [done=0|1|all]  → {ok, list:[{id,title,body,done,pinned,tags,at}]}
 *   POST a=add  title=<标题> [body=] [pinned=1]
 *   POST a=done id=<id> [on=0|1]   → 勾掉 / 恢复
 *   POST a=edit id=<id> title= body= pinned=
 *   POST a=del  id=<id>
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用', 'need_login' => true), 403);
}

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    fstore_json(array('ok' => false, 'error' => '数据库连不上'), 500);
}
$mysqli->set_charset('utf8mb4');

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_REQUEST[$k])) { $act = (string) $_REQUEST[$k]; break; }
}
if ($act === '') { $act = 'list'; }

/** tags 里是否含某个标记 */
function td_has($tags, $mark) {
    foreach (explode(',', (string) $tags) as $t) {
        if (trim($t) === $mark) { return true; }
    }
    return false;
}
/** 增删某个标记，其余标签保持 */
function td_toggle($tags, $mark, $on) {
    $out = array();
    foreach (explode(',', (string) $tags) as $t) {
        $t = trim($t);
        if ($t === '' || $t === $mark || $t === 'todo:open' || $t === 'todo:done') { continue; }
        $out[] = $t;
    }
    $out[] = $on ? $mark : ($mark === 'todo:done' ? 'todo:open' : 'todo:open');
    return implode(',', $out);
}

/* ---------------- 列表 ---------------- */
if ($act === 'list') {
    $done = isset($_REQUEST['done']) ? (string) $_REQUEST['done'] : 'all';
    $rows = array();
    $res = @$mysqli->query("SELECT id, title, body, tags, pinned, created_at FROM mn_notes ORDER BY pinned DESC, id DESC LIMIT 500");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $isDone = td_has($r['tags'], 'todo:done');
            if ($done === '0' && $isDone) { continue; }
            if ($done === '1' && !$isDone) { continue; }
            $rows[] = array(
                'id' => (int) $r['id'],
                'title' => (string) $r['title'],
                'body' => (string) $r['body'],
                'tags' => (string) $r['tags'],
                'done' => $isDone ? 1 : 0,
                'pinned' => (int) $r['pinned'],
                'at' => (string) $r['created_at'],
            );
        }
    }
    $open = 0; $closed = 0;
    foreach ($rows as $x) { if ($x['done']) { $closed++; } else { $open++; } }
    fstore_json(array('ok' => true, 'list' => $rows, 'open' => $open, 'closed' => $closed,
        'total' => count($rows)));
}

/* ---------------- 新增 ---------------- */
if ($act === 'add') {
    $title = clean_text(isset($_REQUEST['title']) ? $_REQUEST['title'] : '', 120);
    if ($title === '') { fstore_json(array('ok' => false, 'error' => '标题不能为空'), 400); }
    $body = clean_text(isset($_REQUEST['body']) ? $_REQUEST['body'] : '', 2000);
    $pin = !empty($_REQUEST['pinned']) ? 1 : 0;
    $tags = 'todo:open';

    $stmt = $mysqli->prepare("INSERT INTO mn_notes (title, body, tags, pinned) VALUES (?,?,?,?)");
    if (!$stmt) { fstore_json(array('ok' => false, 'error' => '预处理失败（mn_notes 表可能不存在）'), 500); }
    $stmt->bind_param('sssi', $title, $body, $tags, $pin);
    if (!$stmt->execute()) { fstore_json(array('ok' => false, 'error' => '保存失败'), 500); }
    $id = $stmt->insert_id;
    $stmt->close();
    fstore_json(array('ok' => true, 'id' => (int) $id));
}

/* ---------------- 勾完成 / 恢复 ---------------- */
if ($act === 'done') {
    $id = (int) (isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
    if ($id <= 0) { fstore_json(array('ok' => false, 'error' => '缺少 id'), 400); }
    $on = (isset($_REQUEST['on']) && $_REQUEST['on'] === '0') ? false : true;
    $res = $mysqli->query("SELECT tags FROM mn_notes WHERE id=" . $id . " LIMIT 1");
    if (!$res || !$res->num_rows) { fstore_json(array('ok' => false, 'error' => '待办不存在'), 404); }
    $cur = (string) $res->fetch_row()[0];
    $newTags = td_toggle($cur, 'todo:done', $on);
    $stmt = $mysqli->prepare("UPDATE mn_notes SET tags=? WHERE id=?");
    $stmt->bind_param('si', $newTags, $id);
    $stmt->execute();
    $stmt->close();
    fstore_json(array('ok' => true, 'id' => $id, 'done' => $on ? 1 : 0));
}

/* ---------------- 编辑 ---------------- */
if ($act === 'edit') {
    $id = (int) (isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
    if ($id <= 0) { fstore_json(array('ok' => false, 'error' => '缺少 id'), 400); }
    $sets = array(); $types = ''; $vals = array();
    if (isset($_REQUEST['title'])) {
        $t = clean_text($_REQUEST['title'], 120);
        if ($t === '') { fstore_json(array('ok' => false, 'error' => '标题不能为空'), 400); }
        $sets[] = 'title=?'; $types .= 's'; $vals[] = $t;
    }
    if (isset($_REQUEST['body'])) {
        $sets[] = 'body=?'; $types .= 's'; $vals[] = clean_text($_REQUEST['body'], 2000);
    }
    if (isset($_REQUEST['pinned'])) {
        $sets[] = 'pinned=?'; $types .= 'i'; $vals[] = !empty($_REQUEST['pinned']) ? 1 : 0;
    }
    if (!$sets) { fstore_json(array('ok' => false, 'error' => '没有要改的字段'), 400); }
    $sql = "UPDATE mn_notes SET " . implode(',', $sets) . " WHERE id=?";
    $types .= 'i'; $vals[] = $id;
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) { fstore_json(array('ok' => false, 'error' => '预处理失败'), 500); }
    $stmt->bind_param($types, ...$vals);
    $stmt->execute();
    $stmt->close();
    fstore_json(array('ok' => true, 'id' => $id));
}

/* ---------------- 删除 ---------------- */
if ($act === 'del') {
    $id = (int) (isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
    if ($id <= 0) { fstore_json(array('ok' => false, 'error' => '缺少 id'), 400); }
    $stmt = $mysqli->prepare("DELETE FROM mn_notes WHERE id=?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    fstore_json(array('ok' => true, 'id' => $id));
}

fstore_json(array('ok' => false, 'error' => 'a 必须是 list/add/done/edit/del'), 400);
