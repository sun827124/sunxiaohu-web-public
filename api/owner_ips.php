<?php
/**
 * owner IP 列表导出（给外部脚本用，只读）
 *
 * ★ MySQL 是 socket-only（5.7 只监听 /tmp/mysql.sock）：web 进程有
 *   mysqli.default_socket 配置，CLI 没有 → 必须 ini_set 显式指定，
 *   否则 mysqli 去连 TCP 3306 报 "Connection refused"。
 * ★ owner_ips_load 返回的是关联数组（IP => true），取值要用 array_keys()。
 */
require __DIR__ . '/../api/db.php';
header('Content-Type: text/plain; charset=utf-8');

$sock = '/tmp/mysql.sock';
if (!file_exists($sock)) { $sock = '/var/run/mysqld/mysqld.sock'; }
ini_set('mysqli.default_socket', $sock);

$c = db_config();
$m = @new mysqli($c['host'], $c['user'], $c['pass'], $c['name']);
if ($m && !$m->connect_errno) {
    echo implode(',', array_keys(owner_ips_load($m)));
}
