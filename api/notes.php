<?php
/**
 * 随手记 API（关于页「现在」区块）—— 2026-10-22
 *
 * GET    /api/notes.php?limit=6   - 公开读最新几条 {ok, list:[{id,text,at}]}
 * POST   /api/notes.php           - 新增一条 {text}（管理员）
 * DELETE /api/notes.php?id=N      - 删除一条（管理员，secret 或登录 Cookie）
 *
 * 设计取舍：
 *   · 只读接口 **公开**：关于页要能直接渲染，不能要求带密钥。
 *   · 写接口只给后台用，secret 或 mn_admin Cookie 二者其一即可。
 *   · 表还没建（线上刚部署、后台没被打开过）时返回空列表而不是 500 ——
 *     关于页少一块而已，不该整页报错。
 */
require __DIR__ . '/bootstrap.php';

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    json_out(array('ok' => false, 'list' => array()));
}
$mysqli->set_charset('utf8mb4');

$method = $_SERVER['REQUEST_METHOD'];

/* ---------------- 读：公开 ---------------- */
if ($method === 'GET') {
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 6;
    if ($limit < 1)  $limit = 6;
    if ($limit > 20) $limit = 20;

    $list = array();
    $res = @$mysqli->query("SELECT id, title, body, tags, pinned, created_at FROM mn_notes ORDER BY pinned DESC, id DESC LIMIT " . $limit);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $list[] = array(
                'id'   => (int)$row['id'],
                'text' => $row['body'],
                'title' => isset($row['title']) ? $row['title'] : '',
                'tags' => isset($row['tags']) ? $row['tags'] : '',
                'pinned' => isset($row['pinned']) ? (int) $row['pinned'] : 0,
                'at'   => date('m-d', strtotime($row['created_at'])),
            );
        }
    }
    json_out(array('ok' => true, 'list' => $list));
}

/* ---------------- 写：仅后台 ---------------- */
if (!is_admin() && !is_admin_cookie()) {
    json_err('需要管理员权限', 403);
}

if ($method === 'POST') {
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!$data) $data = $_POST;

    $body = isset($data['text']) ? clean_text($data['text'], 5000) : '';
    if ($body === '') json_err('内容不能为空');
    $ntitle = isset($data['title']) ? clean_text($data['title'], 120) : '';
    $ntags  = isset($data['tags']) ? clean_text($data['tags'], 120) : '';
    $npin   = !empty($data['pinned']) ? 1 : 0;

    $stmt = $mysqli->prepare("INSERT INTO mn_notes (title, body, tags, pinned) VALUES (?,?,?,?)");
    if (!$stmt) json_err('预处理失败（mn_notes 可能还没建表）', 500);
    $stmt->bind_param('sssi', $ntitle, $body, $ntags, $npin);
    if (!$stmt->execute()) json_err('保存失败', 500);
    $id = $stmt->insert_id;
    $stmt->close();

    json_out(array('ok' => true, 'id' => (int)$id));
}

if ($method === 'DELETE') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id <= 0) json_err('缺少 id');

    $stmt = $mysqli->prepare("DELETE FROM mn_notes WHERE id = ?");
    if (!$stmt) json_err('预处理失败', 500);
    $stmt->bind_param('i', $id);
    if (!$stmt->execute()) json_err('删除失败', 500);
    $stmt->close();

    json_out(array('ok' => true));
}

json_err('不支持的请求方法', 405);
