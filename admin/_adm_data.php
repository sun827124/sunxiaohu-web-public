<?php
/**
 * 后台主页 · 动作与数据层（_adm_data.php）
 *
 * 重构（2026-11-01）：原 admin/index.php 是 84KB 巨石（逻辑+模板全挷在一起），
 * 现拆为：
 *   · _adm_data.php  ← 参数解析、动作处理、查询、小工具函数（本文件）
 *   · index.php       ← 入口：require 本文件 → 模板（原样不动）
 *
 * 拆分前已验证的约束：
 *   · require 共享作用域，$mysqli/$rows/$cfg 等自然传给模板
 *   · 本层不产生 HTML 输出（doctype 之前 0 个非 PHP 字符）
 *   · 模板层内部变量 $fk/$ck/$g 等保留在模板
 */
/**
 * 数字名片 · 管理后台
 * 入口：前台底部「管理」→ 输入密码（api/admin_login.php）
 * 兼容：也可直接用 admin/index.php?secret=<管理密码> 访问
 *
 * 板块：
 *   📊 概览卡片    总量 / 今日 / 留言（含待回复）
 *   🎮 游戏管理    增删改 + 排序（↑↓）+「常玩」置顶
 *   📈 访客趋势    7 / 30 / 90 天可切换
 *   🧩 访客分布    设备 / 浏览器 / 系统 / 地区 / 运营商（跟随区间）
 *   🙈 统计排除    站主自己的 IP 名单
 *   👀 访客记录    按 IP 分组折叠 + IP 搜索 + 条件筛选
 *   💬 留言管理    搜索 / 状态筛选 / 置顶隐藏 / 批量操作 / 真分页
 *   ✏️ 前台内容    名字、签名、关于我、个性墙、联系方式（改完前台立即生效）
 *   📤 导出数据    访客 CSV / 留言 CSV / 全库 JSON 备份
 *
 * 视图状态全部走 GET（range / cq / cf / cpage / vq / vf）：
 * 刷新不丢筛选条件，也能把某个筛选结果直接存成书签。
 */
define('MN_CARD', true);
require __DIR__ . '/../api/db.php';

/* ============================================================
 * 页内小工具
 * 都是无条件的顶层函数声明，PHP 会在编译期注册，因此可以在
 * 下面任意位置调用 —— 不必先定义后使用。
 * ========================================================== */

/* 当前页面的视图参数（adm_url 的基底，在下面被填充） */
$ADM_URL = array();

/* 生成本页链接：自动带上 secret 与当前全部视图参数，只覆盖 $patch 指定的键。
   空值与默认值不进 URL，保持链接干净可读。 */
function adm_url($patch = array()) {
    global $ADM_URL;
    $a = array_merge($ADM_URL, $patch);
    foreach ($a as $k => $v) {
        if ($v === null || $v === '') { unset($a[$k]); continue; }
        if ($k === 'cpage' && (int)$v <= 1) unset($a[$k]);
        if ($k === 'cf'    && $v === 'all') unset($a[$k]);
        if ($k === 'vf'    && $v === 'all') unset($a[$k]);
    }
    return 'index.php?' . http_build_query($a);
}

/* 幂等补齐新版本要用到的列。
   为什么放在后台里跑：代码一更新就会用到新列（comments.pinned / games.featured），
   而虚拟主机没有现成的迁移入口，让后台每次加载顺手补一次最省事。
   代价只有两次 SHOW COLUMNS，且只在真缺列时才 ALTER。
   （建表本身仍由 api/install.php 负责，这里只补列、不建表。） */
