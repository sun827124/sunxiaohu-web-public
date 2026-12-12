# ============================================================
# start_all.ps1 - start the three long-running HOK processes (idempotent)
#
#  1) phone_server.py 8771   real-device dashboard + decision loop
#  2) bridge.py 9000 8771   SSH reverse tunnel (server 9000 -> local 8771)
#  3) push_agent.py         snapshot / frames / archive push to server
#
# Usage:
#   powershell -ExecutionPolicy Bypass -File start_all.ps1
#   powershell -ExecutionPolicy Bypass -File start_all.ps1 -Status
#   powershell -ExecutionPolicy Bypass -File start_all.ps1 -NoPhone
#   powershell -ExecutionPolicy Bypass -File start_all.ps1 -Restart
#
# Why WMI + fixed .cmd wrappers instead of Start-Process:
#   1) Start-Process children stay in the caller's Job Object. When this
#      script is invoked as a background job, the whole tree is killed on
#      job exit - push_agent was silently reaped this way (log just stops).
#      Processes created via Win32_Process.Create have wmiprvse as parent
#      and are fully detached.
#   2) Redirection cannot be folded into `cmd /c "...">>log`: cmd strips
#      the outer quotes when the path contains spaces/non-ASCII. Fixed
#      wrapper files avoid that entirely.
#
# IMPORTANT: keep this file ASCII-only in comments. Writing Chinese text
# through PowerShell -replace / Set-Content has repeatedly eaten line
# endings here (the file is UTF-8 but PS reads it as GBK), which silently
# merged the next code line into a comment. Details live in the docs.
# ============================================================
param(
    [switch]$NoPhone,
    [switch]$Status,
    [switch]$Restart
)

if (-not $Status -and -not $env:HOK_ALLOW_PARTIAL_START) {
    Write-Host 'PC partial start is forbidden. Use start_all_ai.cmd / start_all_ai.ps1 to start ALL components + ai_worker together.' -ForegroundColor Red
    exit 2
}

$ErrorActionPreference = 'Continue'
$BOT = Split-Path -Parent $MyInvocation.MyCommand.Path
$LOG = Join-Path $BOT 'logs'
if (-not (Test-Path $LOG)) { New-Item -ItemType Directory -Path $LOG -Force | Out-Null }
$LOGFILE = Join-Path $LOG 'start_all.log'

function Write-Log([string]$m) {
    $line = "[{0}] {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $m
    Write-Host $line
    Add-Content -Path $LOGFILE -Value $line -Encoding utf8
}

function Test-Port([int]$p) {
    try { return [bool](Get-NetTCPConnection -LocalPort $p -State Listen -ErrorAction Stop) }
    catch { return $false }
}

