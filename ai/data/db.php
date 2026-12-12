<?php
/**
 * 服务器侧数据库凭据（与站点 api/db.php 同一个账号，只对 sunxiaohu 库有权限）。
 * 权限：750，属主 www:www-data；nginx 对 /ai/data/ 是 deny all。
 */
return [
    'host' => 'localhost',
    'user' => 'sunxiaohu',
    'pass' => '<REDACTED-DB-PASSWORD>',
    'name' => 'sunxiaohu',
];