function adm_ensure_schema($mysqli) {
    /* 表级迁移：新增的表也在这一步建（虚拟主机没有迁移入口，
       打开一次后台就算完成升级）。已存在时 CREATE IF NOT EXISTS 是空操作。 */
    @$mysqli->query("CREATE TABLE IF NOT EXISTS `mn_notes` (
      `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `body` VARCHAR(255) NOT NULL DEFAULT '',
      `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $need = array(
        'mn_comments' => array(
            'pinned' => "ALTER TABLE `mn_comments` ADD COLUMN `pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `reply_at`",
            'likes'  => "ALTER TABLE `mn_comments` ADD COLUMN `likes` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `reply_at`",
        ),
        'mn_games' => array(
            'featured' => "ALTER TABLE `mn_games` ADD COLUMN `featured` TINYINT(1) NOT NULL DEFAULT 0 AFTER `sort`",
        ),
    );
    foreach ($need as $table => $cols) {
        $res = @$mysqli->query("SHOW COLUMNS FROM `$table`");
        if (!$res) continue;                     /* 表还不存在 → 交给 api/install.php */
        $have = array();
        while ($row = $res->fetch_assoc()) $have[$row['Field']] = true;
        foreach ($cols as $col => $sql) {
            if (!isset($have[$col])) @$mysqli->query($sql);
        }
    }
}

/* 带参数的查询：全部按字符串绑定。
   参数只有两类 —— 页内白名单常量、用户输入（搜索框），都当字符串处理最省心。 */
function adm_rows($mysqli, $sql, $args = array()) {
    $out  = array();
    $stmt = $mysqli->prepare($sql);
    if (!$stmt) return $out;
    if (!empty($args)) {
        $types = str_repeat('s', count($args));
        $bind  = array($types);
        foreach ($args as $k => $v) $bind[] = &$args[$k];
        call_user_func_array(array($stmt, 'bind_param'), $bind);
    }
    if ($stmt->execute()) {
        $res = $stmt->get_result();
        if ($res) while ($row = $res->fetch_assoc()) $out[] = $row;
    }
    $stmt->close();
    return $out;
}

/* 取单个数字（COUNT 之类） */
function adm_count($mysqli, $sql, $args = array()) {
    $rows = adm_rows($mysqli, $sql, $args);
    if (empty($rows)) return 0;
    $vals = array_values($rows[0]);
    return (int)$vals[0];
}

/* LIKE 转义：把输入里的 % _ \ 还原成普通字符，
   否则搜「1%」会把 % 当通配符，把整库都搜出来。 */
function adm_like($s) {
    return '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $s) . '%';
}

/* ---------- 鉴权 ---------- */

/* 后台页面不允许被搜索引擎收录 */
header('X-Robots-Tag: noindex, nofollow, noarchive');

/* 退出登录：清除登录 Cookie 后回前台 */
if (isset($_GET['logout'])) {
    admin_cookie_clear();
    header('Location: ../index.html');
    exit;
}

/* 未登录：回前台并自动弹出密码框（避免直接暴露后台页面结构） */
panel_guard();
require_once __DIR__ . '/tfa.php';
tfa_gate();
if (!admin_authed()) {
    header('Location: ../index.html?admin=1');
    exit;
}

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) {
    http_response_code(500);
    echo '<h1>数据库连接失败</h1>

<p>' . htmlspecialchars($mysqli->connect_error) . '</p>';
    exit;
}
$mysqli->set_charset('utf8mb4');

adm_ensure_schema($mysqli);   /* 幂等：缺列才补，已存在则什么都不做 */

/* Cookie 登录时 URL 里没有密钥，但页内 JS 调 API 仍需要，
   这里回填（能拿到 Cookie 的本来就是已登录的管理员） */
$secret = get_secret();
if ($secret === '') { $secret = ADMIN_SECRET; }
$q = function($s){ return urlencode($s); };

/* ---------- 视图参数：全部白名单化，非法值一律回落默认 ---------- */
$range = isset($_GET['range']) ? (int)$_GET['range'] : 7;            /* 统计区间天数 */
if (!in_array($range, array(7, 30, 90), true)) $range = 7;

$cq = isset($_GET['cq']) ? trim((string)$_GET['cq']) : '';           /* 留言搜索词 */
if (mb_strlen($cq, 'UTF-8') > 40) $cq = mb_substr($cq, 0, 40, 'UTF-8');
$cf = isset($_GET['cf']) ? (string)$_GET['cf'] : 'all';              /* 留言状态筛选 */
if (!in_array($cf, array('all', 'pending', 'replied', 'pinned', 'hidden'), true)) $cf = 'all';
$cpage = isset($_GET['cpage']) ? (int)$_GET['cpage'] : 1;            /* 留言页码 */
if ($cpage < 1) $cpage = 1;

