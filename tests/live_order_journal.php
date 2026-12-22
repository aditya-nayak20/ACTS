<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/live_order_journal.php';
require_once __DIR__.'/../private/services/live_journal_review.php';
function journal_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','b@example.invalid')"),MYSQLI_ASSOC),'id','email');
$owner=(int)($ids['a@example.invalid']??0); $other=(int)($ids['b@example.invalid']??0);
journal_expect($owner>0&&$other>0&&$owner!==$other,'Fixture users missing.');
$intent=['client_order_id'=>'acts-'.bin2hex(random_bytes(16)),'market'=>'BTCUSDT','side'=>'buy',
    'total_quantity'=>'1.25','price_per_unit'=>'100.00'];
$key=$intent['client_order_id'];
$a=acts_live_journal_stage($db,$owner,$intent);
$b=acts_live_journal_stage($db,$owner,$intent);
journal_expect($a===$b && $a['state']==='DRAFT' && !$a['execution_allowed'] && count(LiveOrderEvents($db,$owner,$a['id']))===1,'Intent replay duplicated or enabled execution.');
foreach ([[$other,$intent],[$owner,array_replace($intent,['side'=>'sell'])]] as [$who,$change]) {
    $denied=false;try { acts_live_journal_stage($db,$who,$change); } catch (RuntimeException $e) { $denied=true; }
    journal_expect($denied,'Duplicate identity reused for another owner or order.');
}
journal_expect(LiveOrderIntent($db,$other,$key)===null && LiveOrderEvents($db,$other,$a['id'])===[],'Cross-owner read.');
$denied=false;try { acts_live_journal_observe($db,$other,$key,null); } catch (RuntimeException $e) { $denied=true; }
journal_expect($denied,'Other owner altered journal.');
$unknown=acts_live_journal_observe($db,$owner,$key,null);
journal_expect($unknown['state']==='REVIEW_REQUIRED' && !$unknown['retry_allowed'],'Unknown result authorized retry.');
mysqli_close($db);
$db=acts_app_db();
journal_expect(LiveOrderIntent($db,$owner,$key)['recovery_state']==='REVIEW_REQUIRED' && LiveOrderEvent($db,$owner,$a['id'],1)['recovery_state']==='REVIEW_REQUIRED','Recovery state lost after reconnect.');
$open=$intent+['id'=>'123456','order_type'=>'limit_order','status'=>'open','remaining_quantity'=>'1.25','updated_at'=>1000];
$r=acts_live_journal_observe($db,$owner,$key,$open);
journal_expect($r['state']==='EXCHANGE_OPEN' && acts_live_journal_observe($db,$owner,$key,$open)===$r,'Duplicate observation changed revision.');
$partial=array_replace($open,['status'=>'partially_filled','remaining_quantity'=>'0.25','updated_at'=>1500]);
$pr=acts_live_journal_observe($db,$owner,$key,$partial);
journal_expect($pr['state']==='EXCHANGE_OPEN'&&!$pr['retry_allowed'],'Partial fill not retained.');
$fill=array_replace($open,['status'=>'filled','remaining_quantity'=>'0','updated_at'=>2000]);
$r=acts_live_journal_observe($db,$owner,$key,$fill);
journal_expect($r['state']==='TERMINAL_NEEDS_LEDGER_REVIEW' && !$r['execution_allowed'],'Terminal order cleared safety review.');
journal_expect(!LiveOrderIntentStat($db,$owner,$key,$r['revision'],100),'Journal deletion accepted.');
$r=acts_live_journal_observe($db,$owner,$key,$open);
journal_expect($r['state']==='REVIEW_REQUIRED','Regressing response accepted.');
$events=LiveOrderEvents($db,$owner,$a['id']);
journal_expect(array_column($events,'recovery_state')===['REVIEW_REQUIRED','TERMINAL_NEEDS_LEDGER_REVIEW','EXCHANGE_OPEN','EXCHANGE_OPEN','REVIEW_REQUIRED','DRAFT'] &&
    array_map('intval',array_column($events,'revision'))===[5,4,3,2,1,0] &&
    !LiveOrderEventUpdate($db,[])&&!LiveOrderEventStat($db,1,100),'Append-only transition history incorrect.');
$saved=LiveOrderIntent($db,$owner,$key);
$history=mysqli_fetch_all(mysqli_execute_query($db,'SELECT * FROM app_live_order_event WHERE user=? AND intent_id=? ORDER BY revision',[$owner,$a['id']]),MYSQLI_ASSOC);
journal_expect(acts_live_review_history($saved,$history),'Valid fixture history flagged inconsistent.');
$bad=$history;unset($bad[2]);$bad=array_values($bad);
journal_expect(!acts_live_review_history($saved,$bad),'Missing revision accepted.');
$bad=$history;$bad[2]['user']=$other;
journal_expect(!acts_live_review_history($saved,$bad),'Wrong owner accepted.');
$bad=$history;$bad[2]['observation_json']='null';
journal_expect(!acts_live_review_history($saved,$bad),'Malformed observation accepted.');
$bad=$history;$bad[4]['observation_json']=$history[2]['observation_json'];
journal_expect(!acts_live_review_history($saved,$bad),'Tampered historical observation accepted.');
journal_expect(!acts_live_review_history(array_replace($saved,['revision'=>99]),$history),'Mismatched current snapshot accepted.');
$denied=false;putenv('ACTS_ENV=local');
try { acts_live_journal_observe($db,$owner,$key,$fill); } catch (RuntimeException $e) { $denied=true; }
journal_expect(!LiveOrderIntentUpdate($db,$owner,$key,$r['revision'],'REVIEW_REQUIRED',null) && !LiveOrderEventNew($db,$owner,$a['id'],6,'REVIEW_REQUIRED',null),'Direct model write outside fixture context.');
putenv('ACTS_ENV=test');
journal_expect($denied,'Fixture mutation allowed in local mode.');
mysqli_close($db);
echo "PASS: isolated order intent idempotency, ownership, restart recovery, terminal review and live lock.\n";
