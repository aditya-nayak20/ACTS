<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' ||
    !preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string)getenv('ACTS_DB_NAME'))) { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/alerts.php';
function verify_alert(bool $ok,string $reason): void
{
    if (!$ok) { fwrite(STDERR,$reason . PHP_EOL); exit(1); }
}
$db=acts_app_db();
$r=mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid')");
$ids=array_column(mysqli_fetch_all($r,MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sb=['acts_user_id'=>$b];
$feed=acts_alerts_inbox($db,$sa);
verify_alert($a>0 && $b>0 && $feed!==null && $feed['paper_entries_paused']===true && count($feed['alerts'])===2,
    'Expected stopped state and exactly one alert per each of two demo fills.');
verify_alert(acts_alerts_inbox($db,[])===null && acts_alerts_inbox($db,$sb)['alerts']===[],'Guest or other user received inbox data.');
$id=(int)$feed['alerts'][0]['id'];
$order=(int)$feed['alerts'][0]['reference_id'];
verify_alert(!AlertNew($db,['owner'=>$b,'order'=>$order]),'Could create another owner’s order alert.');
verify_alert(!acts_alert_read($db,$sb,$id) && Alert($db,$id,$b)===null,'Cross-user alert access.');
verify_alert(acts_alert_read($db,$sa,$id) && (int)Alert($db,$id,$a)['status']===4,'Owner could not mark read.');
verify_alert(!acts_alert_read($db,$sa,$id),'Repeated mark-read unexpectedly wrote again.');
mysqli_close($db);
echo "PASS: one alert per simulated fill, current stop status, private inbox and owner-only mark read.\n";
