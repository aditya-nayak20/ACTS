<?php
declare(strict_types=1);

function acts_backup_options(array $env): array
{
    $name=$env['ACTS_DB_NAME']??''; $host=$env['ACTS_DB_HOST']??'127.0.0.1';
    $user=$env['ACTS_DB_USER']??''; $port=$env['ACTS_DB_PORT']??'3306';
    if (($env['ACTS_ENV']??'')!=='local' || !is_string($name) || strlen($name)>64 ||
        !preg_match('/\Aacts_dev(?:_[a-z0-9_]+)?\z/',$name) || !in_array($host,['127.0.0.1','localhost'],true) ||
        !is_string($user) || $user==='' || strtolower($user)==='root' || str_contains($user,"\0") ||
        !is_string($port) || !ctype_digit($port) || (int)$port<1 || (int)$port>65535 ||
        !is_string($env['ACTS_DB_PASSWORD']??null) || $env['ACTS_DB_PASSWORD']==='') {
        throw new InvalidArgumentException('Local demo backup configuration is invalid.');
    }
    return ['--no-defaults','--protocol=TCP','--host=127.0.0.1','--port='.$port,'--user='.$user,
        '--single-transaction','--quick','--skip-lock-tables','--no-tablespaces','--set-gtid-purged=OFF',
        '--default-character-set=utf8mb4','--skip-add-drop-table','--skip-comments',$name];
}

/* Process arguments never contain the password. Dump output is only written to a private file;
 * provider diagnostics are discarded rather than risk printing credentials in scheduler logs. */
function acts_backup_create(string $dump,array $options,string $password,string $directory): string
{
    if (!is_file($dump) || !is_dir($directory) || is_link($directory)) { throw new RuntimeException('Backup path unavailable.'); }
    $stem='acts-demo-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(16));
    $tmp=$directory.DIRECTORY_SEPARATOR.$stem.'.partial';
    $final=$directory.DIRECTORY_SEPARATOR.$stem.'.sql';
    $old=umask(0077);
    try { $out=fopen($tmp,'xb'); } finally { umask($old); }
    if ($out===false) { throw new RuntimeException('Could not reserve unique backup file.'); }
    try {
        if (DIRECTORY_SEPARATOR!=='\\' && !chmod($tmp,0600)) { throw new RuntimeException('Could not restrict backup file.'); }
        $child=[];
        // Only OS loader/temp essentials plus the one MySQL secret; don't forward other app credentials.
        foreach (['SystemRoot','WINDIR','TEMP','TMP','PATH','COMSPEC','PATHEXT','HOME','USERPROFILE','APPDATA','LOCALAPPDATA','LANG','LC_ALL'] as $name) {
            $value=getenv($name); if (is_string($value)) { $child[$name]=$value; }
        }
        $child['MYSQL_PWD']=$password;
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
        $process=@proc_open(array_merge([$dump],$options),[0=>['file',$null,'r'],1=>$out,2=>['file',$null,'w']],$pipes,null,$child,['bypass_shell'=>true]);
        unset($child,$password);
        if (!is_resource($process)) { throw new RuntimeException('MySQL dump process unavailable.'); }
        $exit=proc_close($process);
        fflush($out);
        if ($exit!==0 || (fstat($out)['size']??0)<1) { throw new RuntimeException('MySQL dump failed.'); }
        fclose($out); $out=null;
        // Exclusive hard link: never overwrite an existing backup, even on a collision.
        if (!@link($tmp,$final)) { throw new RuntimeException('Backup filesystem cannot safely publish the file.'); }
        return basename($final);
    } finally {
        if (is_resource($out)) { fclose($out); }
        if (is_file($tmp)) { @unlink($tmp); }
    }
}