$vq = isset($_GET['vq']) ? trim((string)$_GET['vq']) : '';           /* 访客 IP 搜索词 */
if (mb_strlen($vq, 'UTF-8') > 45) $vq = mb_substr($vq, 0, 45, 'UTF-8');
$vf = isset($_GET['vf']) ? (string)$_GET['vf'] : 'all';              /* 访客条件筛选 */
if (!in_array($vf, array('all', 'today', 'mobile', 'wechat', 'ref', 'owner', 'scanner', 'noscan'), true)) $vf = 'all';

$ADM_URL = array(
    'secret' => $secret, 'range' => $range, 'cq' => $cq, 'cf' => $cf,
    'cpage'  => $cpage,  'vq'    => $vq,    'vf' => $vf,
);

/* ---------- 处理删除留言（单条，列表里的「删除」按钮） ---------- */
if (isset($_GET['del'])) {
    $id = (int)$_GET['del'];
    $stmt = $mysqli->prepare("DELETE FROM mn_comments WHERE id=?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    header('Location: ' . adm_url(array('msg' => "已删除 $affected 条留言")));
    exit;
}

/* ---------- 清空访客记录 ---------- */
if (isset($_GET['clear']) && $_GET['clear'] === 'visits') {
    $mysqli->query("TRUNCATE TABLE mn_visits");
    header('Location: ' . adm_url(array('msg' => '访客记录已清空')));
    exit;
}

/* ---------- 随手记（关于页「现在」区块，2026-10-22） ----------
   新增走 POST + PRG（防刷新重复提交），删除走 GET（跟留言删除同一个套路）。
   表由 adm_ensure_schema() 幂等建出，这里不再自己 CREATE。 */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['note_add'])) {
    $txt = isset($_POST['note_text']) ? clean_text($_POST['note_text'], 120) : '';
    if ($txt === '') {
        $note = '随手记内容不能为空';
    } else {
        $stmt = $mysqli->prepare("INSERT INTO mn_notes (body) VALUES (?)");
        if ($stmt) {
            $stmt->bind_param('s', $txt);
            $stmt->execute();
            $stmt->close();
            $note = '已记下来（关于页顶部会显示）';
        } else {
            $note = '保存失败：mn_notes 表可能还没建好';
        }
    }
    header('Location: ' . adm_url(array('msg' => $note)) . '#notes');
    exit;
}
if (isset($_GET['delnote'])) {
    $nid = (int)$_GET['delnote'];
    $stmt = $mysqli->prepare("DELETE FROM mn_notes WHERE id=?");
    if ($stmt) {
        $stmt->bind_param('i', $nid);
        $stmt->execute();
        $stmt->close();
    }
    header('Location: ' . adm_url(array('msg' => '已删除这条随手记')) . '#notes');
    exit;
}

/* ---------- 留言批量操作（表单 POST + PRG 重定向，防刷新重复提交） ---------- */
$BATCH_LABEL = array(
    'del' => '删除', 'hide' => '隐藏', 'show' => '取消隐藏',
    'pin' => '置顶', 'unpin' => '取消置顶',
);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['batch'])) {
    $op    = (string)$_POST['batch'];
    $ids   = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();
    $clean = array();
    foreach ($ids as $v) {
        $v = (int)$v;
        if ($v > 0 && !in_array($v, $clean, true)) $clean[] = $v;
    }

    if (!isset($BATCH_LABEL[$op])) {
        $note = '未知的批量操作';
    } elseif (empty($clean)) {
        $note = '没有勾选任何留言，先勾选左侧复选框';
    } else {
        $in = implode(',', $clean);      /* 已逐项强转成 int，拼进 SQL 是安全的 */
        $sqls = array(
            'del'   => "DELETE FROM mn_comments WHERE id IN ($in)",
            'hide'  => "UPDATE mn_comments SET hidden=1 WHERE id IN ($in)",
            'show'  => "UPDATE mn_comments SET hidden=0 WHERE id IN ($in)",
            'pin'   => "UPDATE mn_comments SET pinned=1 WHERE id IN ($in)",
            'unpin' => "UPDATE mn_comments SET pinned=0 WHERE id IN ($in)",
        );
        $mysqli->query($sqls[$op]);
        $n    = (int)$mysqli->affected_rows;
        $note = ($n > 0)
            ? ('已' . $BATCH_LABEL[$op] . ' ' . $n . ' 条留言')
            : ('没有留言发生变化（可能本来就是这个状态）');
    }
    header('Location: ' . adm_url(array('msg' => $note)));
    exit;
}

