[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidateRange(1,9223372036854775807)][long]$OwnerId,
    [string]$PhpPath='php',
    [ValidateRange(1,360)][int]$Hours=24,
    [switch]$Register
)
$ErrorActionPreference='Stop'
if ($env:OS -ne 'Windows_NT') { throw 'This installer requires Windows.' }
$root=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$monitor=Join-Path $root 'scripts\paper-equity-monitor.php'
$preflight=Join-Path $root 'scripts\verify-local.php'
if (-not (Test-Path -LiteralPath $monitor -PathType Leaf)) { throw 'Monitor missing.' }
$php=(Get-Command -Name $PhpPath -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if ([IO.Path]::GetFileName($php) -ine 'php.exe') { throw 'Use an explicit php.exe CLI.' }
$taskName="ACTS Paper Equity Monitor $OwnerId"
$argsLine='"'+$monitor+'" --owner '+$OwnerId
$preview=[ordered]@{taskName=$taskName;executable=$php;arguments=$argsLine;workingDirectory=$root;ownerId=$OwnerId;intervalMinutes=1;durationHours=$Hours;mode='Paper observation only';liveTrading=$false;registered=$false}
if (-not $Register) { $preview | ConvertTo-Json;return }
if ($env:ACTS_ENV -ne 'local') { throw 'Set ACTS_ENV=local first.' }
& $php $preflight
if ($LASTEXITCODE -ne 0) { throw 'Local preflight failed; task not registered.' }
& $php $monitor --check-owner $OwnerId
if ($LASTEXITCODE -ne 0) { throw 'Owner is not verified; task not registered.' }
if (Get-ScheduledTask -TaskName $taskName -TaskPath '\' -ErrorAction SilentlyContinue) { throw 'Task already exists; nothing overwritten.' }
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
$principal=New-ScheduledTaskPrincipal -UserId $identity.Name -LogonType Interactive -RunLevel Limited
$action=New-ScheduledTaskAction -Execute $php -Argument $argsLine -WorkingDirectory $root
# Target the latter half of each minute to allow the market sync task to finish.
$now=Get-Date
$start=$now.Date.AddMinutes([math]::Floor($now.TimeOfDay.TotalMinutes)+2).AddSeconds(35)
$trigger=New-ScheduledTaskTrigger -Once -At $start -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Hours $Hours)
$settings=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 2) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName $taskName -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'ACTS owner-scoped paper equity monitoring only. No orders.' | Out-Null
$actual=Get-ScheduledTask -TaskName $taskName -TaskPath '\' -ErrorAction Stop
if ($null -eq $actual) { throw 'Task registration not confirmed.' }
$preview.registered=$true;$preview | ConvertTo-Json
