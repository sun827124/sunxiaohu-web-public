<?php
/**
 * 站点配置 API
 *
 * GET  /api/settings.php               - 读取公开配置（无需鉴权）
 * POST /api/settings.php {name, value}          - 更新单项（仅管理员）
 * POST /api/settings.php {items:{k:v, ...}}     - 批量更新（仅管理员，后台「前台内容」表单用）
 *
 * 用途：把「名字 / 地区 / 签名 / 关于我 / 个性墙 / 微信 / QQ」这些原本写死在
 *       HTML 里的文案搬到数据库，改一句话不用再改代码重新部署。
 *
 * 安全约定（两道白名单，缺一不可）：
 *   $SPEC 的键 = 允许写入的键；未列出的键一律拒写。
 *   GET 只输出 $SPEC 里标了 pub=true 的键，其余（历史遗留 ai_*、
 *   owner_ips 站主 IP 名单、login_fail_* 登录限流计数）绝不外泄。
 *
 * 注意：mn_settings.name 是 VARCHAR(32)，键名必须 ≤32 字符。
 */
require __DIR__ . '/bootstrap.php';

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    json_out(array('ok' => false, 'sky_link' => ''));
}
$mysqli->set_charset('utf8mb4');

/* 配置项规格表：能写什么、能公开读什么、多长、什么类型
 *   url  —— 非空时必须 http(s):// 开头
 *   digits —— 非空时必须纯数字
 *   csv  —— 逗号分隔的短标签，逐项裁剪 */
$SPEC = array(
    'card_name'      => array('len' => 32,  'type' => 'text',   'pub' => true),
    'card_region'    => array('len' => 32,  'type' => 'text',   'pub' => true),
    'card_signature' => array('len' => 60,  'type' => 'text',   'pub' => true),
    'wx_id'          => array('len' => 64,  'type' => 'text',   'pub' => true),
    'wx_name'        => array('len' => 64,  'type' => 'text',   'pub' => true),
    'qq_number'      => array('len' => 20,  'type' => 'digits', 'pub' => true),
    'qq_nick'        => array('len' => 32,  'type' => 'text',   'pub' => true),
    'qq_share'       => array('len' => 300, 'type' => 'url',    'pub' => true),
    'about_text'     => array('len' => 300, 'type' => 'text',   'pub' => true),
    'about_tags'     => array('len' => 200, 'type' => 'csv',    'pub' => true),
    'wall_quote'     => array('len' => 120, 'type' => 'text',   'pub' => true),
    'wall_tags'      => array('len' => 300, 'type' => 'csv',    'pub' => true),
);
/* 注意：这里没有 sky_link —— 它是第一版「光遇好友入口」留下的字段，
   那个入口早就被 mn_games 表取代了，前台已无任何调用方。
   GET 里仍会回一个空的 sky_link（见文件末尾），只是不再让后台编辑它，
   免得后台表单里挂着一个改了也没反应的输入框。 */

/* 裁剪：去控制字符 + 截断（与 db.php 的 clean_text 同源逻辑，但这里是纯文本不是 HTML） */
function cfg_clean($s, $max) {
    $s = (string)$s;
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s);
    $s = trim($s);
    if (mb_strlen($s, 'UTF-8') > $max) $s = mb_substr($s, 0, $max, 'UTF-8');
    return $s;
}

/* 校验 + 归一化；不合法时返回 null（调用方决定是报错还是跳过） */
function cfg_normalize($key, $value) {
    global $SPEC;
    if (!isset($SPEC[$key])) return null;
    $spec = $SPEC[$key];
    $v = cfg_clean($value, $spec['len']);
    if ($v === '') return '';                       /* 空值一律允许：表示「用页面默认」 */
    if ($spec['type'] === 'url') {
        if (!preg_match('#^https?://#i', $v)) return null;
    } elseif ($spec['type'] === 'digits') {
        if (!preg_match('/^[0-9]{4,20}$/', $v)) return null;
    } elseif ($spec['type'] === 'csv') {
        /* 逗号 / 中文逗号 / 换行都能分，逐项裁剪，最多 20 项 */
        $parts = preg_split('/[,，\n\r]+/u', $v);
        $out = array();
        foreach ($parts as $p) {
            $p = cfg_clean($p, 20);
            if ($p !== '' && !in_array($p, $out, true)) $out[] = $p;
            if (count($out) >= 20) break;
        }
        $v = implode(',', $out);
    }
    return $v;
}

function cfg_save($mysqli, $key, $value) {
    $stmt = $mysqli->prepare("INSERT INTO mn_settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value=VALUES(value)");
    if (!$stmt) return false;
    $stmt->bind_param('ss', $key, $value);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_admin()) json_err('需要管理员密钥', 403);

    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) $data = $_POST;

    /* 批量模式：{items:{key:value, ...}} */
    if (isset($data['items']) && is_array($data['items'])) {
        $saved = array();
        $bad   = array();
        foreach ($data['items'] as $k => $v) {
            if (!isset($SPEC[$k])) { $bad[] = (string)$k; continue; }
            $nv = cfg_normalize($k, $v);
            if ($nv === null) { $bad[] = (string)$k; continue; }
            if (cfg_save($mysqli, $k, $nv)) $saved[$k] = $nv;
        }
        json_out(array('ok' => empty($bad), 'saved' => $saved,
                       'bad' => $bad,
                       'error' => empty($bad) ? '' : ('这些项没通过校验（链接要 http 开头 / QQ 号要纯数字）：' . implode('、', $bad))));
    }

    /* 单项模式（兼容旧调用） */
    $name  = isset($data['name']) ? clean_text($data['name'], 32) : '';
    $value = isset($data['value']) ? trim((string)$data['value']) : '';
    if ($name === '') json_err('缺少 name');
    if (!isset($SPEC[$name])) json_err('不允许的配置项');
    $nv = cfg_normalize($name, $value);
    if ($nv === null) json_err('格式不正确（链接需以 http:// 或 https:// 开头；QQ 号需纯数字）');
    if (!cfg_save($mysqli, $name, $nv)) json_err('保存失败', 500);
    json_out(array('ok' => true, 'name' => $name, 'value' => $nv));
}

/* ---------- GET：只返回公开白名单 ---------- */
$out = array('ok' => true);
foreach ($SPEC as $k => $spec) {
    if (!empty($spec['pub'])) $out[$k] = '';
}
$out['sky_link'] = '';       /* 老字段，保证既有调用方一定能拿到 */

$res = $mysqli->query("SELECT name, value FROM mn_settings");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        $n = $row['name'];
        if (!isset($SPEC[$n]) || empty($SPEC[$n]['pub'])) continue;
        $out[$n] = $row['value'];
    }
}
json_out($out);
