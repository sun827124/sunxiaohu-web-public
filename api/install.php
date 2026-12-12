<?php
/**
 * 一次性建库建表：访问 install.php?secret=... 即可完成初始化。
 * 完成后建议把 install.php 改名或加 HTTP 鉴权以防被误调用。
 */
require __DIR__ . '/bootstrap.php';

if (!is_admin()) {
    json_err('需要管理员密钥（?secret=...）', 403);
}

$cfg = db_config();

/* 1. 连接 MySQL（不指定库）尝试创建库 */
$mysqli = @new mysqli($cfg['host'], $cfg['user'], $cfg['pass']);
if ($mysqli->connect_errno) {
    json_err('数据库连接失败：' . $mysqli->connect_error, 500);
}
$mysqli->set_charset('utf8mb4');

$db = '`' . str_replace('`', '``', $cfg['name']) . '`';
if (!$mysqli->query("CREATE DATABASE IF NOT EXISTS $db DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
    json_err('创建数据库失败：' . $mysqli->error, 500);
}
$mysqli->select_db($cfg['name']);

/* 2. 建表：访问日志 */
$sql1 = "CREATE TABLE IF NOT EXISTS `mn_visits` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `kind` VARCHAR(16) NOT NULL DEFAULT '',
  `ua` VARCHAR(255) NOT NULL DEFAULT '',
  `ref` VARCHAR(255) NOT NULL DEFAULT '',
  `browser` VARCHAR(64) NOT NULL DEFAULT '',
  `os` VARCHAR(64) NOT NULL DEFAULT '',
  `device` VARCHAR(32) NOT NULL DEFAULT '',
  `country` VARCHAR(64) NOT NULL DEFAULT '',
  `region` VARCHAR(64) NOT NULL DEFAULT '',
  `city` VARCHAR(64) NOT NULL DEFAULT '',
  `isp` VARCHAR(64) NOT NULL DEFAULT '',
  `path` VARCHAR(255) NOT NULL DEFAULT '',
  `duration` INT UNSIGNED NOT NULL DEFAULT 0,
  `lang` VARCHAR(32) NOT NULL DEFAULT '',
  `screen` VARCHAR(32) NOT NULL DEFAULT '',
  `tz` VARCHAR(64) NOT NULL DEFAULT '',
  `visit_key` VARCHAR(40) NOT NULL DEFAULT '',
  `is_new` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `day` DATE GENERATED ALWAYS AS (DATE(`created_at`)) STORED,
  PRIMARY KEY (`id`),
  KEY `idx_day` (`day`),
  KEY `idx_ip_day` (`ip`, `day`),
  KEY `idx_visit_key` (`visit_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$mysqli->query($sql1)) {
    json_err('建表 visits 失败：' . $mysqli->error, 500);
}

/* 2b. 兼容旧表：若已存在旧结构，补齐新列 */
$cols = array(
    'browser'   => "ALTER TABLE `mn_visits` ADD COLUMN `browser` VARCHAR(64) NOT NULL DEFAULT '' AFTER `ref`",
    'os'        => "ALTER TABLE `mn_visits` ADD COLUMN `os` VARCHAR(64) NOT NULL DEFAULT '' AFTER `browser`",
    'device'    => "ALTER TABLE `mn_visits` ADD COLUMN `device` VARCHAR(32) NOT NULL DEFAULT '' AFTER `os`",
    'country'   => "ALTER TABLE `mn_visits` ADD COLUMN `country` VARCHAR(64) NOT NULL DEFAULT '' AFTER `device`",
    'region'    => "ALTER TABLE `mn_visits` ADD COLUMN `region` VARCHAR(64) NOT NULL DEFAULT '' AFTER `country`",
    'city'      => "ALTER TABLE `mn_visits` ADD COLUMN `city` VARCHAR(64) NOT NULL DEFAULT '' AFTER `region`",
    'isp'       => "ALTER TABLE `mn_visits` ADD COLUMN `isp` VARCHAR(64) NOT NULL DEFAULT '' AFTER `city`",
    'path'      => "ALTER TABLE `mn_visits` ADD COLUMN `path` VARCHAR(255) NOT NULL DEFAULT '' AFTER `isp`",
    'duration'  => "ALTER TABLE `mn_visits` ADD COLUMN `duration` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `path`",
    'lang'      => "ALTER TABLE `mn_visits` ADD COLUMN `lang` VARCHAR(32) NOT NULL DEFAULT '' AFTER `duration`",
    'screen'    => "ALTER TABLE `mn_visits` ADD COLUMN `screen` VARCHAR(32) NOT NULL DEFAULT '' AFTER `lang`",
    'tz'        => "ALTER TABLE `mn_visits` ADD COLUMN `tz` VARCHAR(64) NOT NULL DEFAULT '' AFTER `screen`",
    'visit_key' => "ALTER TABLE `mn_visits` ADD COLUMN `visit_key` VARCHAR(40) NOT NULL DEFAULT '' AFTER `tz`",
    'is_new'    => "ALTER TABLE `mn_visits` ADD COLUMN `is_new` TINYINT(1) NOT NULL DEFAULT 0 AFTER `visit_key`",
);
$existing = array();
$res = $mysqli->query("SHOW COLUMNS FROM `mn_visits`");
if ($res) {
    while ($row = $res->fetch_assoc()) $existing[] = $row['Field'];
}
foreach ($cols as $col => $sql) {
    if (!in_array($col, $existing)) {
        @$mysqli->query($sql); /* 已存在则忽略 */
    }
}

/* 3. 建表：留言 */
$sql2 = "CREATE TABLE IF NOT EXISTS `mn_comments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `nick` VARCHAR(32) NOT NULL DEFAULT '匿名',
  `text` VARCHAR(500) NOT NULL,
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `ua` VARCHAR(255) NOT NULL DEFAULT '',
  `hidden` TINYINT(1) NOT NULL DEFAULT 0,
  `pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `reply` VARCHAR(500) NOT NULL DEFAULT '',
  `reply_at` DATETIME NULL DEFAULT NULL,
  `likes` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_pinned` (`pinned`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$mysqli->query($sql2)) {
    json_err('建表 comments 失败：' . $mysqli->error, 500);
}

/* 3b. 兼容旧 comments 表：补齐 reply / reply_at（主人回复）、pinned（置顶）、likes（点赞）
   hidden 字段从第一版就有，但一直没有任何入口能改它 —— 2026-10-06 后台补上了。 */
$cmt_cols = array(
    'reply'    => "ALTER TABLE `mn_comments` ADD COLUMN `reply` VARCHAR(500) NOT NULL DEFAULT '' AFTER `hidden`",
    'reply_at' => "ALTER TABLE `mn_comments` ADD COLUMN `reply_at` DATETIME NULL DEFAULT NULL AFTER `reply`",
    'pinned'   => "ALTER TABLE `mn_comments` ADD COLUMN `pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `reply_at`",
    'likes'    => "ALTER TABLE `mn_comments` ADD COLUMN `likes` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `reply_at`",
);
$cmt_existing = array();
$res2 = $mysqli->query("SHOW COLUMNS FROM `mn_comments`");
if ($res2) {
    while ($row = $res2->fetch_assoc()) $cmt_existing[] = $row['Field'];
}
foreach ($cmt_cols as $col => $sql) {
    if (!in_array($col, $cmt_existing)) {
        @$mysqli->query($sql); /* 已存在则忽略 */
    }
}

/* 4. 建表：站点配置（键值对，存动态配置） */
$sql3 = "CREATE TABLE IF NOT EXISTS `mn_settings` (
  `name` VARCHAR(32) NOT NULL,
  `value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$mysqli->query($sql3)) {
    json_err('建表 settings 失败：' . $mysqli->error, 500);
}

/* 4b. 建表：游戏好友入口（支持链接型 / ID 型多种游戏，可增删改） */
$sql4 = "CREATE TABLE IF NOT EXISTS `mn_games` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(32) NOT NULL DEFAULT '',
  `icon` VARCHAR(255) NOT NULL DEFAULT '🎮',
  `type` VARCHAR(8) NOT NULL DEFAULT 'link',
  `value` VARCHAR(255) NOT NULL DEFAULT '',
  `note` VARCHAR(100) NOT NULL DEFAULT '',
  `sort` INT NOT NULL DEFAULT 0,
  `featured` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$mysqli->query($sql4)) {
    json_err('建表 games 失败：' . $mysqli->error, 500);
}

/* 4c. 兼容旧 games 表：icon 字段加宽（emoji → 支持图片 URL / 本地上传路径） */
@$mysqli->query("ALTER TABLE `mn_games` MODIFY `icon` VARCHAR(255) NOT NULL DEFAULT '🎮'");

/* 4d. 兼容旧 games 表：补齐 featured（「常玩」置顶标记） */
$gm_cols = array(
    'featured' => "ALTER TABLE `mn_games` ADD COLUMN `featured` TINYINT(1) NOT NULL DEFAULT 0 AFTER `sort`",
);
$gm_existing = array();
$res3 = $mysqli->query("SHOW COLUMNS FROM `mn_games`");
if ($res3) {
    while ($row = $res3->fetch_assoc()) $gm_existing[] = $row['Field'];
}
foreach ($gm_cols as $col => $sql) {
    if (!in_array($col, $gm_existing)) {
        @$mysqli->query($sql); /* 已存在则忽略 */
    }
}

/* 4e. 建表：随手记（关于页「现在」区块，2026-10-22）
   一条一句话，前台只展示最新几条；后台可增可删。 */
$sql5 = "CREATE TABLE IF NOT EXISTS `mn_notes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `body` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
if (!$mysqli->query($sql5)) {
    json_err('建表 notes 失败：' . $mysqli->error, 500);
}

/* 5. 健康检查：返回表状态 */
$count = array();
foreach (array('mn_visits', 'mn_comments', 'mn_settings', 'mn_games', 'mn_notes') as $t) {
    $r = $mysqli->query("SELECT COUNT(*) AS c FROM `$t`");
    if ($r) {
        $row = $r->fetch_assoc();
        $count[$t] = (int)$row['c'];
    }
}

json_out(array(
    'ok' => true,
    'msg' => '数据库与表已就绪',
    'database' => $cfg['name'],
    'tables' => $count,
    'php' => PHP_VERSION,
    'now' => date('c'),
));