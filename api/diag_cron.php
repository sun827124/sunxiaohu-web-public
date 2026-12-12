<?php
/**
 * 临时诊断：在 FPM 环境里跑一次 cron 助手，把原始输出打出来
 * 用完即删（这是排查用，不是长期接口）
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: text/plain; charset=utf-8');

if (!fstore_auth()) { http_response_code(404); exit('no'); }

$helper = '/usr/local/bin/mn-run-cron';

echo "PHP_SAPI      = ", PHP_SAPI, "\n";
echo "uid           = ", function_exists('posix_getuid') ? posix_getuid() : '?', "\n";
echo "user          = ", function_exists('posix_getpwuid') && function_exists('posix_geteuid')
    ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : '?', "\n";
echo "shell_exec    = ", function_exists('shell_exec') ? 'yes' : 'no', "\n";
echo "exec          = ", function_exists('exec') ? 'yes' : 'no', "\n";
echo "helper exists = ", is_executable($helper) ? 'yes' : 'no', "\n";
echo "PATH          = ", (string) getenv('PATH'), "\n";
echo "disable_funcs = [", ini_get('disable_functions'), "]\n";

$cmd = 'sudo -n ' . escapeshellarg($helper) . ' ' . escapeshellarg('get') . ' ' . escapeshellarg('co-feat') . ' 2>&1';
echo "\$cmd = $cmd\n";

$out = @shell_exec($cmd);
echo "OUT   = [", (string) $out, "]\n";
echo "OUTLN = ", strlen((string) $out), "\n";

/* 再试一次 set，看真实报错 */
$cmd2 = 'sudo -n ' . escapeshellarg($helper) . ' ' . escapeshellarg('set')
      . ' ' . escapeshellarg('co-feat') . ' ' . escapeshellarg('0 6 * * *') . ' 2>&1';
echo "\n\$cmd2 = $cmd2\n";
$out2 = @shell_exec($cmd2);
echo "OUT2  = [", (string) $out2, "]\n";

/* sudo 直接看能不能跑 */
echo "\nsudo -n true = [", (string) @shell_exec('sudo -n true 2>&1'), "]\n";
echo "sudo -l      = [", substr((string) @shell_exec('sudo -n -l 2>&1'), 0, 400), "]\n";
