<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('ACTS_ENV') !== 'test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/', (string) getenv('ACTS_DB_NAME'))) {
    exit(1);
}
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
function verify_strategy(bool $ok, string $reason): void
{
    if (!$ok) { fwrite(STDERR, $reason . "\n"); exit(1); }
}
$db = acts_app_db();
/* The HTTP smoke test provisions these three disposable identities before this test. */
$r = mysqli_query($db, "SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid','c@example.invalid')");
$ids = array_column(mysqli_fetch_all($r, MYSQLI_ASSOC),'id','email');
$a = ['acts_user_id'=>(int) ($ids['a@example.invalid'] ?? 0)];
$b = ['acts_user_id'=>(int) ($ids['b@example.invalid'] ?? 0)];
$c = ['acts_user_id'=>(int) ($ids['c@example.invalid'] ?? 0)];
$rows = Strategies($db,['reviewer'=>true]);
$id = (int) ($rows[0]['id'] ?? 0);
verify_strategy(min($a['acts_user_id'],$b['acts_user_id'],$c['acts_user_id'],$id)>0, 'Fixtures missing.');
verify_strategy(!acts_strategy_action($db,$a,'approve',$id), 'A user approved a strategy.');
verify_strategy(!acts_strategy_action($db,$a,'enable',$id,'250.00'), 'Pending strategy enabled.');
verify_strategy(acts_strategy_action($db,$c,'approve',$id), 'Admin approval failed.');
verify_strategy(!acts_strategy_action($db,$c,'reject',$id), 'Already reviewed version overwritten.');
verify_strategy(!acts_strategy_action($db,$a,'enable',$id,'0.00'), 'Zero limit accepted.');
verify_strategy(acts_strategy_action($db,$a,'enable',$id,'250.00'), 'Approved paper strategy opt-in failed.');
$entry = UserStrategy($db,$id,$a['acts_user_id']);
verify_strategy(is_array($entry) && $entry['paper_max_notional']==='250.00' && (int)$entry['status']===1, 'Wrong paper limit or state.');
verify_strategy(UserStrategy($db,$id,$b['acts_user_id'])===null, 'Another user inherited the opt-in.');
verify_strategy(!acts_strategy_action($db,$b,'disable',$id), 'Another user disabled the opt-in.');
verify_strategy(acts_strategy_action($db,$a,'disable',$id), 'Owner could not disable.');
verify_strategy((int) (UserStrategy($db,$id,$a['acts_user_id'])['status'] ?? -1)===0, 'Disable did not persist.');
mysqli_close($db);
echo "PASS: admin-only review, pending denial, approved opt-in, per-user isolation and disable.\n";
