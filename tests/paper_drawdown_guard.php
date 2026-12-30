<?php
declare(strict_types=1);
require __DIR__.'/../private/services/paper_drawdown_guard.php';
function guard_expect(bool $ok,string $why): void { if (!$ok) { throw new RuntimeException($why); } }
$now=1800000000000;$a=str_repeat('a',64);$b=str_repeat('b',64);
$g=static fn(int $n,int $eq,int $first,int $last,string $hash):array=>[
    'wallet_count'=>$n,'peak_equity_minor'=>$eq,'first_bucket_ms'=>$first,'last_bucket_ms'=>$last,'wallet_set'=>$hash,'distinct_sets'=>1];
$c=static fn(int $n,int $eq,string $hash,int $t):array=>['wallet_count'=>$n,'equity_minor'=>$eq,'wallet_set'=>$hash,'bucket_ms'=>$t];
$history=[$g(1,12000,$now-120000,$now-60000,$a)];
$r=acts_paper_drawdown_guard_calculate($history,$c(1,11000,$a,$now),10000,1000,200,$now,false);
guard_expect($r['reason']==='DRAWDOWN_LIMIT_REACHED'&&$r['projected_drawdown_bps']===1000&&$r['peak_minor']===12000&&
    !$r['executable']&&!$r['live'],'Threshold equality and fee projection must block.');
$r=acts_paper_drawdown_guard_calculate($history,$c(1,11000,$a,$now),10000,1000,199,$now,false);
guard_expect($r['reason']==='DRAWDOWN_LIMIT_REACHED','Fractional basis points must round up.');
$r=acts_paper_drawdown_guard_calculate($history,$c(1,11001,$a,$now),10000,1000,198,$now,false);
guard_expect($r['reason']==='DRAWDOWN_CHECK_PASSED','Below-threshold test failed.');
$r=acts_paper_drawdown_guard_calculate($history,$c(2,21000,$b,$now),10000,1000,0,$now,false);
guard_expect($r['peak_minor']===22000&&$r['projected_drawdown_bps']===455,'New funded wallet erased prior absolute drawdown.');
$deep=[$g(1,30000,$now-60000*3000,$now-60000,$a)];
$r=acts_paper_drawdown_guard_calculate($deep,$c(1,20000,$a,$now),10000,1000,0,$now,false);
guard_expect($r['peak_minor']===30000&&$r['reason']==='DRAWDOWN_LIMIT_REACHED','Old peak was truncated.');
guard_expect(acts_paper_drawdown_guard_calculate([],$c(1,10000,$a,$now),10000,1000,10,$now,true)['reason']==='DRAWDOWN_CHECK_PASSED'&&
    acts_paper_drawdown_guard_calculate([],$c(1,10000,$a,$now),10000,1000,10,$now,false)['reason']==='DRAWDOWN_BASELINE_REQUIRED'&&
    acts_paper_drawdown_guard_calculate([],$c(1,9999,$a,$now),10000,1000,0,$now,true)['reason']==='DRAWDOWN_BASELINE_REQUIRED','Bootstrap must be verified pristine with exact principal.');
guard_expect(acts_paper_drawdown_guard_calculate($history,$c(1,11000,$a,$now-60000),10000,1000,0,$now,false)['reason']==='DRAWDOWN_CURRENT_EQUITY_UNVERIFIED'&&
    acts_paper_drawdown_guard_calculate($history,$c(1,11000,$b,$now),10000,1000,0,$now,false)['reason']==='DRAWDOWN_HISTORY_UNVERIFIED','Stale or changed population accepted.');
$bad=$history;$bad[0]['distinct_sets']=2;
guard_expect(acts_paper_drawdown_guard_calculate($bad,$c(1,11000,$a,$now),10000,1000,0,$now,false)['reason']==='DRAWDOWN_HISTORY_UNVERIFIED','Conflicting history accepted.');
guard_expect(acts_paper_drawdown_guard_calculate([$g(2,22000,$now-120000,$now-60000,$b)],$c(1,11000,$a,$now),10000,1000,0,$now,false)['reason']==='DRAWDOWN_HISTORY_UNVERIFIED','Portfolio shrink reset peak.');
guard_expect(acts_paper_drawdown_guard_calculate([$g(1,12000,$now-120000,$now-60000,$a),$g(2,22000,$now-60000,$now,$b)],$c(2,21000,$b,$now),10000,1000,0,$now,false)['reason']==='DRAWDOWN_HISTORY_UNVERIFIED','Overlapping funding populations accepted.');
echo "PASS: sampled drawdown guard math, prospective costs, funding changes, historic peak, bootstrap and invalid evidence.\n";
