<?php
/**
 * 后台 · 图床（已合并 → 跳转文件库）
 *
 * 2026-11-01：图床与文件库合并为一套（存储 /home/files、索引 file_index.json、
 * 短链 /d/<code>、播放页 /v/<code>）。本页保留只为不打断老书签/老链接，直接 302 到
 * admin/files.php，并把 ?secret= 之类的查询串一起带过去（免登录时仍能自动种 Cookie）。
 */
if (!defined('MN_CARD')) { define('MN_CARD', true); }
$q = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
header('Location: files.php' . ($q !== '' ? '?' . $q : ''), true, 302);
exit;