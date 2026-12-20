<?php
declare(strict_types=1);
require __DIR__.'/../private/services/local_backup.php';
function backup_assert(bool $ok): void { if (!$ok) { throw new RuntimeException('Backup assertion failed.'); } }
$env=['ACTS_ENV'=>'local','ACTS_DB_NAME'=>'acts_dev_ci','ACTS_DB_USER'=>'acts_ci','ACTS_DB_PASSWORD'=>'synthetic-secret'];
$args=acts_backup_options($env);
backup_assert($args[0]==='--no-defaults' && in_array('--single-transaction',$args,true) && !str_contains(implode(' ',$args),'synthetic-secret'));
foreach (['ACTS_ENV'=>'test','ACTS_DB_NAME'=>'production','ACTS_DB_HOST'=>'example.com','ACTS_DB_USER'=>'root','ACTS_DB_PORT'=>'-1','ACTS_DB_PASSWORD'=>''] as $key=>$bad) {
    $rejected=false; try { acts_backup_options(array_replace($env,[$key=>$bad])); } catch (InvalidArgumentException $e) { $rejected=true; }
    backup_assert($rejected);
}
$dir=sys_get_temp_dir().DIRECTORY_SEPARATOR.'acts-backup-test-'.bin2hex(random_bytes(6));
mkdir($dir,0700);
try {
    putenv('ACTS_OPENROUTER_API_KEY=synthetic-unrelated-key');
    $fixture=['-r','if (getenv("MYSQL_PWD")!=="synthetic-secret" || getenv("ACTS_OPENROUTER_API_KEY")!==false){exit(1);} fwrite(STDERR,"synthetic-secret"); echo "demo fixture";'];
    $one=acts_backup_create(PHP_BINARY,$fixture,'synthetic-secret',$dir);
    $two=acts_backup_create(PHP_BINARY,$fixture,'synthetic-secret',$dir);
    backup_assert($one!==$two && basename($one)===$one && file_get_contents($dir.DIRECTORY_SEPARATOR.$one)==='demo fixture');
    $rejected=false; try { acts_backup_create(PHP_BINARY,['-r','echo "partial"; exit(1);'],'synthetic-secret',$dir); } catch (RuntimeException $e) { $rejected=true; }
    backup_assert($rejected && count(glob($dir.DIRECTORY_SEPARATOR.'*'))===2);
    echo "PASS: local-only backup configuration, no credential arguments, exclusive publication and failed dump cleanup.\n";
} finally { putenv('ACTS_OPENROUTER_API_KEY'); foreach (glob($dir.DIRECTORY_SEPARATOR.'*') as $f) { unlink($f); } rmdir($dir); }
