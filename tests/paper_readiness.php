<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_readiness.php';

function verify_setup(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user
    WHERE email IN ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
verify_setup(min($a,$admin)>0 && acts_paper_setup_readiness($db,['acts_user_id'=>$a])===null &&
    acts_paper_setup_readiness($db,[])===null,'Non-admin obtained setup details.');
$sa=['acts_user_id'=>$admin];
// The login smoke test removes admin.status.view to verify that revocation behaves immediately.
$before=mysqli_fetch_row(mysqli_query($db,"SELECT status FROM app_role_permission
    WHERE user=0 AND role='admin' AND permission_key='admin.status.view'"))[0];
mysqli_execute_query($db,"UPDATE app_role_permission SET status=1
    WHERE user=0 AND role='admin' AND permission_key='admin.status.view'");
putenv('ACTS_ENABLE_OPENROUTER'); putenv('ACTS_OPENROUTER_API_KEY'); putenv('ACTS_ENABLE_PAPER_AUTOMATION');
$s=acts_paper_setup_readiness($db,$sa);
verify_setup($s!==null && $s['php'] && $s['mysql'] && $s['migrations']['state']==='verified' &&
    $s['migrations']['expected']===$s['migrations']['applied'] && $s['migrations']['applied']>0 &&
    !$s['live'] && $s['paper']==='paused' && $s['openrouter']==='off' && !$s['auto_flag'],
    'Default readiness or paper boundaries were reported incorrectly.');

putenv('ACTS_ENABLE_OPENROUTER=1');
verify_setup(acts_paper_setup_readiness($db,$sa)['openrouter']==='key_missing','Missing key shown as configured.');
$fixtureKey='sk-or-v1-fake-readiness-fixture-not-a-live-key';
putenv('ACTS_OPENROUTER_API_KEY='.$fixtureKey); putenv('ACTS_ENABLE_PAPER_AUTOMATION=1');
$s=acts_paper_setup_readiness($db,$sa);
verify_setup($s['openrouter']==='configured_unverified' && $s['auto_flag'] &&
    !str_contains(json_encode($s,JSON_THROW_ON_ERROR),$fixtureKey),'Readiness leaked a secret or claimed an external API check.');
putenv('ACTS_ENABLE_OPENROUTER'); putenv('ACTS_OPENROUTER_API_KEY'); putenv('ACTS_ENABLE_PAPER_AUTOMATION');

$last=mysqli_fetch_assoc(mysqli_query($db,'SELECT id,checksum FROM app_migration ORDER BY id DESC LIMIT 1'));
mysqli_execute_query($db,'UPDATE app_migration SET checksum=? WHERE id=?',[str_repeat('0',64),(int)$last['id']]);
$broken=acts_paper_setup_readiness($db,$sa);
mysqli_execute_query($db,'UPDATE app_migration SET checksum=? WHERE id=?',[$last['checksum'],(int)$last['id']]);
verify_setup($broken['migrations']['state']==='mismatch' && $broken['paper']==='not_checked' &&
    $broken['worker']==='not_checked' && acts_setup_migration_history($db)['state']==='verified',
    'A checksum mismatch was treated as ready or changed recovery state.');
verify_setup(acts_setup_mysql_supported('8.0.40') && !acts_setup_mysql_supported('10.11.11-MariaDB') &&
    acts_setup_mysql_supported('8.4.0') && !acts_setup_mysql_supported('9.7.0'),'Unverified database engine/version was approved.');
mysqli_execute_query($db,"UPDATE app_role_permission SET status=?
    WHERE user=0 AND role='admin' AND permission_key='admin.status.view'",[(int)$before]);
mysqli_close($db);
echo "PASS: read-only setup status, admin isolation, migration mismatch, and credential-free provider state.\n";
