<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/strategy.php';
require __DIR__ . '/../private/services/priced_paper.php';

function verify_builder(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_execute_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
$sa=['acts_user_id'=>$a]; $sc=['acts_user_id'=>$admin];
verify_builder(min($a,$admin)>0,'Missing fixture users.');
verify_builder(acts_strategy_create_version($db,$sa,'INR','No permission','12.00')===0 &&
    acts_strategy_create_version($db,$sc,'USD','Wrong currency','12.00')===0 &&
    acts_strategy_create_version($db,$sc,'USDT','Over demo cap','1000.01')===0 &&
    acts_strategy_create_version($db,$sc,'INR','Invalid precision','12.001')===0,'Invalid strategy accepted.');
$id=acts_strategy_create_version($db,$sc,'INR','Safer paper demo','12.00');
$row=Strategy($db,$id);
verify_builder($id>0 && (int)$row['status']===2 && (int)$row['version']===2 &&
    $row['version_max_notional']==='12.00' && $row['quote_currency']==='INR','Invalid version cap/status.');
verify_builder(!acts_strategy_action($db,$sa,'enable',$id,'12.00') &&
    !acts_strategy_action($db,$sa,'approve',$id) && acts_strategy_review_history($db,$sa,$id)===[],
    'Pending strategy, review or actor history leaked.');
verify_builder(acts_strategy_action($db,$sc,'approve',$id) && !acts_strategy_action($db,$sc,'approve',$id) &&
    !acts_strategy_action($db,$sa,'enable',$id,'12.01') && acts_strategy_action($db,$sa,'enable',$id,'12.00'),
    'Approval or user-side limit not enforced.');

$pair='I-BTC_INR'; $now=1800000000000;
$markets=[['pair'=>$pair,'status'=>'active','target_currency_short_name'=>'BTC','base_currency_short_name'=>'INR']];
$candle=['time'=>$now-60000,'open'=>'40000.00','high'=>'40000.00','low'=>'40000.00','close'=>'40000.00','volume'=>'1'];
$quote=static fn(string $k,array $q):array=>$k==='markets'?$markets:[$candle];
$k=static fn(int $v):string=>str_pad(dechex($v),32,'0',STR_PAD_LEFT);
verify_builder(RiskControlStat($db,1,$admin,0),'Could not resume paper fixtures.');
// In a disposable database, mimic inconsistent configuration and prove the runtime cap still wins.
mysqli_execute_query($db,"UPDATE app_user_strategy SET paper_max_notional=900 WHERE user=? AND strategy_id=?",[$a,$id]);
verify_builder(acts_paper_simulate($db,$sa,$id,'buy',2,$k(101))['reason']==='ORDER_LIMIT' &&
    acts_priced_paper_buy($db,$sa,$id,$pair,4,$k(102),$quote,$now)['reason']==='ORDER_LIMIT',
    'Stored user override bypassed version cap.');
verify_builder(acts_strategy_action($db,$sa,'enable',$id,'12.00'),'Could not restore fixture limit.');
$reserve=acts_priced_paper_trade($db,$sa,$id,$pair,1,$k(103),'buy',$quote,$now,reserve:true);
verify_builder(($reserve['accepted']??false) && $reserve['live']===false,'Valid version could not reserve paper demo.');
$r=(int)$reserve['id'];
verify_builder(!acts_strategy_action($db,$sa,'retire',$id) && acts_strategy_action($db,$sc,'retire',$id) &&
    !acts_strategy_action($db,$sc,'approve',$id) &&
    acts_priced_order_fill($db,$sa,$r,1,$k(104),$quote,$now)['reason']==='STRATEGY_UNAPPROVED_OR_DISABLED' &&
    acts_priced_order_cancel($db,$sa,$r),'Global disable failed or trapped a paper hold.');

$id2=acts_strategy_create_version($db,$sc,'INR','Rejected demo','3.00');
$row2=Strategy($db,$id2);
verify_builder($id2>0 && (int)$row2['version']===3 && acts_strategy_action($db,$sc,'reject',$id2) &&
    !acts_strategy_action($db,$sc,'approve',$id2),'Version sequence or rejection not enforced.');

$events=acts_strategy_review_history($db,$sc,$id);
$rejected=acts_strategy_review_history($db,$sc,$id2);
verify_builder(array_column($events,'action')===['disable','approve','create'] &&
    array_column($rejected,'action')===['reject','create'] && array_column($events,'by')===[$admin,$admin,$admin] &&
    (int)$events[0]['from_status']===11 && (int)$events[0]['to_status']===0 && $events[0]['created']!=='',
    'History lost actor, order, timing or status details.');
verify_builder(RiskControlStat($db,0,$admin,1),'Could not restore pause.');
mysqli_close($db);
echo "PASS: strategy versions, reviewer-only history, cap in both simulators, reject and global disable.\n";
