$ErrorActionPreference = 'Stop'
$task = 'HokBotSuite'
$t = Get-ScheduledTask -TaskName $task -ErrorAction SilentlyContinue
if (-not $t) {
    Write-Host "Task $task not found. Register it before use." -ForegroundColor Red
    exit 2
}
if ($t.State -eq 'Running') {
    Write-Host "HokBotSuite already running. No second instance." -ForegroundColor Yellow
} else {
    Write-Host "Starting HokBotSuite: phone_server + bridge + push_agent + battery_guard + ai_worker"
    Start-ScheduledTask -TaskName $task
    Start-Sleep -Seconds 2
}
Get-ScheduledTask -TaskName $task | Select-Object TaskName, State | Format-Table -AutoSize