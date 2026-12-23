<?php
declare(strict_types=1);
require __DIR__.'/../private/services/master_trading_rules.php';
require __DIR__.'/../private/services/master_market_analysis.php';
function master_expect(bool $ok,string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$report=acts_master_rule_catalog();
master_expect($report['total']===150&&count($report['groups'])===13&&array_sum($report['counts'])===150&&
    $report['live']===false&&$report['execution_allowed']===false,'Rule inventory incomplete or unsafe.');
foreach ($report['groups'] as $group) {
    foreach ($group['rules'] as $rule) {
        if ($rule['evidence']==='') { continue; }
        foreach (explode('; ',$rule['evidence']) as $file) {
            master_expect(is_file(__DIR__.'/../'.$file),'Missing evidence: '.$file);
        }
    }
}
$now=1800000000000;$bars=[];
foreach ([100,102,104] as $i=>$close) {
    $bars[]=['open_time_ms'=>$now-(3-$i)*60000,'open'=>(string)$close,'high'=>(string)($close+1),
        'low'=>(string)($close-1),'close'=>(string)$close,'volume'=>'10'];
}
$s=['pair'=>'I-TEST_INR','interval'=>'1m','checked_ms'=>$now,'state'=>'fresh','gaps'=>0,
    'source'=>'CoinDCX public (stored closed candles)','candles'=>$bars];
$a=acts_master_market_analysis($s,2,50);
master_expect($a['state']==='ANALYSIS_ONLY'&&$a['metrics']['trend']==='UPTREND'&&$a['metrics']['simple_atr']===3.0&&
    $a['metrics']['prior_range_low']===99.0&&$a['metrics']['prior_range_high']===103.0&&
    $a['execution_allowed']===false&&$a['live']===false,'Incorrect preview or unsafe output.');
master_expect(acts_master_market_analysis($s,2,500)['metrics']['trend']==='SIDEWAYS','Input threshold ignored.');
$down=$s;
foreach ([104,102,100] as $i=>$close) {
    foreach (['open'=>$close,'high'=>$close+1,'low'=>$close-1,'close'=>$close] as $key=>$value) {
        $down['candles'][$i][$key]=(string)$value;
    }
}
master_expect(acts_master_market_analysis($down,2,50)['metrics']['trend']==='DOWNTREND','Downtrend not recognized.');
$bad=[];
$x=$s;$x['state']='stale';$bad[]=$x;
$x=$s;$x['gaps']=1;$bad[]=$x;
$x=$s;$x['candles'][1]['open_time_ms']-=60000;$bad[]=$x;
$x=$s;$x['checked_ms']+=180001;$bad[]=$x;
$x=$s;$x['candles'][2]['high']='1';$bad[]=$x;
$x=$s;$x['candles'][2]['volume']='-1';$bad[]=$x;
$x=$s;$x['candles'][2]['open_time_ms']=$now;$bad[]=$x;
$x=$s;$x['candles']=array_slice($bars,0,2);$bad[]=$x;
$x=$s;$x['source']='unknown';$bad[]=$x;
foreach ($bad as $input) {
    $result=acts_master_market_analysis($input,2,50);
    master_expect($result['state']==='REVIEW_REQUIRED'&&$result['metrics']===null&&
        $result['execution_allowed']===false&&$result['live']===false,'Unverified data accepted.');
}
master_expect(acts_master_market_analysis($s,1,50)['metrics']===null,'Invalid period accepted.');
master_expect(acts_master_market_analysis($s,2,0)['metrics']===null,'Invalid threshold accepted.');
echo "PASS: master rule register and fail-closed read-only analysis.\n";
