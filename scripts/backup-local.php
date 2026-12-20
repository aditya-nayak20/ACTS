<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/paper_readiness.php';
require __DIR__.'/../private/services/local_backup.php';
$flag=$argv[1]??'';
if ($argc>2 || !in_array($flag,['','--run'],true)) { fwrite(STDERR,"Usage: php scripts/backup-local.php [--run]\n"); exit(64); }
if ($flag==='') { echo "Preview only: local MySQL 8.0 demo backup; no connection or file created. Configure ACTS_MYSQLDUMP_PATH and use --run explicitly.\n"; exit(0); }
try {
    $env=getenv(); $options=acts_backup_options($env);
    $dump=$env['ACTS_MYSQLDUMP_PATH']??'';
    if (!is_string($dump) || !preg_match('~\A(?:[A-Za-z]:[\\\\/]|/)~',$dump) ||
        !in_array(strtolower(basename(str_replace('\\','/',$dump))),['mysqldump','mysqldump.exe'],true) || !is_file($dump)) {
        throw new RuntimeException('Set an absolute MySQL 8 mysqldump executable path.');
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db=mysqli_connect('127.0.0.1',$env['ACTS_DB_USER'],$env['ACTS_DB_PASSWORD'],$env['ACTS_DB_NAME'],(int)($env['ACTS_DB_PORT']??'3306'));
    try {
        $lock='acts_migrate_'.substr(hash('sha256',$env['ACTS_DB_NAME']),0,40);
        $locked=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
        if ((int)($locked[0]??0)!==1) { throw new RuntimeException('Migration or backup in progress.'); }
        $version=mysqli_fetch_row(mysqli_query($db,'SELECT VERSION()'))[0]??'';
        if (!acts_setup_mysql_supported($version) || acts_setup_migration_history($db)['state']!=='verified') {
            throw new RuntimeException('Verified MySQL 8.0 and current migrations required.');
        }
        // The consistent-read guarantee requires transactional tables.
        $row=mysqli_fetch_row(mysqli_query($db,"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND (engine IS NULL OR engine<>'InnoDB')"));
        if ((int)($row[0]??1)!==0) { throw new RuntimeException('Nontransactional tables are unsupported.'); }
    $base=PHP_OS_FAMILY==='Windows'?($env['LOCALAPPDATA']??''):($env['HOME']??'');
    if (!is_string($base) || $base==='' || !is_dir($base) || is_link($base)) { throw new RuntimeException('Private user directory unavailable.'); }
    $dir=$base.DIRECTORY_SEPARATOR.'ACTS-private-backups';
    $old=umask(0077);
    try { if (!is_dir($dir) && !mkdir($dir,0700)) { throw new RuntimeException('Backup folder unavailable.'); } }
    finally { umask($old); }
    $root=realpath(__DIR__.'/..'); $dirReal=realpath($dir);
    if (!$root || !$dirReal || is_link($dir) || str_starts_with(strtolower($dirReal.DIRECTORY_SEPARATOR),strtolower($root.DIRECTORY_SEPARATOR))) { throw new RuntimeException('Backups must remain outside the checkout.'); }
    if (DIRECTORY_SEPARATOR!=='\\' && !chmod($dirReal,0700)) { throw new RuntimeException('Backup folder permissions unavailable.'); }
    $file=acts_backup_create($dump,$options,$env['ACTS_DB_PASSWORD'],$dirReal);
    echo 'Private local demo backup created: '.$file.PHP_EOL;
    } finally { mysqli_close($db); }
} catch (Throwable $e) { fwrite(STDERR,"Backup not completed. Check private local configuration, MySQL and backup directory; no existing backup was overwritten.\n"); exit(1); }