/* 站主 IP 名单维护：加入 / 加入当前 IP / 移除 / 清除自己的历史记录 */
if (isset($_GET['owner'])) {
    $op   = (string)$_GET['owner'];
    $set  = owner_ips_load($mysqli);
    $note = '';

    if ($op === 'add' || $op === 'addcur') {
        $ip = ($op === 'addcur')
            ? client_ip()
            : (isset($_GET['ip']) ? trim((string)$_GET['ip']) : '');
        /* 只接受「数字/点/冒号/十六进制」+ 可选结尾星号，挡掉乱输入 */
        if ($ip === '' || !owner_ip_valid($ip)) {
            $note = 'IP 格式不正确，未加入';
        } else {
            $set[$ip] = true;
            owner_ips_save($mysqli, $set);
            $note = '已加入排除名单：' . $ip;
        }
    } elseif ($op === 'del') {
        $ip = isset($_GET['ip']) ? trim((string)$_GET['ip']) : '';
        unset($set[$ip]);
        owner_ips_save($mysqli, $set);
        $note = '已移出排除名单：' . $ip;
    } elseif ($op === 'delbatch') {
        /* 批量删除：ips[] 传多个（POST 或 GET 均可） */
        $ips = isset($_POST['ips']) && is_array($_POST['ips']) ? $_POST['ips']
             : (isset($_GET['ips']) && is_array($_GET['ips']) ? $_GET['ips'] : array());
        $gone = array();
        foreach ($ips as $one) {
            $one = trim((string) $one);
            if ($one === '') { continue; }
            if (isset($set[$one])) { unset($set[$one]); $gone[] = $one; }
        }
        owner_ips_save($mysqli, $set);
        $note = $gone
            ? ('已批量移出 ' . count($gone) . ' 个：' . implode('、', array_slice($gone, 0, 6))
               . (count($gone) > 6 ? ' 等' : ''))
            : '没有匹配的条目被删除';
    } elseif ($op === 'edit') {
        /* 编辑：把 oldip 改成 newip（支持通配符改精确、精确改通配符） */
        $oldip = isset($_GET['oldip']) ? trim((string) $_GET['oldip']) : '';
        $newip = isset($_GET['newip']) ? trim((string) $_GET['newip']) : '';
        if ($oldip === '' || $newip === '') {
            $note = '编辑失败：缺少原 IP 或新 IP';
        } elseif (!owner_ip_valid($newip)) {
            $note = '新 IP 格式不正确，未修改';
        } else {
            unset($set[$oldip]);
            $set[$newip] = true;
            owner_ips_save($mysqli, $set);
            $note = '已修改：' . $oldip . ' → ' . $newip;
        }
    } elseif ($op === 'clean') {
        /* 删除名单内所有历史访问记录（先按 PHP 侧通配匹配，再批量删除） */
        $hits = array();
        $rs   = $mysqli->query("SELECT DISTINCT ip FROM mn_visits");
        if ($rs) {
            while ($row = $rs->fetch_row()) {
                if (owner_ip_is($set, $row[0])) $hits[] = $row[0];
            }
        }
        $n = 0;
        if (!empty($hits)) {
            $quoted = array();
            foreach ($hits as $h) $quoted[] = "'" . $mysqli->real_escape_string($h) . "'";
            $mysqli->query("DELETE FROM mn_visits WHERE ip IN (" . implode(',', $quoted) . ")");
            $n = (int)$mysqli->affected_rows;
        }
        $note = '已清除 ' . $n . ' 条属于自己的历史访问记录';
    }

    header('Location: ' . adm_url(array('msg' => $note)));
    exit;
}

$msg = isset($_GET['msg']) ? htmlspecialchars($_GET['msg']) : '';

