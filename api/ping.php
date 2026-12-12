<?php
/**
 * 后端健康探针（不连数据库，极快）
 *
 * 用途：确认本站 PHP 后端存活、JSON 通路正常。
 *   正常返回 {"ok":true,"side":"php"}
 *   静态托管 / PHP 挂掉时会拿到 HTML 或 404，调用方据此判定后端不可用。
 *
 * `side` 字段是历史遗留（曾用于区分主站/备份站两套数据源），
 * 备份站已于 2026-10-06 下线，现固定为 "php"，保留以兼容既有校验脚本。
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo '{"ok":true,"side":"php"}';