# Probe both python and cmd processes.
# WMI launches `cmd.exe /d /c run_phone.cmd`: the cmd command line only has
# run_phone.cmd, while the python child has phone_server.py. So patterns are
# pipe-separated and either match counts as "running".
function Get-BotProcs([string]$pattern) {
    $pats = $pattern -split '\|' | Where-Object { $_ -ne '' }
    $out = @()
    foreach ($nm in @('python.exe', 'cmd.exe')) {
        $procs = Get-CimInstance Win32_Process -Filter "Name='$nm'" `
            -ErrorAction SilentlyContinue
        foreach ($p in $procs) {
            $cl = [string]$p.CommandLine
            foreach ($pt in $pats) {
                if ($cl -like "*$pt*") { $out += $p; break }
            }
        }
    }
    return $out
}

function Stop-Bot([string]$pattern, [string]$name) {
    $ps = Get-BotProcs $pattern
    if (-not $ps) { return }
    foreach ($p in $ps) {
        try {
            Stop-Process -Id $p.ProcessId -Force -ErrorAction Stop
            Write-Log "$name killed (pid $($p.ProcessId))"
        } catch { Write-Log "$name kill failed pid $($p.ProcessId)" }
    }
    Start-Sleep -Milliseconds 700
}

function Start-Bot([string]$name, [string]$wrapper, [string]$pattern,
                   [int]$WaitMs = 30000) {
    $existing = Get-BotProcs $pattern
    if ($existing) {
        Write-Log "$name already running (pid $(($existing.ProcessId) -join ','))"
        return $true
    }
    $cmdFile = Join-Path $BOT $wrapper
    if (-not (Test-Path $cmdFile)) {
        Write-Log "$name wrapper missing: $cmdFile"
        return $false
    }
    $arg = 'cmd.exe /d /c "' + $cmdFile + '"'
    $rc = $null
    try {
        $rc = ([wmiclass]'Win32_Process').Create($arg, $BOT, $null)
    } catch {
        Write-Log "$name Create exception: $($_.Exception.Message)"
        return $false
    }
    if (-not $rc -or $rc.ReturnValue -ne 0) {
        $r = if ($rc) { $rc.ReturnValue } else { 'null' }
        Write-Log "$name start FAILED rc=$r"
        return $false
    }
    # Wait up to WaitMs for the process to appear. phone_server needs
    # 20-35s for its first frame, but the process shows up within ~1s.
    $deadline = (Get-Date).AddMilliseconds($WaitMs)
    while ((Get-Date) -lt $deadline) {
        $p = Get-BotProcs $pattern
        if ($p) {
            Write-Log "$name started (pid $(($p.ProcessId) -join ','))"
            return $true
        }
        Start-Sleep -Milliseconds 500
    }
    Write-Log "$name launched but not seen in ${WaitMs}ms (see logs\$name.err.log)"
    return $false
}

function Show-Status {
    Write-Log '---- status ----'
    if (Test-Port 8771) { Write-Log 'phone_server: listen 8771 OK' }
    else { Write-Log 'phone_server: DOWN' }

    $br = Get-BotProcs 'bridge.py|run_bridge.cmd'
    if ($br) { Write-Log "bridge.py   : running (pid $(($br.ProcessId) -join ','))" }
    else { Write-Log 'bridge.py   : DOWN' }

    $pa = Get-BotProcs 'push_agent.py|run_push.cmd'
    if ($pa) { Write-Log "push_agent  : running (pid $(($pa.ProcessId) -join ','))" }
    else { Write-Log 'push_agent  : DOWN' }

    try {
        $r = Invoke-WebRequest 'http://127.0.0.1:8771/api/view' -TimeoutSec 6 -UseBasicParsing
        Write-Log ('local api   : 200 ' + $r.Content.Substring(0, [Math]::Min(120, $r.Content.Length)))
    } catch { Write-Log 'local api   : unreachable' }

    try {
        $d = (& adb devices) -join "`n"
        $online = ($d -split "`n" | Where-Object { $_ -match '\s+device$' }) -join ' | '
        if ($online) { Write-Log "adb devices : $online" } else { Write-Log 'adb devices : NONE' }
    } catch { Write-Log 'adb devices : adb not found' }
}

if ($Restart) {
    Write-Log '===== restart: killing all ====='
    Stop-Bot 'push_agent.py|run_push.cmd' 'push_agent'
    Stop-Bot 'bridge.py|run_bridge.cmd' 'bridge'
    Stop-Bot 'phone_server.py|run_phone.cmd' 'phone_server'
    Start-Sleep -Seconds 2
}

if ($Status) { Show-Status; return }

Write-Log '===== start_all begin ====='

if (-not $NoPhone) {
    if (Test-Port 8771) { Write-Log 'phone_server already listening on 8771' }
    else { Start-Bot 'phone_server' 'run_phone.cmd' 'phone_server.py|run_phone.cmd' | Out-Null }
}

Start-Bot 'bridge' 'run_bridge.cmd' 'bridge.py|run_bridge.cmd' | Out-Null
Start-Bot 'push_agent' 'run_push.cmd' 'push_agent.py|run_push.cmd' | Out-Null

Write-Log '===== start_all done ====='
