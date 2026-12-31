<?php
declare(strict_types=1);
require_once __DIR__.'/strategy_signal_rule.php';

// Only the three closes actually consumed by the deterministic rule. The
// normalized exact integer micros are the inputs, not recreated later from
// changing candles. No volume, pattern or trader strategy is inferred.
function acts_paper_decision_market(array $market):?array
{
    if(($market['interval']??null)!=='1m'||!is_int($market['fetched_at_ms']??null)||
        !in_array($market['data_state']??null,['fresh','stale','missing'],true)||!is_array($market['closed_candles']??null)||
        count($market['closed_candles'])>3){return null;}
    $closes=[];
    foreach($market['closed_candles'] as $c){
        if(!is_int($c['open_time_ms']??null)){return null;}
        $closes[]=['open_ms'=>$c['open_time_ms'],'close_micros'=>acts_priced_micros($c['close']??null)];
    }
    return ['source'=>'CoinDCX public','interval'=>'1m','observed_ms'=>$market['fetched_at_ms'],'data_state'=>$market['data_state'],'closes'=>$closes];
}
function acts_paper_decision_market_state(array $m):?string
{
    if(($m['source']??null)!=='CoinDCX public'||($m['interval']??null)!=='1m'||!is_int($m['observed_ms']??null)||
        $m['observed_ms']<1000000000000||!is_array($m['closes']??null)||!array_is_list($m['closes'])||count($m['closes'])>3){return null;}
    $last=null;$contiguous=true;$validClose=true;
    foreach($m['closes'] as $c){
        if(!is_array($c)||!is_int($c['open_ms']??null)||$c['open_ms']<1000000000000||$c['open_ms']+60000>$m['observed_ms']||
            ($last!==null&&$c['open_ms']>=$last)||!array_key_exists('close_micros',$c)){return null;}
        if($last!==null&&$last-$c['open_ms']!==60000){$contiguous=false;}
        if($c['close_micros']===null){$validClose=false;}
        elseif(!is_int($c['close_micros'])||$c['close_micros']<1||$c['close_micros']>99999999999999){return null;}
        $last=$c['open_ms'];
    }
    $state=$m['closes']===[]?'missing':($m['observed_ms']-($m['closes'][0]['open_ms']+60000)>120000?'stale':'fresh');
    if($state!==($m['data_state']??null)){return null;}
    return match(true){$state==='missing'=>'MISSING_CLOSED_CANDLES',$state==='stale'=>'STALE_CLOSED_CANDLE',
        count($m['closes'])!==3=>'INSUFFICIENT_CLOSED_CANDLES',!$contiguous=>'GAPPED_CLOSED_CANDLES',!$validClose=>'CLOSE_UNVERIFIED',
        default=>'THREE_FRESH_CONTIGUOUS_CLOSES'};
}
function acts_paper_decision_receipt(array $f):?array
{
    $x=$f['evidence']??null;if(!is_array($x)){return null;}
    $body=json_encode(['version'=>'paper_decision_evidence_v1','owner'=>$f['owner'],'plan'=>$f['plan'],'strategy'=>$f['strategy'],'pair'=>$f['pair'],
        'kind'=>$f['kind'],'bucket'=>$f['bucket'],'outcome'=>$f['outcome'],'reason'=>$f['reason'],'side'=>$f['side']??null,'fill'=>$f['fill']??null,
        'context'=>$x,'execution_authority'=>false],JSON_THROW_ON_ERROR);
    return strlen($body)<=8192?['body'=>$body,'sha'=>hash('sha256',$body)]:null;
}
function acts_paper_decision_verify(array $r,int $owner):?array
{
    $body=$r['decision_body']??null;$sha=$r['decision_sha256']??null;
    if(!is_string($body)||strlen($body)>8192||!is_string($sha)||!hash_equals($sha,hash('sha256',$body))){return null;}
    try{$x=json_decode($body,true,24,JSON_THROW_ON_ERROR);}catch(Throwable $e){return null;}
    if(($x['version']??null)!=='paper_decision_evidence_v1'||($x['owner']??null)!==$owner||($x['plan']??null)!==(int)$r['plan_id']||
        ($x['strategy']??null)!==(int)$r['strategy_id']||($x['pair']??null)!==$r['pair']||($x['kind']??null)!==$r['bucket_kind']||
        ($x['bucket']??null)!==(int)$r['bucket_ms']||($x['outcome']??null)!==$r['outcome']||($x['reason']??null)!==$r['reason']||
        ($x['side']??null)!==$r['side']||($x['fill']??null)!==($r['fill_id']===null?null:(int)$r['fill_id'])||
        ($x['execution_authority']??null)!==false||!is_array($c=$x['context']??null)||
        !in_array($c['mode']??null,['LOCAL_PAPER','TEST_FIXTURE_ONLY'],true)||!is_int($c['checked_at_ms']??null)||
        !in_array($c['feed_check']??null,['NOT_CHECKED','PASSED','AUTO_FEED_UNVERIFIED','AUTO_FEED_PAUSED'],true)||
        !is_bool($c['signal_evaluated']??null)||!in_array($c['signal_side']??null,[null,'buy','sell'],true)||
        !in_array($c['exit_override']??null,[null,'STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)){return null;}
    $m=$c['market']??null;$mState=$m===null?'NOT_RECORDED':acts_paper_decision_market_state($m);
    if($mState===null){return null;}
    $rule=$c['setup']??null;
    if($rule!==null&&(!is_array($rule)||($rule['id']??null)!==(int)$r['strategy_id']||!is_int($rule['version']??null)||
        !is_string($rule['title']??null)||!is_int($rule['status']??null)||!is_int($rule['auto_paper_allowed']??null))){return null;}
    if($c['signal_evaluated']){
        if($mState!=='THREE_FRESH_CONTIGUOUS_CLOSES'||$rule===null||acts_strategy_signal_rule($rule)===null||
            $rule['status']!==11||$rule['auto_paper_allowed']!==1||$c['feed_check']!=='PASSED'||
            $r['bucket_kind']!=='candle'||(int)$r['bucket_ms']!==$m['closes'][0]['open_ms']){return null;}
        $side=acts_strategy_signal_side($rule,$m['closes'][2]['close_micros'],$m['closes'][1]['close_micros'],$m['closes'][0]['close_micros']);
        if($side!==$c['signal_side']||($r['side']!==null&&$r['side']!==($c['exit_override']===null?$side:'sell'))){return null;}
    }elseif($c['signal_side']!==null||$c['exit_override']!==null){return null;}
    if($r['reason']==='NO_DEMO_SIGNAL'&&(!$c['signal_evaluated']||$c['signal_side']!==null||$c['exit_override']!==null)){return null;}
    if($r['outcome']==='fill'&&(!$c['signal_evaluated']||($c['settlement']['checks']??null)!=='PAPER_CHECKS_PASSED')){return null;}
    return ['context'=>$c,'data_check'=>$mState];
}
