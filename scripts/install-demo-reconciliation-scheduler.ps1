[CmdletBinding()]
param(
    [string]$PhpPath='php',
    [ValidateRange(1,2147483647)][int]$AdminId,
    [ValidateSet('all','bybit_demo','binance_testnet')][string]$Provider='all',
    [ValidateRange(1,360)][int]$Hours=240,
    [ValidatePattern('^ACTS Demo [A-Za-z0-9 _-]{1,48}$')][string]$TaskName='ACTS Demo Fill Reconciliation',
    [switch]$Register
)
$ErrorActionPreference='Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Requires Windows.' }
if ($AdminId -lt 1) { throw 'Explicit admin required.' }
$root=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$php=(Get-Command -Name $PhpPath -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if ([IO.Path]::GetFileName($php) -ine 'php.exe') { throw 'Use PHP CLI.' }
$script=Join-Path $root 'scripts\demo-reconcile-queue.php'
$arguments='"'+$script+'" '+$Provider+' '+$AdminId
$plan=[ordered]@{taskName=$TaskName;executable=$php;arguments=$arguments;intervalMinutes=60;durationHours=$Hours;provider=$Provider;demoOnly=$true;readOnlyExchange=$true;liveTrading=$false;registered=$false}
if (-not $Register) { $plan|ConvertTo-Json;return }
if ($env:ACTS_ENV -ne 'local' -or $env:ACTS_ENABLE_DEMO_EXCHANGES -ne '1' -or $env:ACTS_API_SETTINGS_SOURCE -ne 'database') { throw 'Explicit local demo read-only flags required.' }
& $php (Join-Path $root 'scripts\verify-local.php')
if ($LASTEXITCODE -ne 0) { throw 'Local database preflight failed.' }
# Registration must not contact external accounts or start a trade.
$adminCheck=& $php (Join-Path $root 'scripts\demo-auto.php') list $AdminId
if ($LASTEXITCODE -ne 0) { throw 'Unable to verify local admin access.' }
if (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction SilentlyContinue) { throw 'Task exists; not overwritten.' }
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
$principal=New-ScheduledTaskPrincipal -UserId $identity.Name -LogonType Interactive -RunLevel Limited
$action=New-ScheduledTaskAction -Execute $php -Argument $arguments -WorkingDirectory $root
$trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Hours 1) -RepetitionDuration (New-TimeSpan -Hours $Hours)
$settings=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 15)
Register-ScheduledTask -TaskName $TaskName -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'ACTS demo terminal fill verification only; no order submission.' | Out-Null
if (-not (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop)) { throw 'Could not verify registration.' }
$plan.registered=$true
$plan|ConvertTo-Json
