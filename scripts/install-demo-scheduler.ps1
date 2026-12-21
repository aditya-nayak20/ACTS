[CmdletBinding()]
param(
    [string]$PhpPath='php',
    [ValidateRange(1,2147483647)][int]$AdminId,
    [ValidateRange(1,2147483647)][int]$PlanId,
    [switch]$AllPlans,
    [ValidateRange(1,360)][int]$Hours=24,
    [ValidatePattern('^ACTS Demo [A-Za-z0-9 _-]{1,48}$')][string]$TaskName='ACTS Demo Exchange',
    [switch]$Register
)
$ErrorActionPreference='Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Requires Windows.' }
if ($AdminId -lt 1 -or ($AllPlans -and $PlanId -gt 0) -or (-not $AllPlans -and $PlanId -lt 1)) { throw 'Explicit admin and either plan ID or AllPlans required.' }
$root=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$php=(Get-Command -Name $PhpPath -CommandType Application -ErrorAction Stop | Select-Object -First 1).Source
if ([IO.Path]::GetFileName($php) -ine 'php.exe') { throw 'Use PHP CLI.' }
$script=Join-Path $root 'scripts\demo-auto.php'
$arguments=if ($AllPlans) {'"'+$script+'" tick-all '+$AdminId} else {'"'+$script+'" tick '+$AdminId+' '+$PlanId}
$plan=[ordered]@{taskName=$TaskName;executable=$php;arguments=$arguments;intervalMinutes=1;durationHours=$Hours;allEnabledPlans=[bool]$AllPlans;demoOnly=$true;liveTrading=$false;registered=$false}
if (-not $Register) { $plan|ConvertTo-Json;return }
if ($env:ACTS_ENV -ne 'local' -or $env:ACTS_ENABLE_DEMO_EXCHANGES -ne '1' -or $env:ACTS_ENABLE_DEMO_ORDERS -ne '1' -or $env:ACTS_ENABLE_DEMO_AUTOMATION -ne '1') { throw 'Explicit local demo-only flags are required.' }
& $php (Join-Path $root 'scripts\verify-local.php')
if ($LASTEXITCODE -ne 0) { throw 'Local database preflight failed.' }
$plans=& $php $script list $AdminId | ConvertFrom-Json
if ($LASTEXITCODE -ne 0) { throw 'Unable to read owned demo plans.' }
$enabled=@($plans.plans | Where-Object { $_.status -eq 1 })
if ($AllPlans) { if ($enabled.Count -lt 1 -or $enabled.Count -gt 12) { throw 'Enable between 1 and 12 demo plans.' } }
elseif (@($enabled | Where-Object { $_.id -eq $PlanId }).Count -ne 1) { throw 'Enabled owned demo plan not found.' }
if (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction SilentlyContinue) { throw 'Task exists; not overwritten.' }
$identity=[Security.Principal.WindowsIdentity]::GetCurrent()
$principal=New-ScheduledTaskPrincipal -UserId $identity.Name -LogonType Interactive -RunLevel Limited
$action=New-ScheduledTaskAction -Execute $php -Argument $arguments -WorkingDirectory $root
$trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Minutes 1) -RepetitionDuration (New-TimeSpan -Hours $Hours)
$settings=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 4)
Register-ScheduledTask -TaskName $TaskName -TaskPath '\' -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'ACTS opt-in external virtual demo spot plan only.' | Out-Null
if (-not (Get-ScheduledTask -TaskName $TaskName -TaskPath '\' -ErrorAction Stop)) { throw 'Could not verify registration.' }
$plan.registered=$true
$plan|ConvertTo-Json
