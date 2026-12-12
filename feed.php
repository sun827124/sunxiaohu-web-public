<?php
/**
 * RSS 2.0 订阅（2026-12-09 改造：文章功能已下线）
 *
 * 现在喂三路内容：
 *   · 文件库四库里有变动的条目（文档 MD / 可预览 / 中转 / 自传，只取 pv=pub 的）
 *   · 随手记 mn_notes
 *   · 留言 mn_comments（跳过隐藏）
 *
 * GET /feed.php  或 /feed.xml（nginx 重写）
 *
 * ⚠ 文章（mn_articles / article.html）已在 2026-12-09 按号主要求整体删除，
 *   本文件不再查询该表 —— 表还在库里（没 DROP，留作历史数据），但站内不再有任何入口。
 */
define('MN_CARD', true);
require __DIR__ . '/api/db.php';

$host = 'https://sunxiaohu.top';
$items = array();

$LIB_CN = array('doc' => '文档 MD', 'run' => '可预览', 'relay' => '中转', 'self' => '自传');

/* ---------- 文件库（只取公开可见的） ---------- */
$idxf = __DIR__ . '/private/file_index.json';
if (is_readable($idxf)) {
    $idx = json_decode((string) @file_get_contents($idxf), true);
    if (is_array($idx)) {
        $MD  = array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
        $RUN = array('html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
                     'js' => 1, 'mjs' => 1, 'cjs' => 1, 'py' => 1, 'pyw' => 1, 'php' => 1,
                     'phtml' => 1, 'sh' => 1, 'bash' => 1, 'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1);
        foreach ($idx as $code => $it) {
            if (!is_array($it)) { continue; }
            /* 只喂公开的：pv=pub。hide/link 是私有的，不该出现在任何订阅里 */
            $pv = isset($it['pv']) ? (string) $it['pv'] : 'pub';
            if ($pv !== 'pub') { continue; }
            $e = strtolower((string) (isset($it['e']) ? $it['e'] : ''));
            /* 库归属（与 api/hub.php 的 hub_lib_of 同规则，避免两处判定不一致） */
            if (isset($it['lib']) && $it['lib'] !== '') { $lib = (string) $it['lib']; }
            elseif (isset($it['rl_run']) || isset($it['rl_st'])) { $lib = 'relay'; }
            elseif (isset($MD[$e])) { $lib = 'doc'; }
            elseif (isset($RUN[$e])) { $lib = 'run'; }
            else { $lib = 'self'; }
            $name = trim((string) (isset($it['n']) ? $it['n'] : (isset($it['on']) ? $it['on'] : $code)));
            if ($name === '') { $name = $code; }
            $at = (int) (isset($it['at']) ? $it['at'] : 0);
            $sz = (int) (isset($it['s']) ? $it['s'] : 0);
            $items[] = array(
                'cat'   => isset($LIB_CN[$lib]) ? $LIB_CN[$lib] : '文件',
                'title' => mb_substr($name, 0, 60),
                'link'  => $host . '/v/' . $code,
                'desc'  => $name . ' · ' . strtoupper($e) . ' · ' . round($sz / 1024, 1) . ' KB'
                         . ' · 短码 ' . $code,
                'date'  => $at > 0 ? $at : time(),
            );
        }
    }
}

/* ---------- 随手记 + 留言 ---------- */
$cfg = db_config();
$m = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name']);
if ($m && !$m->connect_errno) {
    $m->set_charset('utf8mb4');
    $rs2 = $m->query("SELECT body, created_at FROM mn_notes ORDER BY id DESC LIMIT 20");
    if ($rs2) {
        while ($r = $rs2->fetch_assoc()) {
            $t = trim((string) $r['body']);
            $items[] = array(
                'cat'   => '随手记',
                'title' => mb_substr($t, 0, 40),
                'link'  => $host . '/notes.html',
                'desc'  => $t,
                'date'  => strtotime((string) $r['created_at']) ?: time(),
            );
        }
    }
    $rs = $m->query("SELECT nick, text, created_at FROM mn_comments WHERE hidden=0 ORDER BY id DESC LIMIT 20");
    if ($rs) {
        while ($r = $rs->fetch_assoc()) {
            $nick = trim((string) $r['nick']);
            if ($nick === '') { $nick = '匿名'; }
            $items[] = array(
                'cat'   => '留言',
                'title' => $nick . ' 的留言',
                'link'  => $host . '/message.html',
                'desc'  => (string) $r['text'],
                'date'  => strtotime((string) $r['created_at']) ?: time(),
            );
        }
    }
    $m->close();
}
usort($items, function ($a, $b) { return $b['date'] <=> $a['date']; });
$items = array_slice($items, 0, 40);

header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=300');

function x($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>', "\n";
echo '<title>我是一个社恐的人</title>', "\n";
echo '<link>', $host, '/</link>', "\n";
echo '<description>文件库 / 随手记 / 留言</description>', "\n";
echo '<language>zh-CN</language>', "\n";
echo '<lastBuildDate>', date(DATE_RSS), '</lastBuildDate>', "\n";
foreach ($items as $it) {
    echo '<item>', "\n";
    if (!empty($it['cat'])) { echo '<category>', x($it['cat']), '</category>', "\n"; }
    echo '<title>', x($it['title']), '</title>', "\n";
    echo '<link>', x($it['link']), '</link>', "\n";
    echo '<guid isPermaLink="false">', md5($it['link'] . $it['date']), '</guid>', "\n";
    echo '<description>', x($it['desc']), '</description>', "\n";
    echo '<pubDate>', date(DATE_RSS, (int) $it['date']), '</pubDate>', "\n";
    echo '</item>', "\n";
}
echo '</channel></rss>', "\n";