/* 站主排除名单（统计排除自己的 IP）+ 本次请求的来源 IP */
$owner_list = array_keys(owner_ips_load($mysqli));
$owner_set_all = array();
foreach ($owner_list as $o) $owner_set_all[$o] = true;
$my_ip_now  = client_ip();
/* 名单内还残留多少条历史访问（用于提示「点一下清掉」） */
$owner_left = 0;
$res_oi = $mysqli->query("SELECT DISTINCT ip FROM mn_visits");
if ($res_oi) {
    while ($row = $res_oi->fetch_row()) {
        if (owner_ip_is($owner_set_all, $row[0])) $owner_left++;
    }
}
$owner_is_hit = owner_ip_is($owner_set_all, $my_ip_now);   /* 当前访问者是否就是站主 */

/* ---------- 概览卡片用的汇总统计 ---------- */
$total_visits = adm_count($mysqli, "SELECT COUNT(*) FROM mn_visits");
$total_uv     = adm_count($mysqli, "SELECT COUNT(DISTINCT ip) FROM mn_visits");
$ip_total     = $total_uv;   /* 全站 IP 数（访客区那一段显示的是「筛选后」的 IP 数，别混用） */
$today_visits = adm_count($mysqli, "SELECT COUNT(*) FROM mn_visits WHERE day=CURDATE()");
$today_uv     = adm_count($mysqli, "SELECT COUNT(DISTINCT ip) FROM mn_visits WHERE day=CURDATE()");
$yesterday_uv = adm_count($mysqli, "SELECT COUNT(DISTINCT ip) FROM mn_visits WHERE day=DATE_SUB(CURDATE(), INTERVAL 1 DAY)");
$total_cmts   = adm_count($mysqli, "SELECT COUNT(*) FROM mn_comments");
$cmt_pending  = adm_count($mysqli, "SELECT COUNT(*) FROM mn_comments WHERE hidden=0 AND (reply IS NULL OR reply='')");
$cmt_hidden   = adm_count($mysqli, "SELECT COUNT(*) FROM mn_comments WHERE hidden=1");

/* ---------- 游戏好友入口列表 ----------
   ORDER BY 必须和 api/games.php 的 GET 保持一致：
   后台看到的顺序 == 前台看到的顺序，↑↓ 才不会和眼睛对不上。 */
$games = array();
$res = $mysqli->query("SELECT id, name, icon, type, value, note, sort, featured FROM mn_games ORDER BY featured DESC, sort ASC, id ASC");
if ($res) while ($row = $res->fetch_assoc()) $games[] = $row;


/* ---------- 访问趋势（区间由 ?range= 决定，7 / 30 / 90 天） ----------
   $range 已白名单化，直接插进 SQL 是安全的。
   区间内没有访问的日期补 0，保证柱子数量恒定（否则图会左右跳）。 */
$days_from = "DATE_SUB(CURDATE(), INTERVAL " . ($range - 1) . " DAY)";
$trend = array();
$res = $mysqli->query("SELECT day, COUNT(DISTINCT ip) c FROM mn_visits WHERE day >= $days_from GROUP BY day ORDER BY day ASC");
$tmap = array();
if ($res) while ($row = $res->fetch_assoc()) $tmap[$row['day']] = (int)$row['c'];
for ($i = $range - 1; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $trend[] = array('day' => $d, 'count' => isset($tmap[$d]) ? $tmap[$d] : 0);
}
$trend_sum = 0;
foreach ($trend as $t) $trend_sum += $t['count'];

/* ---------- 设备 / 浏览器 / OS / 地区 / 运营商分布（同样跟随区间） ---------- */
function dist($mysqli, $col, $days_from) {
    $out = array();
    $res = $mysqli->query("SELECT `$col` AS v, COUNT(*) c FROM mn_visits WHERE `$col` != '' AND day >= $days_from GROUP BY `$col` ORDER BY c DESC LIMIT 10");
    if ($res) while ($row = $res->fetch_assoc()) $out[] = $row;
    return $out;
}
$dist_device  = dist($mysqli, 'device',  $days_from);
$dist_browser = dist($mysqli, 'browser', $days_from);
$dist_os      = dist($mysqli, 'os',      $days_from);
$dist_region  = dist($mysqli, 'region',  $days_from);
$dist_isp     = dist($mysqli, 'isp',     $days_from);

/* ---------- 时段分布（0–23 点，跟随区间） ----------
   看「大家一般几点会打开这张名片」。HOUR() 走不了索引，但区间内行数很少，
   直接 GROUP BY 算；缺的钟点补 0，保证永远是 24 根柱子。 */
