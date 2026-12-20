[CmdletBinding()]
param(
    [string]$PhpPath='php',
    [ValidatePattern('^ACTS [A-Za-z0-9 _-]{1,60}$')][string]$TaskName='ACTS Local Backup',
    [ValidateRange(0,23)][int]$Hour=3,
    [switch]$Register
)
$ErrorActionPreference='Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Windows required.' }
$root=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$script=Join-Path $root 'scripts\backup-local.php'
if (-not (Test-Path -LiteralPath $script -PathType Leaf)) { throw 'Backup script missing.' }
$php=(Get-Command -Name $PhpPath -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if ([IO.Path]::GetFileName($php) -ine 'php.exe') { throw 'Use an explicit php.exe.' }
$arguments='"'+$script+'" --run'
$preview=[ordered]@{taskName=$TaskName; mode='daily local backup'; hour=$Hour; registered=$false; liveTrading=$false}
if (-not $Register) { $preview | ConvertTo-Json; return }
if ($env:ACTS_ENV -ne 'local' -or -not $env:ACTS_MYSQLDUMP_PATH -or -not (Test-Path -LiteralPath $env:ACTS_MYSQLDUMP_PATH -PathType Leaf)) { throw 'Configure local ACTS and MySQL dump executable first.' }
& $php (Join-Path $root 'scripts\verify-local.php')
if ($LASTEXITCODE -ne 0) { throw 'ACTS preflight failed. No task registered.' }
if (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction SilentlyContinue) { throw 'Task already exists. Nothing overwritten.' }
$principal=New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
$action=New-ScheduledTaskAction -Execute $php -Argument $arguments -WorkingDirectory $root
$trigger=New-ScheduledTaskTrigger -Daily -At ([datetime]::Today.AddHours($Hour))
$settings=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
Register-ScheduledTask -TaskName $TaskName -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'ACTS private demo database backup.' | Out-Null
if ($null -eq (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop)) { throw 'Registration was not verified.' }
$preview.registered=$true
$preview | ConvertTo-Json
