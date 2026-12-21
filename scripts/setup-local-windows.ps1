[CmdletBinding()]
param(
    [ValidateSet('Preview','BackupMariaDB','VerifyMySQL','InitializeACTS')]
    [string]$Mode = 'Preview',
    [string]$XamppRoot = 'E:\xampp',
    [ValidateRange(1,65535)][int]$MariaPort = 3306,
    [ValidateRange(1,65535)][int]$MySQLPort = 3307,
    [string]$MariaUser = 'root',
    [ValidatePattern('^acts_dev(?:_[a-z0-9_]+)?$')][string]$Database = 'acts_dev',
    [string]$ExpectedMySQLDataDir,
    [string]$BackupFile,
    [string]$BackupSha256,
    [string]$ConfirmInitialize
)
$ErrorActionPreference = 'Stop'
if ($env:OS -ne 'Windows_NT') { throw 'This helper requires Windows.' }
if ($MariaPort -eq $MySQLPort) { throw 'MySQL and MariaDB must use separate ports.' }
if ($Database.Length -gt 64) { throw 'Invalid demo database name.' }
function Normalize-LocalPath([string]$Path) {
    if (-not [IO.Path]::IsPathRooted($Path) -or $Path -notmatch '^[A-Za-z]:[\\/]') {
        throw 'Use an absolute Windows drive path.'
    }
    $normalized=[IO.Path]::GetFullPath($Path).TrimEnd([char[]]@('\','/'))
    if ($normalized -match '^[A-Za-z]:$') { throw 'Use a dedicated directory rather than a drive root.' }
    return $normalized
}
function Is-Within([string]$Path,[string]$Root) {
    return $Path -ieq $Root -or $Path.StartsWith($Root+'\',[StringComparison]::OrdinalIgnoreCase)
}
$xampp=Normalize-LocalPath $XamppRoot
$checkout=(Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$php=[IO.Path]::Combine($xampp,'php\php.exe')
$oldData=Normalize-LocalPath ([IO.Path]::Combine($xampp,'mysql\data'))
$webroot=Normalize-LocalPath ([IO.Path]::Combine($xampp,'htdocs'))
$verify=Join-Path $checkout 'scripts\verify-local.php'
$migrate=Join-Path $checkout 'private\migration\run.php'
$plan=[ordered]@{
    mode=$Mode; xamppRoot=$xampp; php=$php; mariaPort=$MariaPort; mysqlPort=$MySQLPort
    expectedMariaDataDirectory=$oldData; database=$Database; liveTrading=$false
    installsServices=$false; autoStartsJobs=$false
    steps=@('Back up existing MariaDB to a private directory','Install separate Oracle MySQL 8.4 LTS manually',
        'Verify exact local MySQL identity and dedicated schema','Initialize demo schema only with explicit confirmation','Verify paper-only setup')
}
if ($Mode -eq 'Preview') { $plan | ConvertTo-Json; return }
if ($Mode -eq 'BackupMariaDB') {
    if ($MariaUser -notmatch '^[A-Za-z0-9_.-]{1,64}$') { throw 'Invalid local MariaDB account name.' }
    $mysql=[IO.Path]::Combine($xampp,'mysql\bin\mysql.exe')
    $dump=[IO.Path]::Combine($xampp,'mysql\bin\mysqldump.exe')
    if (-not (Test-Path -LiteralPath $mysql -PathType Leaf) -or -not (Test-Path -LiteralPath $dump -PathType Leaf)) {
        throw 'XAMPP MariaDB client or dump tool is missing.'
    }
    $connection=@('--no-defaults','--protocol=TCP','--host=127.0.0.1',"--port=$MariaPort","--user=$MariaUser",'-p')
    # Password is entered into the native client prompt, never supplied in process arguments.
    $identity=@(& $mysql @connection --batch --skip-column-names --raw -e 'SELECT VERSION(), @@port, @@datadir;')
    if ($LASTEXITCODE -ne 0 -or $identity.Count -ne 1) { throw 'Could not verify existing MariaDB. Nothing was changed.' }
    $values=$identity[0] -split "`t"
    if ($values.Count -ne 3 -or $values[0] -notmatch 'MariaDB' -or $values[1] -ne [string]$MariaPort -or
        (Normalize-LocalPath $values[2]) -ine $oldData) { throw 'MariaDB identity did not match the intended XAMPP data directory.' }
    if (-not $env:LOCALAPPDATA) { throw 'Private Windows application directory is unavailable.' }
    $dir=Normalize-LocalPath (Join-Path $env:LOCALAPPDATA 'ACTS-private-bootstrap')
    if ((Is-Within $dir $webroot) -or (Is-Within $dir $checkout)) { throw 'Backup directory must not be in the repo or web root.' }
    if (-not (Test-Path -LiteralPath $dir -PathType Container)) { New-Item -ItemType Directory -Path $dir | Out-Null }
    if ((Get-Item -LiteralPath $dir).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Backup directory cannot be a link.' }
    $name='MariaDB-backup-'+(Get-Date -Format 'yyyyMMdd-HHmmss')+'-'+[Guid]::NewGuid().ToString('N')
    $partial=Join-Path $dir ($name+'.partial')
    $final=Join-Path $dir ($name+'.sql')
    # A global read lock gives a consistent snapshot; writes can wait during this operation.
    Write-Host 'Backup will temporarily block writes. Enter the MariaDB password again when prompted.'
    & $dump @connection --all-databases --routines --events --triggers --lock-all-tables "--result-file=$partial"
    if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $partial -PathType Leaf) -or
        (Get-Item -LiteralPath $partial).Length -le 0) { throw 'Backup incomplete; do not continue with installation.' }
    Move-Item -LiteralPath $partial -Destination $final -ErrorAction Stop
    [ordered]@{ backupFile=$final; bytes=(Get-Item -LiteralPath $final).Length
        sha256=(Get-FileHash -LiteralPath $final -Algorithm SHA256).Hash; restoreVerified=$false; liveTrading=$false } | ConvertTo-Json
    return
}
if (-not $ExpectedMySQLDataDir) { throw 'Provide the separate Oracle MySQL data directory using -ExpectedMySQLDataDir.' }
$expected=Normalize-LocalPath $ExpectedMySQLDataDir
if ((Is-Within $expected $oldData) -or (Is-Within $oldData $expected) -or
    (Is-Within $expected $webroot) -or (Is-Within $expected $checkout)) {
    throw 'Separate MySQL data directory must not overlap MariaDB, the web root, or ACTS.'
}
if ($Mode -eq 'InitializeACTS') {
    if ($ConfirmInitialize -cne 'INITIALIZE ACTS') { throw 'Explicit confirmation required: -ConfirmInitialize "INITIALIZE ACTS".' }
    if (-not $BackupFile -or $BackupSha256 -notmatch '^[A-Fa-f0-9]{64}$') { throw 'Provide the existing MariaDB backup file and recorded SHA256.' }
    $backup=Normalize-LocalPath $BackupFile
    if ((Is-Within $backup $webroot) -or (Is-Within $backup $checkout) -or
        [IO.Path]::GetExtension($backup) -ine '.sql' -or -not (Test-Path -LiteralPath $backup -PathType Leaf)) { throw 'Use a private existing SQL backup.' }
    $item=Get-Item -LiteralPath $backup
    if ($item.Length -le 0 -or ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -or
        (Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash -ine $BackupSha256) { throw 'Backup checksum or file check failed.' }
    Write-Host 'Backup file checksum matches. A restore test is separate; existing MariaDB will not be changed.'
}
if (-not (Test-Path -LiteralPath $php -PathType Leaf)) { throw 'XAMPP PHP executable missing.' }
if (-not $env:ACTS_DB_USER -or -not $env:ACTS_DB_PASSWORD -or $env:ACTS_DB_USER -ieq 'root') {
    throw 'Set dedicated ACTS_DB_USER and ACTS_DB_PASSWORD in this private PowerShell process first.'
}
# Never inherit an unrelated database target. Restore only process settings when completed.
$keys=@('ACTS_ENV','ACTS_DB_HOST','ACTS_DB_PORT','ACTS_DB_NAME','ACTS_DB_EXPECTED_DATA_DIR','ACTS_DB_REQUIRE_84')
$original=@{}
foreach ($key in $keys) { $original[$key]=[Environment]::GetEnvironmentVariable($key,'Process') }
try {
    $env:ACTS_ENV='local'; $env:ACTS_DB_HOST='127.0.0.1'; $env:ACTS_DB_PORT=[string]$MySQLPort
    $env:ACTS_DB_NAME=$Database; $env:ACTS_DB_EXPECTED_DATA_DIR=$expected; $env:ACTS_DB_REQUIRE_84='1'
    $out=@(& $php $verify --connection-only)
    if ($LASTEXITCODE -ne 0) { throw 'MySQL connection identity check failed; no migrations run.' }
    $out | Write-Output
    if ($Mode -eq 'VerifyMySQL') { return }
    & $php $migrate
    if ($LASTEXITCODE -ne 0) { throw 'Migration failed. Inspect the error before retrying.' }
    & $php $migrate
    if ($LASTEXITCODE -ne 0) { throw 'Migration rerun failed.' }
    & $php $verify
    if ($LASTEXITCODE -ne 0) { throw 'Local verification did not complete.' }
    Write-Output 'ACTS demo database verified. No services installed, no scheduler registered, live trading OFF.'
} finally {
    foreach ($key in $keys) { [Environment]::SetEnvironmentVariable($key,$original[$key],'Process') }
}