$hour_map = array();
$res = $mysqli->query("SELECT HOUR(created_at) h, COUNT(*) c FROM mn_visits WHERE day >= $days_from GROUP BY h");
if ($res) while ($row = $res->fetch_assoc()) $hour_map[(int)$row['h']] = (int)$row['c'];
$hour_dist = array();
for ($i = 0; $i < 24; $i++) {
    $hour_dist[] = array('h' => $i, 'c' => isset($hour_map[$i]) ? $hour_map[$i] : 0);
}

/* ---------- 来源页面 TOP ----------
   ref 为空 = 直接打开（收藏夹 / 地址栏 / 桌面图标），单独报一个总数。
   y 轴放不下整条 URL，只留 host + path，超长再截断。 */
$ref_dist = array();
$res = $mysqli->query("SELECT ref AS v, COUNT(*) c FROM mn_visits WHERE ref != '' AND day >= $days_from GROUP BY ref ORDER BY c DESC LIMIT 8");
if ($res) while ($row = $res->fetch_assoc()) {
    $u  = (string)$row['v'];
    $pp = parse_url($u);
    if (is_array($pp) && !empty($pp['host'])) {
        $u = $pp['host'] . (isset($pp['path']) ? $pp['path'] : '');
    }
    if (mb_strlen($u, 'UTF-8') > 30) $u = mb_substr($u, 0, 29, 'UTF-8') . '…';
    $ref_dist[] = array('v' => $u, 'c' => $row['c']);
}
$ref_direct = 0;
$res = $mysqli->query("SELECT COUNT(*) c FROM mn_visits WHERE ref = '' AND day >= $days_from");
if ($res) { $row = $res->fetch_assoc(); $ref_direct = (int)$row['c']; }

/* ============================================================
 * 访客记录：IP 搜索 + 条件筛选 + 按 IP 分组折叠
 *
 * 能下沉到 SQL 的条件就下沉（少把数据搬到 PHP 里）：
 *   vq   模糊匹配 IP（% _ \ 已转义，搜「1%」不会把整库搜出来）
 *   vf   today 今天 / mobile 手机端 / wechat 微信内 / ref 有来源
 * 只有 owner 这一维没法走 SQL —— 站主名单支持 114.96.* 前缀通配，
 * 得用 PHP 侧匹配，所以放到分组完成后过滤。
 * ========================================================== */
$vwhere = array();
$vargs  = array();
if ($vq !== '') {
    $vwhere[] = "ip LIKE ?";
    $vargs[]  = adm_like($vq);
}
switch ($vf) {
    case 'today':  $vwhere[] = "day = CURDATE()"; break;
    case 'mobile': $vwhere[] = "kind IN ('mobile','wechat','qq')"; break;
    case 'wechat': $vwhere[] = "kind = 'wechat'"; break;
    case 'ref':    $vwhere[] = "ref <> ''"; break;
    default: break;                       /* all / owner 这里不加条件 */
}
$vsql = empty($vwhere) ? '' : (' WHERE ' . implode(' AND ', $vwhere));

