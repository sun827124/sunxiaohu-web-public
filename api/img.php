<?php
/**
 * 图床 · 取图接口（兼容层 —— 已合并进文件库）
 *
 * 2026-11-01 起「图床」与「文件库」合并为一套：存储 /home/files、索引 private/file_index.json、
 * 短链 /d/<code>、播放页 /v/<code>。本文件只剩一个作用：让**老链接继续可用**。
 *
 *   · GET /i/<code>            —— nginx 已直接重写到 api/file.php，不再经过本文件
 *   · GET /api/img.php?c=<code> —— 直接把参数换成文件库的 f 再交给 api/file.php 处理
 *
 * 因此老图床链接（/i/xxx、/api/img.php?c=xxx）取到的仍是同一张图、同一份 EXIF 剥离逻辑。
 */
require __DIR__ . '/bootstrap.php';

/* c → f：老参数名映射到文件库的参数名 */
if (!isset($_GET['f']) && isset($_GET['c'])) { $_GET['f'] = $_GET['c']; }
if (!isset($_REQUEST['f']) && isset($_REQUEST['c'])) { $_REQUEST['f'] = $_REQUEST['c']; }

require __DIR__ . '/file.php';