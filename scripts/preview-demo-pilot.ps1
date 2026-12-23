[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidateRange(1,2147483647)][int]$AdminId,
    [ValidateRange(1,2147483647)][int]$PlanId,
    [switch]$AllPlans,
    [ValidateRange(10,15)][int]$Days=10,
    [string]$PhpPath='php'
)
$ErrorActionPreference='Stop'
if ($env:OS -ne 'Windows_NT') { throw 'Requires Windows.' }
if (($AllPlans -and $PlanId -gt 0) -or (-not $AllPlans -and $PlanId -lt 1)) {
    throw 'Specify one demo plan ID or AllPlans, not both.'
}
$hours=$Days*24
# Only call the existing non-mutating preview paths. This script has no registration mode.
$argsForMinute=@{PhpPath=$PhpPath;AdminId=$AdminId;Hours=$hours}
if ($AllPlans) { $argsForMinute.AllPlans=$true } else { $argsForMinute.PlanId=$PlanId }
$minute=& (Join-Path $PSScriptRoot 'install-demo-scheduler.ps1') @argsForMinute | ConvertFrom-Json
$hourly=& (Join-Path $PSScriptRoot 'install-demo-reconciliation-scheduler.ps1') -PhpPath $PhpPath -AdminId $AdminId -Provider all -Hours $hours | ConvertFrom-Json
if ($minute.registered -ne $false -or $hourly.registered -ne $false -or
    $minute.liveTrading -ne $false -or $hourly.liveTrading -ne $false -or
    $minute.demoOnly -ne $true -or $hourly.demoOnly -ne $true -or
    $hourly.readOnlyExchange -ne $true -or $minute.intervalMinutes -ne 1 -or
    $hourly.intervalMinutes -ne 60 -or $minute.durationHours -ne $hours -or
    $hourly.durationHours -ne $hours -or $minute.executable -ne $hourly.executable) {
    throw 'A scheduler preview does not match the intended demo-only pilot.'
}
[ordered]@{
    mode='preview-only'
    pilotDays=$Days
    durationHours=$hours
    minuteTrading=$minute
    hourlyReconciliation=$hourly
    registered=$false
    demoOnly=$true
    liveTrading=$false
    actualRuntimeVerified=$false
    requiredBeforeRegistration=@(
        'Verify the local ACTS database and private sandbox API settings.',
        'Verify Binance Testnet and Bybit Demo separately; use virtual funds only.',
        'Verify each selected virtual plan and capture a verified opening wallet baseline.',
        'Confirm both tasks will receive the required local demo environment as the scheduled user.'
    )
    requiredAfterRegistration=@(
        'Verify both tasks really run automatically with their intended settings.',
        'Keep the computer awake and the same Windows user signed in.',
        'Review unresolved orders and missing fill evidence early and during the pilot.',
        'Registration does not prove actual runs, continuous days, or authorization for real trading.'
    )
}|ConvertTo-Json -Depth 8
