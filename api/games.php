<?php
/**
 * 游戏好友入口 API
 * GET  /api/games.php                     - 读取游戏列表（公开，常玩的排前面）
 * POST /api/games.php  {action, ...}       - 增删改（仅管理员，需 secret）
 *   action=add     {name, icon, type, value, note}
 *   action=update  {id, name, icon, type, value, note}
 *   action=delete  {id}
 *   action=move    {id, dir:'up'|'down'}      - 与上/下一条整体互换位置（含「常玩」标记）
 *   action=feature {id, featured:0|1}         - 「常玩」标记
 *
 * type 取值：
 *   link - 通过链接添加（如光遇），点击跳转
 *   id   - 通过 ID/昵称添加（如王者/和平/三角洲），显示 ID 供复制
 */
require __DIR__ . '/bootstrap.php';

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    json_out(array('ok' => false, 'list' => array(), 'count' => 0));
}
$mysqli->set_charset('utf8mb4');

$ALLOWED_TYPES = array('link', 'id');

/* 按「实际展示顺序」取出全部条目（featured 优先，其次 sort，最后 id 兜底）。
   必须和下面 GET 分支的 ORDER BY 完全一致：顺序只要差一点，
   后台的「↑ / ↓」就会和它看到的列表对不上（跨「常玩」分组时会看起来没反应）。 */
function games_order($mysqli) {
    $rows = array();
    $res = $mysqli->query("SELECT id, featured FROM mn_games ORDER BY featured DESC, sort ASC, id ASC");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = array('id' => (int)$r['id'], 'featured' => (int)$r['featured']);
        }
    }
    return $rows;
}

/* 把 sort 重写为「当前顺序的序号」，featured 原样写回。
   为什么必须归一化：建表时 sort 默认全是 0，光交换两个 0 是没有任何效果的。
   归一化后每次移动都能稳定生效，且顺序天然连续。
   为什么连 featured 一起写：↑ / ↓ 的语义是「与相邻那条整体互换位置」，
   而 featured 也是决定位置的一部分；只换 sort 的话，跨分组移动会看起来没反应。 */
