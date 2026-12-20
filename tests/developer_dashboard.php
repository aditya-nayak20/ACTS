<?php
declare(strict_types=1);
require __DIR__.'/../private/services/developer_dashboard.php';
function dev_expect(bool $test,string $name): void
{
    if (!$test) { throw new RuntimeException($name); }
}
$names=['20261220_001_create_market.sql','20261220_002_add_market_source.sql'];
foreach (['verified','pending','mismatch','unavailable'] as $state) {
    $applied=$state==='verified'?2:1;
    $rows=acts_developer_migration_rows($names,['state'=>$state,'applied'=>$applied,'expected'=>2]);
    dev_expect($rows[0]['state']==='Verified applied','verified prefix omitted');
    $expected=match($state) {'verified'=>'Verified applied','pending'=>'Pending','mismatch'=>'Review required',default=>'Not verified'};
    dev_expect($rows[1]['state']===$expected,'unexpected remainder status: '.$state);
}
$failed=false;
try { acts_developer_migration_rows($names,['state'=>'verified','applied'=>3,'expected'=>2]); }
catch (RuntimeException $e) { $failed=true; }
dev_expect($failed,'invalid inventory accepted');
echo "PASS: developer migration inventory distinguishes verified, pending and mismatch statuses.\n";
