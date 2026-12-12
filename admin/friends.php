<?php
/**
 * 后台 · 加好友管理（申请列表 + 光遇类一次性链接池）
 * 鉴权：复用名片后台登录 Cookie（admin_authed），未登录跳名片后台登录。
 */
$ADM_BACK = 'friends.php';
require __DIR__ . '/page_head.php';

$cfg = db_config();
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($mysqli->connect_errno) { die('数据库不可用'); }
$mysqli->set_charset('utf8mb4');



$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'status') {
        $id = (int) ($_POST['id'] ?? 0); $st = (int) ($_POST['status'] ?? -1);
        if ($id && $st >= 0 && $st <= 2) {
            $q = $mysqli->prepare("UPDATE mn_friend_req SET status=? WHERE id=?");
            $q->bind_param('ii', $st, $id); $q->execute();
            $msg = '已更新';
        }
    } elseif ($action === 'del') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id) { $q = $mysqli->prepare("DELETE FROM mn_friend_req WHERE id=?"); $q->bind_param('i', $id); $q->execute(); $msg = '已删除'; }
    } elseif ($action === 'addlink') {
        $game = clean_text($_POST['game'] ?? '', 32);
        $urls = (string) ($_POST['urls'] ?? '');
        $added = 0; $skipped = 0;
        if ($game !== '') {
            $chk = $mysqli->prepare("SELECT id FROM mn_link_pool WHERE game = ? AND url = ? LIMIT 1"); /* DUPCHK */
            $q = $mysqli->prepare("INSERT INTO mn_link_pool (game, url) VALUES (?,?)");
            foreach (preg_split('/[\r\n,;]+/u', $urls) as $u) {
                $u = trim($u);
                if ($u === '' || !preg_match('#^https?://#i', $u) || strlen($u) > 250) continue;
                $chk->bind_param('ss', $game, $u); $chk->execute(); $chk->store_result();
                if ($chk->num_rows > 0) { $skipped++; $chk->free_result(); continue; }
                $chk->free_result();
                $q->bind_param('ss', $game, $u);
                if ($q->execute()) $added++;
            }
            $msg = "已入池 {$added} 条链接" . ($skipped ? "（跳过 {$skipped} 条重复）" : "");
        } else { $msg = '请填写游戏名'; }
    } elseif ($action === 'dellink') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id) { $q = $mysqli->prepare("DELETE FROM mn_link_pool WHERE id=?"); $q->bind_param('i', $id); $q->execute(); $msg = '已删除链接'; }
    }
}

$game = (string) ($_GET['game'] ?? '');
$stSql = $game !== '' ? "AND game = ?" : "";
if ($game !== '') {
    $q = $mysqli->prepare("SELECT * FROM mn_friend_req WHERE 1=1 {$stSql} ORDER BY status ASC, id DESC LIMIT 200");
    $q->bind_param('s', $game); $q->execute(); $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $rows = $mysqli->query("SELECT * FROM mn_friend_req ORDER BY status ASC, id DESC LIMIT 200")->fetch_all(MYSQLI_ASSOC);
}
$games = $mysqli->query("SELECT DISTINCT game FROM mn_friend_req")->fetch_all(MYSQLI_ASSOC);
$poolGames = $mysqli->query("SELECT game, SUM(used=0) AS left_n, COUNT(*) AS total FROM mn_link_pool GROUP BY game")->fetch_all(MYSQLI_ASSOC);
$poolList = array();
if ($game !== '') {
    $q = $mysqli->prepare("SELECT * FROM mn_link_pool WHERE game=? ORDER BY used ASC, id DESC LIMIT 300");
    $q->bind_param('s', $game); $q->execute(); $poolList = $q->get_result()->fetch_all(MYSQLI_ASSOC);
}
$ST = array(0 => array('待处理', '#b45309'), 1 => array('已加', '#15803d'), 2 => array('忽略', '#6b7280'));
?>
<?php require_once __DIR__ . '/adm_head.php'; require_once __DIR__ . '/adm_style.php'; adm_head('加好友管理 · 数字名片后台', adm_style_friends(), null, ''); ?>
<p class="sub"><a class="back" href="index.php">← 返回后台</a></p>
<?php /* ADM-NAV */ $ADM_NAV_CUR = 'friends'; include __DIR__ . '/nav.php'; ?>
<h1>🙋 加好友管理</h1>
<p class="sub">访客在名片「游戏」页提交的加好友申请，以及一次性邀请链接池。<br>
💡 新申请会有邮件通知发到 QQ 邮箱——<b>没收到记得翻垃圾箱/拦截箱</b>。</p>
<?php if ($msg !== ''): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

