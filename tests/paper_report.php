<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' || getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_daily.php';

function verify_report(bool $ok,string $message): void
{
    if (!$ok) { fwrite(STDERR,$message.PHP_EOL); exit(1); }
}
$db=acts_app_db();
$ids=array_column(mysqli_fetch_all(mysqli_query($db,"SELECT id,email FROM app_user WHERE email IN
    ('a@example.invalid','b@example.invalid','c@example.invalid')"),MYSQLI_ASSOC),'id','email');
$a=(int)($ids['a@example.invalid']??0); $b=(int)($ids['b@example.invalid']??0); $admin=(int)($ids['c@example.invalid']??0);
verify_report(min($a,$b,$admin)>0,'Fixture identities missing.');
$session=['acts_user_id'=>$a];
$inr=acts_paper_report($db,$session,['type'=>'fills','quote'=>'INR','user'=>$b]);
$usdt=acts_paper_report($db,$session,['type'=>'fills','quote'=>'USDT']);
$decisions=acts_paper_report($db,$session,['type'=>'decisions','quote'=>'ALL']);
$inrRows=array_slice($inr['lines'],1); $usdtRows=array_slice($usdt['lines'],1); $decRows=array_slice($decisions['lines'],1);
verify_report(count($inrRows)>0 && array_unique(array_column($inrRows,3))===['INR'] &&
    count($usdtRows)>0 && array_unique(array_column($usdtRows,3))===['USDT'] &&
    in_array('automatic_paper',array_column($inrRows,12),true) &&
    in_array('reserved_paper',array_column($inrRows,12),true),'Currency, source or account filter incorrect.');
verify_report(in_array('fill',array_column($decRows,8),true) && in_array('no_trade',array_column($decRows,8),true) &&
    in_array('PAPER_PAUSED',array_column($decRows,9),true),'Decision CSV lost relevant decisions or reasons.');
verify_report(count(acts_paper_report($db,['acts_user_id'=>$b],['user'=>$a])['lines'])===1 &&
    count(acts_paper_report($db,['acts_user_id'=>$admin],['type'=>'decisions','user'=>$a])['lines'])===1 &&
    acts_paper_report($db,[],[])===null,'Export leaked a different account’s data.');
$empty=acts_paper_report($db,$session,['from'=>'2001-01-01','to'=>'2001-01-01']);
verify_report(count($empty['lines'])===1,'UTC date filter ignored.');
foreach ([['quote'=>'USD'],['type'=>'all'],['from'=>'2026-02-31'],['from'=>['bad']],
           ['from'=>gmdate('Y-m-d',time()-32*86400),'to'=>gmdate('Y-m-d')]] as $input) {
    try { acts_paper_report($db,$session,$input); verify_report(false,'Invalid filter accepted.'); }
    catch (InvalidArgumentException $e) { /* Expected. */ }
}
verify_report(acts_report_text(' =1+1')==="' =1+1" && acts_report_text('INR')==='INR',
    'CSV text was not protected from spreadsheet interpretation.');
$f=fopen('php://temp','w+b');
acts_paper_write_csv($f,$inr['lines']);
rewind($f);
verify_report(fgetcsv($f,0,',','"','')===$inr['lines'][0] &&
    fgetcsv($f,0,',','"','')===array_map('strval',$inrRows[0]),'CSV columns did not round-trip.');
fclose($f);
$day=acts_paper_daily($db,$session);
foreach (['INR','USDT'] as $quote) {
    $raw=acts_paper_report($db,$session,['type'=>'fills','quote'=>$quote,'from'=>$day['date'],'to'=>$day['date']]);
    $g=$day['groups'][$quote];
    verify_report($g['fills']===count($raw['lines'])-1 && $g['fills']===$g['manual']+$g['reserved']+$g['automatic'],
        'Daily fill count did not match CSV or double counted sources.');
}
verify_report(array_sum(array_column($day['groups'],'no_trade'))>0 &&
    array_sum(array_column($day['groups'],'decision_fill'))>0 &&
    array_sum(array_column(acts_paper_daily($db,['acts_user_id'=>$b])['groups'],'fills'))===0 &&
    array_sum(array_column(acts_paper_daily($db,$session,'2001-01-01')['groups'],'fills'))===0 &&
    acts_paper_daily($db,[])===null,'Daily summary lost decisions or leaked other users/dates.');
echo "PASS: daily activity totals match same-day CSV, isolate currencies and owners, and separate decisions.\n";
mysqli_close($db);
echo "PASS: paper CSV owner scope, UTC limits, currency selection, stable columns and spreadsheet-safe text.\n";