function games_resort($mysqli, $rows) {
    $stmt = $mysqli->prepare("UPDATE mn_games SET sort=?, featured=? WHERE id=?");
    if (!$stmt) return;
    foreach ($rows as $i => $r) {
        $gid = (int)$r['id'];
        $f   = (int)$r['featured'];
        $stmt->bind_param('iii', $i, $f, $gid);
        $stmt->execute();
    }
    $stmt->close();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_admin()) json_err('需要管理员密钥', 403);

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = $_POST;

    $action = isset($data['action']) ? $data['action'] : '';

    /* 删除 */
    if ($action === 'delete') {
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) json_err('缺少 id');
        $stmt = $mysqli->prepare("DELETE FROM mn_games WHERE id=?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $affected = $stmt->affected_rows;
        $stmt->close();
        games_resort($mysqli, games_order($mysqli));   /* 删完把序号补齐 */
        json_out(array('ok' => true, 'deleted' => $affected));
    }

    /* 与上 / 下一条整体互换位置（sort + featured 一起换，保证「挪到哪就是哪」） */
    if ($action === 'move') {
        $id  = isset($data['id']) ? (int)$data['id'] : 0;
        $dir = (isset($data['dir']) && $data['dir'] === 'up') ? 'up' : 'down';
        if ($id <= 0) json_err('缺少 id');

        $rows = games_order($mysqli);
        $i    = -1;
        foreach ($rows as $k => $r) { if ($r['id'] === $id) { $i = $k; break; } }
        if ($i < 0) json_err('未找到该游戏');

        $j = ($dir === 'up') ? $i - 1 : $i + 1;
        if ($j < 0 || $j >= count($rows)) {
            json_out(array('ok' => true, 'moved' => 0,
                           'note' => '已经在' . ($dir === 'up' ? '最前' : '最后') . '了'));
        }
        $tmp = $rows[$i]; $rows[$i] = $rows[$j]; $rows[$j] = $tmp;
        games_resort($mysqli, $rows);
        json_out(array('ok' => true, 'moved' => 1));
    }

    /* 「常玩」标记开关 */
    if ($action === 'feature') {
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) json_err('缺少 id');
        $fv = (isset($data['featured']) && (int)$data['featured']) ? 1 : 0;
        $stmt = $mysqli->prepare("UPDATE mn_games SET featured=? WHERE id=?");
        if (!$stmt) json_err('预处理失败', 500);
        $stmt->bind_param('ii', $fv, $id);
        if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
        $affected = $stmt->affected_rows;
        $stmt->close();
        json_out(array('ok' => true, 'updated' => $affected, 'featured' => $fv));
    }

    /* 新增 / 更新：解析字段 */
    $name  = isset($data['name'])  ? clean_text($data['name'], 32) : '';
    $icon  = isset($data['icon'])  ? trim((string)$data['icon']) : '🎮';
    $type  = isset($data['type'])  ? clean_text($data['type'], 8) : 'link';
    $value = isset($data['value']) ? trim((string)$data['value']) : '';
    $note  = isset($data['note'])  ? clean_text($data['note'], 100) : '';

    /* 图标：支持 emoji（短文本）/ 图片 URL / 本地上传路径（/uploads/xxx） */
    if (preg_match('#^\s*(javascript|data|vbscript|file):#i', $icon)) {
        json_err('非法图标');
    }
    if (mb_strlen($icon, 'UTF-8') > 255) json_err('图标过长（最多 255 字）');

    if ($name === '') json_err('游戏名称不能为空');
    if (!in_array($type, $ALLOWED_TYPES, true)) json_err('类型必须是 link 或 id');
    if ($value === '') json_err('链接 / ID 不能为空');
    if (mb_strlen($value, 'UTF-8') > 255) json_err('链接 / ID 过长（最多 255 字）');
    /* link 类型必须是合法链接 */
    if ($type === 'link' && !preg_match('#^https?://#i', $value)) {
        json_err('链接型游戏需以 http:// 或 https:// 开头');
    }

    if ($action === 'update') {
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) json_err('缺少 id');
        $stmt = $mysqli->prepare("UPDATE mn_games SET name=?, icon=?, type=?, value=?, note=? WHERE id=?");
        if (!$stmt) json_err('预处理失败', 500);
        $stmt->bind_param('sssssi', $name, $icon, $type, $value, $note, $id);
        if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
        $affected = $stmt->affected_rows;
        $stmt->close();
        if ($affected <= 0) json_err('未找到该游戏或内容未变化');
        json_out(array('ok' => true, 'updated' => $affected));
    }

    /* 默认新增：排到最后（sort = 当前最大值 + 1），不然新加的会插到最前面 */
    $next_sort = 0;
    $r = $mysqli->query("SELECT COALESCE(MAX(sort), -1) + 1 FROM mn_games");
    if ($r) { $row = $r->fetch_row(); $next_sort = (int)$row[0]; }

    $stmt = $mysqli->prepare("INSERT INTO mn_games (name, icon, type, value, note, sort, featured) VALUES (?, ?, ?, ?, ?, ?, 0)");
    if (!$stmt) json_err('预处理失败', 500);
    $stmt->bind_param('sssssi', $name, $icon, $type, $value, $note, $next_sort);
    if (!$stmt->execute()) json_err('保存失败：' . $stmt->error, 500);
    $id = $stmt->insert_id;
    $stmt->close();
    json_out(array('ok' => true, 'id' => $id));
}

/* GET：读取游戏列表（常玩的排前面，其次按 sort） */
$list = array();
$res = $mysqli->query("SELECT id, name, icon, type, value, note, featured FROM mn_games ORDER BY featured DESC, sort ASC, id ASC");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $list[] = array(
            'id'       => (int)$row['id'],
            'name'     => $row['name'],
            'icon'     => $row['icon'],
            'type'     => $row['type'],
            'value'    => $row['value'],
            'note'     => $row['note'],
            'featured' => (int)$row['featured'],
        );
    }
}
json_out(array('ok' => true, 'list' => $list, 'count' => count($list)));