<div class="tabs">
  <a href="?<?= $game !== '' ? '' : '' ?>" class="<?= $game === '' ? 'on' : '' ?>">全部</a>
  <?php foreach ($games as $g): ?>
  <a href="?game=<?= urlencode($g['game']) ?>" class="<?= $game === $g['game'] ? 'on' : '' ?>"><?= htmlspecialchars($g['game']) ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <h1 style="font-size:15px">申请列表<?= $game !== '' ? ' · ' . htmlspecialchars($game) : '' ?>（<?= count($rows) ?>）</h1>
  <?php if (!$rows): ?><p class="empty">还没有申请</p><?php else: ?>
  <table><tr><th>#</th><th>游戏</th><th>昵称 / 联系方式</th><th>留言</th><th>时间</th><th>状态</th><th></th></tr>
  <?php foreach ($rows as $r): $s = $ST[(int)$r['status']] ?: $ST[0]; ?>
  <tr>
    <td><?= (int)$r['id'] ?></td>
    <td><?= htmlspecialchars($r['game']) ?></td>
    <td><b><?= htmlspecialchars($r['nickname']) ?></b><?php if ($r['contact'] !== ''): ?><br><span class="small"><?= htmlspecialchars($r['contact']) ?></span><?php endif; ?></td>
    <td class="small"><?= htmlspecialchars($r['msg']) ?></td>
    <td class="small"><?= substr($r['created_at'], 5, 11) ?></td>
    <td><span class="badge" style="color:<?= $s[1] ?>"><?= $s[0] ?></span></td>
    <td style="white-space:nowrap">
      <?php if ((int)$r['status'] !== 1): ?><form method="post" style="display:inline"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="status" value="1"><button>已加</button></form><?php endif; ?>
      <?php if ((int)$r['status'] !== 2): ?><form method="post" style="display:inline"><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="status" value="2"><button class="gray">忽略</button></form><?php endif; ?>
      <form method="post" style="display:inline" onsubmit="return confirm('删除这条申请？')"><input type="hidden" name="action" value="del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="gray">删</button></form>
    </td>
  </tr>
  <?php endforeach; ?></table>
  <?php endif; ?>
</div>

<div class="card">
  <h1 style="font-size:15px">🎫 一次性链接池</h1>
  <p class="small">访客点「领取邀请链接」时按顺序发放，一条只能用一次；领完后前端自动只显示「求加」。</p>
  <?php if ($poolGames): ?>
  <table><tr><th>游戏</th><th>剩余</th><th>总数</th><th></th></tr>
  <?php foreach ($poolGames as $pg): ?>
  <tr><td><?= htmlspecialchars($pg['game']) ?></td>
      <td><b style="color:<?= $pg['left_n'] > 0 ? '#15803d' : '#b91c1c' ?>"><?= (int)$pg['left_n'] ?></b></td>
      <td><?= (int)$pg['total'] ?></td>
      <td><a class="btn" href="?game=<?= urlencode($pg['game']) ?>">查看/补充</a></td></tr>
  <?php endforeach; ?></table>
  <?php endif; ?>
  <?php if ($game !== ''): ?>
  <h1 style="font-size:14px;margin-top:14px">「<?= htmlspecialchars($game) ?>」链接明细</h1>
  <?php if (!$poolList): ?><p class="empty">池子是空的，往下添加</p><?php else: ?>
  <table><tr><th>#</th><th>链接</th><th>状态</th><th></th></tr>
  <?php foreach ($poolList as $pl): ?>
  <tr><td><?= (int)$pl['id'] ?></td>
      <td><pre><?= htmlspecialchars($pl['url']) ?></pre></td>
      <td class="small"><?= $pl['used'] ? '已发放' . ($pl['claimed_ip'] ? '（' . $pl['claimed_ip'] . '）' : '') : '未用' ?></td>
      <td><form method="post" onsubmit="return confirm('删除？')"><input type="hidden" name="action" value="dellink"><input type="hidden" name="id" value="<?= (int)$pl['id'] ?>"><button class="gray">删</button></form></td></tr>
  <?php endforeach; ?></table>
  <?php endif; ?>
  <h1 style="font-size:14px;margin-top:14px">批量添加「<?= htmlspecialchars($game) ?>」链接</h1>
  <form method="post">
    <input type="hidden" name="action" value="addlink">
    <input type="hidden" name="game" value="<?= htmlspecialchars($game) ?>">
    <textarea name="urls" placeholder="一行一条邀请链接（https:// 开头）"></textarea>
    <p><button style="margin-top:8px">加入链接池</button></p>
  </form>
  <?php elseif (!$poolGames): ?>
  <form method="post">
    <input type="hidden" name="action" value="addlink">
    <input name="game" placeholder="游戏名，如：光遇" style="margin-top:8px">
    <textarea name="urls" placeholder="一行一条邀请链接"></textarea>
    <p><button style="margin-top:8px">加入链接池</button></p>
  </form>
  <?php endif; ?>
</div>

</div></body></html>