/* 每个 IP 汇总：访问次数 + 首次 / 最近时间 */
$groups = array();
$grows = adm_rows($mysqli,
    "SELECT ip, COUNT(*) AS cnt, MIN(created_at) AS first_at, MAX(created_at) AS last_at
     FROM mn_visits" . $vsql . "
     GROUP BY ip ORDER BY last_at DESC, cnt DESC", $vargs);
foreach ($grows as $row) {
    $row['details'] = array();
    $groups[$row['ip']] = $row;
}

/* HP-MERGE ── 蜜罐扫描源并入访客列表（特殊标记，不与真实访客混淆）
   数据来自 /opt/honeypot/analyze.py 每分钟的聚合结果 private/hp_stats.json。
   两种情形：
     · 该 IP 从没访问过真实页面 → 合成一条「纯扫描器」分组（cnt=0，明细留空）
     · 该 IP 也访问过真实页面   → 给已有分组打 scanner 标记（双重身份，更值得警惕） */
$hp_ips = array();
$hp_file = dirname(__DIR__) . '/private/hp_stats.json';
if (is_readable($hp_file)) {
    $hp = json_decode((string) @file_get_contents($hp_file), true);
    if (is_array($hp) && !empty($hp['ips'])) {
        foreach ($hp['ips'] as $h) {
            if (empty($h['ip'])) continue;
            $hp_ips[$h['ip']] = $h;
        }
    }
}
$hp_banned = array();
if (!empty($hp['banned'])) { foreach ($hp['banned'] as $b) { if (!empty($b['ip'])) $hp_banned[$b['ip']] = $b; } }
foreach ($hp_ips as $hip => $h) {
    if (isset($groups[$hip])) {
        $groups[$hip]['scanner'] = $h;                 /* 真实访客 + 扫描器双重身份 */
        continue;
    }
    if ($vsql !== '') continue;                        /* 有筛选条件时不注入合成行 */
    $groups[$hip] = array(
        'ip' => $hip, 'cnt' => 0,
        'first_at' => isset($h['first']) ? $h['first'] : '',
        'last_at'  => isset($h['last']) ? $h['last'] : '',
        'details'  => array(),
        'scanner'  => $h,
        'device'   => '—', 'browser' => '—', 'os' => '—',
        'country' => isset($h['geo_country']) ? $h['geo_country'] : '',
        'region' => isset($h['geo_region']) ? $h['geo_region'] : '',
        'city' => '', 'isp' => isset($h['geo_isp']) ? $h['geo_isp'] : '',
        'kind' => '',
    );
}
/* 合成行按最近时间插回正确位置（列表整体是 last_at DESC） */
if ($hp_ips) {
    $has_geo = false;
    uasort($groups, function ($a, $b) {
        $ta = strtotime(isset($a['last_at']) ? $a['last_at'] : '1970-01-01');
        $tb = strtotime(isset($b['last_at']) ? $b['last_at'] : '1970-01-01');
        if ($ta === $tb) { return ((int) (isset($b['cnt']) ? $b['cnt'] : 0)) - ((int) (isset($a['cnt']) ? $a['cnt'] : 0)); }
        return $tb <=> $ta;
    });
}
$scanner_count = count($hp_ips);

/* 站主筛选：名单带前缀通配，SQL 表达不了，在 PHP 侧过一遍 */
if ($vf === 'scanner') {
    foreach ($groups as $gip => $g) { if (empty($g['scanner'])) unset($groups[$gip]); }
}
/* 排除蜜罐访客：把被扫描器标记的分组（含纯扫描合成行、以及「真实访客+扫描器」
   双重身份的行）整体剔除，只留干净访客。 */
if ($vf === 'noscan') {
    foreach ($groups as $gip => $g) { if (!empty($g['scanner'])) unset($groups[$gip]); }
}
if ($vf === 'owner') {
    foreach ($groups as $gip => $g) {
        if (!owner_ip_is($owner_set_all, $gip)) unset($groups[$gip]);
    }
}
$total_visits_all = count($groups);       /* 当前筛选下的 IP 数 */

/* 折叠明细只查页面上真正会渲染的 IP。
   原来是把整张 mn_visits 拉回来再按 IP 分发，访客一多页面就会越来越沉。 */
$vcap   = 120;
$v_more = max(0, $total_visits_all - $vcap);
if ($v_more > 0) $groups = array_slice($groups, 0, $vcap, true);

if (!empty($groups)) {
    $iph  = array_keys($groups);
    $w2   = $vwhere;
    $a2   = $vargs;
    $w2[] = 'ip IN (' . implode(',', array_fill(0, count($iph), '?')) . ')';
    foreach ($iph as $x) $a2[] = $x;

    $drows = adm_rows($mysqli,
        "SELECT ip, kind, browser, os, device, country, region, city, isp, ref, ua,
                path, duration, lang, screen, tz, is_new, created_at
         FROM mn_visits WHERE " . implode(' AND ', $w2) . "
         ORDER BY id DESC", $a2);
    foreach ($drows as $row) {
        $gip = $row['ip'];
        if (!isset($groups[$gip])) continue;
        $groups[$gip]['details'][] = $row;
    }
    /* 表头那几列取自「最近一条」（明细已按 id DESC 排，第 0 条就是最近那条），
       省掉原来那次 JOIN MAX(id) 的额外查询 */
    $copied = array('kind','browser','os','device','country','region','city','isp','ref','ua');
    foreach ($groups as $gip => $g) {
        if (empty($g['details'])) continue;
        $last = $g['details'][0];
        foreach ($copied as $f) $groups[$gip][$f] = $last[$f];
    }
}

/* ============================================================
 * 留言管理：搜索 + 状态筛选 + 真分页
 *
 * 为什么改掉原来写死的那条「最近一百条」查询：留言一旦超过一百条，
 * 更早的就再也打不开、也删不掉了。
 * 现在按页取（LIMIT offset, size），offset 由页码算出来，
 * 两个值都是整数，直接拼进 SQL 不会引入注入面。
 * ========================================================== */
$cwhere = array();
$cargs  = array();
if ($cq !== '') {
    $cwhere[] = "(text LIKE ? OR nick LIKE ? OR ip LIKE ?)";
    $like = adm_like($cq);
    $cargs[] = $like; $cargs[] = $like; $cargs[] = $like;
}
switch ($cf) {
    case 'pending': $cwhere[] = "(reply IS NULL OR reply='')"; break;
    case 'replied': $cwhere[] = "(reply IS NOT NULL AND reply<>'')"; break;
    case 'pinned':  $cwhere[] = "pinned=1"; break;
    case 'hidden':  $cwhere[] = "hidden=1"; break;
    default: break;   /* all：不加条件，隐藏的也列出来（带灰色「已隐藏」标签） */
}
$csql      = empty($cwhere) ? '' : (' WHERE ' . implode(' AND ', $cwhere));
$cmt_total = adm_count($mysqli, "SELECT COUNT(*) FROM mn_comments" . $csql, $cargs);

$PER    = 30;
$cpages = max(1, (int)ceil($cmt_total / $PER));
if ($cpage > $cpages) $cpage = $cpages;
$coff = ($cpage - 1) * $PER;
$ADM_URL['cpage'] = $cpage;              /* 页码可能被夹到末页，同步给 adm_url */

$comments = adm_rows($mysqli,
    "SELECT id, nick, text, reply, reply_at, ip, ua, hidden, pinned, likes, created_at
     FROM mn_comments" . $csql . "
     ORDER BY pinned DESC, id DESC
     LIMIT $coff, $PER", $cargs);

/* ============================================================
 * 前台文案当前值（后台「前台内容」编辑区回填用）
 * 留空 = 用页面 HTML 里那份内置默认值，所以这里只取真正存过的键。
 * ========================================================== */
$cfgv = array();
$res = $mysqli->query("SELECT name, value FROM mn_settings");
if ($res) while ($row = $res->fetch_assoc()) $cfgv[$row['name']] = $row['value'];
$cv = function($k) use ($cfgv) {
    return isset($cfgv[$k]) ? (string)$cfgv[$k] : '';
};

/* 页面内置默认值：只用来做 placeholder，让后台能显示
   「留空时前台会是什么」。真正生效的仍是模板里那份。 */
$DEFAULTS = array(
    'card_name'      => '我是一个社恐的人',
    'card_region'    => '安徽 阜阳',
    'card_signature' => '社恐人，慢热，喜欢安静。',
    'wx_id'          => 'sky_xanadu_home',
    'wx_name'        => '我是一个社恐的人',
    'qq_number'      => '703583336',
    'qq_nick'        => '好无聊',
    'qq_share'       => 'https://qm.qq.com/q/2cW0iaufpS',
    'about_text'     => '社恐人，慢热，平常喜欢安静。欢迎扫码加好友一起聊聊，不定期上线。',
    'about_tags'     => '社恐,安徽阜阳,好无聊,慢热型',
    'wall_quote'     => '社恐人，慢热，喜欢安静，不定期上线。',
    'wall_tags'      => '🎧 听歌,🎮 游戏,📚 阅读,🍜 美食,🏠 宅家,😴 睡觉,🐱 猫,🌙 夜猫子,☕ 咖啡,🚶 散步',
);

function tag($kind) {
    $m = array(
        'wechat' => array('微信', '#07C160'), 'qq' => array('QQ', '#12B7F5'),
        'mobile' => array('手机', '#1976d2'), 'desktop' => array('电脑', '#6b7280'),
        'bot' => array('爬虫', '#9ca3af'),
    );
    return isset($m[$kind]) ? $m[$kind] : array($kind, '#6b7280');
}

