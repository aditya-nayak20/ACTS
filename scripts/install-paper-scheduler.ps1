[CmdletBinding()]
param(
    [string]$PhpPath = 'php',
    [ValidatePattern('^ACTS [A-Za-z0-9 _-]{1,60}$')]
    [string]$TaskName = 'ACTS Paper Cycle',
    [ValidateRange(1, 360)]
    [int]$Hours = 24,
    [long[]]$PlanIds = @(),
    [switch]$Register
)
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'This installer requires Windows.' }
if ($PlanIds.Count -gt 4 -or @($PlanIds | Where-Object { $_ -lt 1 }).Count -gt 0 -or
    @($PlanIds | Select-Object -Unique).Count -ne $PlanIds.Count) {
    throw 'Choose up to four distinct positive demo plan IDs.'
}
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$cycle = Join-Path $root 'scripts\paper-cycle.php'
$preflight = Join-Path $root 'scripts\verify-local.php'
if (-not (Test-Path -LiteralPath $cycle -PathType Leaf)) { throw 'Paper cycle file missing.' }
$php = (Get-Command -Name $PhpPath -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if ([IO.Path]::GetFileName($php) -ine 'php.exe') { throw 'Use an explicit PHP CLI executable (php.exe).' }
$mode = if ($PlanIds.Count -eq 0) { '--sync-only' } else { '--run-paper ' + ($PlanIds -join ' ') }
$arguments = '"' + $cycle + '" ' + $mode
# A preview never registers or starts a task, calls CoinDCX, or reads credentials.
$preview = [ordered]@{
    taskName=$TaskName; executable=$php; arguments=$arguments; workingDirectory=$root
    intervalMinutes=1; durationHours=$Hours; mode=$mode
    runAs='Current signed-in Windows user, limited permissions'; overlap='IgnoreNew'
    liveTrading=$false; registered=$false
}
if (-not $Register) { $preview | ConvertTo-Json; return }

# Verify the actual local demo database and migration checks before creating a task.
if ($env:ACTS_ENV -ne 'local') { throw 'Set ACTS_ENV=local in the Windows user environment first.' }
if ($PlanIds.Count -gt 0 -and $env:ACTS_ENABLE_PAPER_AUTOMATION -ne '1') {
    throw 'Demo automation is disabled. Preview or schedule sync only until explicitly enabled.'
}
& $php $preflight
if ($LASTEXITCODE -ne 0) { throw 'ACTS local preflight failed. No task registered.' }
if (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction SilentlyContinue) {
    throw 'A task with this name exists. Review it in Task Scheduler; nothing was overwritten.'
}
$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-ScheduledTaskPrincipal -UserId $identity.Name -LogonType Interactive -RunLevel Limited
$action = New-ScheduledTaskAction -Execute $php -Argument $arguments -WorkingDirectory $root
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Hours $Hours)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 4)
Register-ScheduledTask -TaskName $TaskName -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'ACTS local paper pilot; no live orders.' | Out-Null
$actual = Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop
if ($null -eq $actual) { throw 'Task registration could not be confirmed.' }
$preview.registered = $true
$preview | ConvertTo-Json
