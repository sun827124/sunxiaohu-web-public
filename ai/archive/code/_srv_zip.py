import paramiko

HOST, USER, PASS = "<REDACTED-SERVER-IP>", "root", "***REDACTED***"
c = paramiko.SSHClient()
c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
c.connect(HOST, 22, USER, PASS, timeout=20, banner_timeout=20, auth_timeout=20)

for cmd in (
    "grep -n 'UPLOAD_DIR\\|upload_dir\\|/uploads' /www/wwwroot/sunxiaohu.top/api/db.php | head -5",
    "ls -la /www/wwwroot/sunxiaohu.top/uploads/ 2>/dev/null | head -12",
    "find /www/wwwroot/sunxiaohu.top -maxdepth 3 -name '*.zip' 2>/dev/null | head -5",
):
    si, so, se = c.exec_command(cmd, timeout=30)
    print("$", cmd[:80])
    print(so.read().decode("utf-8", "replace").strip()[:900])
    print("-" * 50)
c.close()