$ErrorActionPreference = 'Stop'
$task = 'HokBotSuite'
Write-Host "Stopping HokBotSuite and all child services..."
Stop-ScheduledTask -TaskName $task -ErrorAction SilentlyContinue
Start-Sleep -Seconds 2
Get-ScheduledTask -TaskName $task | Select-Object TaskName, State | Format-Table -AutoSize