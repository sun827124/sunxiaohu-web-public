<?php
/**
 * API 公共前言（重构 Wave2 · 2026-11-08）
 * 收敛自各 API 文件逐行相同的两行前言。仅此两行——
 * body 解析、鉴权、错误处理各文件语义不同，刻意不收敛（行为等价优先）。
 */
if (!defined('MN_CARD')) { define('MN_CARD', true); }   /* 兼容层会 include 复用 */
require_once __DIR__ . '/db.php';
