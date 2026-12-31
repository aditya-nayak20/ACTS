<?php
declare(strict_types=1);
require_once __DIR__ . '/priced_paper.php';
require_once __DIR__ . '/auto_paper_exit.php';
require_once __DIR__ . '/strategy_signal_rule.php';
require_once __DIR__ . '/../models/strategy.php';

function acts_auto_paper_enable($db,array $session,int $id,string $pair,string $confirmation,bool $exitEnabled=false): bool
{
    $policy=acts_priced_market_policy($pair);
    if ($id<1 || $policy===null || $confirmation!=='ENABLE PAPER AUTO' ||
        !acts_can($db,$session,'strategy.enable')) { return false; }
    $owner=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        if (!acts_paper_lock_identity($db,$owner) || !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return false;
        }
        $r=mysqli_execute_query($db,"SELECT s.id FROM app_strategy s JOIN app_user_strategy us
            ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.auto_paper_allowed=1 AND s.strategy_key=?
                AND s.quote_currency=? FOR UPDATE",[$owner,$id,$policy['strategy'],$policy['quote']]);
        if (mysqli_fetch_assoc($r)===null ||
            !AutoPaperPlanNew($db,['owner'=>$owner,'strategy'=>$id,'pair'=>$pair,'exit_enabled'=>$exitEnabled])) {
            mysqli_rollback($db); return false;
        }
        mysqli_commit($db);
        return true;
    } catch (Throwable $e) { mysqli_rollback($db); return false; }
}

function acts_auto_paper_disable($db,array $session,int $id): bool
{
    if ($id<1 || !acts_can($db,$session,'strategy.enable')) { return false; }
    $owner=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        if (!acts_paper_lock_identity($db,$owner) || !acts_can($db,$session,'strategy.enable') ||
            !AutoPaperPlanStat($db,$id,0,$owner)) {
            mysqli_rollback($db); return false;
        }
        mysqli_commit($db);
        return true;
    } catch (Throwable $e) { mysqli_rollback($db); return false; }
}

function acts_auto_paper_signal(array $market,array $rule): ?array
{
    if (acts_strategy_signal_rule($rule)===null || ($market['data_state']??null)!=='fresh' || count($market['closed_candles']??[])!==3) { return null; }
    [$a,$b,$c]=$market['closed_candles'];
    $open=$a['open_time_ms'];
    if ($open-$b['open_time_ms']!==60000 || $b['open_time_ms']-$c['open_time_ms']!==60000) { return null; }
    [$latest,$middle,$oldest]=array_map('acts_priced_micros',[$a['close'],$b['close'],$c['close']]);
    if (in_array(null,[$latest,$middle,$oldest],true)) { return null; }
    $side=acts_strategy_signal_side($rule,$oldest,$middle,$latest);
    return ['side'=>$side,'candle'=>$open,'close'=>$latest];
}

function acts_auto_paper_tick($db,int $id,?callable $fixture=null,?int $fixtureNow=null): array
{
    $deny=static fn(string $reason):array=>['filled'=>false,'reason'=>$reason,'live'=>false];
    if (PHP_SAPI!=='cli' || getenv('ACTS_ENABLE_PAPER_AUTOMATION')!=='1' ||
        !in_array(getenv('ACTS_ENV'),['local','test'],true) ||
        (($fixture!==null || $fixtureNow!==null) && getenv('ACTS_ENV')!=='test')) { return $deny('AUTO_DISABLED'); }
    if ($id<1) { return $deny('AUTO_NOT_OPTED_IN'); }
    $dbName=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_paper_auto_'.substr(hash('sha256',$dbName.':'.$id),0,40);
    $r=mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]));
    if ((int)$r[0]!==1) { return $deny('AUTO_ALREADY_RUNNING'); }
    try {
        $plan=AutoPaperPlan($db,$id);
        if ($plan===null || (int)$plan['status']!==1) { return $deny('AUTO_NOT_OPTED_IN'); }
        $owner=(int)$plan['user']; $strategy=(int)$plan['strategy_id']; $session=['acts_user_id'=>$owner];
        $checkedAt=$fixtureNow ?? (int)floor(microtime(true)*1000);
        $pair=$plan['pair'];
        $decision=['mode'=>getenv('ACTS_ENV')==='test'?'TEST_FIXTURE_ONLY':'LOCAL_PAPER','checked_at_ms'=>$checkedAt,
            'feed_check'=>'NOT_CHECKED','market'=>null,'setup'=>null,'signal_evaluated'=>false,'signal_side'=>null,'exit_override'=>null];
        $log=static function(array $out,?int $candle=null,?string $side=null) use ($db,$id,$owner,$strategy,$pair,$checkedAt,&$decision): array {
            // Successful fills already have their journal row in the settlement transaction.
            try {
                if (!$out['filled']||$out['reason']==='ALREADY_SIMULATED') {
                    AutoPaperEventNew($db,['owner'=>$owner,'plan'=>$id,'strategy'=>$strategy,'pair'=>$pair,
                        'kind'=>$candle===null ? 'check' : 'candle',
                        'bucket'=>$candle??intdiv($checkedAt,60000)*60000,
                        'outcome'=>$out['reason']==='NO_DEMO_SIGNAL' ? 'no_signal' : 'no_trade',
                        'reason'=>$out['reason'],'side'=>$side,'evidence'=>$decision]);
                }
                AutoPaperPlanUpdate($db,['id'=>$id,'owner'=>$owner,'strategy'=>$strategy,'reason'=>$out['reason'],'candle'=>$candle]);
            } catch (Throwable $e) {
                // Do not report that a committed demo fill failed just because the status summary failed.
                $out['status_warning']='DECISION_STATUS_UPDATE_UNAVAILABLE';
            }
            return $out;
        };
        if (!acts_can($db,$session,'strategy.enable')) { return $log($deny('AUTO_NOT_AUTHORIZED')); }
        if ((int)(RiskControl($db,'paper_entries')['status']??0)!==1) { return $log($deny('PAPER_PAUSED')); }
        $feedBlock=acts_auto_feed_reason($db,$pair,$checkedAt);
        $decision['feed_check']=$feedBlock??'PASSED';
        if ($feedBlock!==null) { return $log($deny($feedBlock)); }
        try { $market=acts_market_candles($plan['pair'],'1m',3,$fixture,$fixtureNow); }
        catch (Throwable $e) { return $log($deny('MARKET_UNAVAILABLE')); }
        $decision['market']=acts_paper_decision_market($market);
        $version=Strategy($db,$strategy);
        if($version!==null){$decision['setup']=['id'=>(int)$version['id'],'version'=>(int)$version['version'],'title'=>$version['title'],
            'status'=>(int)$version['status'],'auto_paper_allowed'=>(int)$version['auto_paper_allowed'],
            'signal_rule'=>$version['signal_rule'],'signal_min_move_bps'=>(int)$version['signal_min_move_bps']];}
        if ($version===null || (int)$version['status']!==11 || (int)$version['auto_paper_allowed']!==1) {
            return $log($deny('STRATEGY_UNAPPROVED_OR_DISABLED'));
        }
        $rule=acts_strategy_signal_rule($version);
        if ($rule===null) { return $log($deny('AUTO_RULE_UNVERIFIED')); }
        $signal=acts_auto_paper_signal($market,$rule);
        if ($signal===null) { return $log($deny('MARKET_UNVERIFIED')); }
        $decision['signal_evaluated']=true;$decision['signal_side']=$signal['side'];
        $exit=null;
        if ((int)$plan['exit_enabled']===1) {
            $candidate=acts_auto_exit_candidate($db,$owner,$pair,$signal['close']);
            if ($candidate==='REVIEW_REQUIRED') { return $log($deny('AUTO_EXIT_POSITION_UNVERIFIED'),$signal['candle']); }
            if (in_array($candidate,['STOP_LOSS_THRESHOLD','TAKE_PROFIT_THRESHOLD'],true)) { $exit=$candidate; }
        }
        $decision['exit_override']=$exit;
        $side=$exit===null?$signal['side']:'sell';
        if ($side===null) { return $log($deny('NO_DEMO_SIGNAL'),$signal['candle']); }
        $key=substr(hash('sha256','acts:paper:auto:'.$id.':'.$signal['candle']),0,32);
        // If the verified drawdown BUY gate is enabled, record the current
        // funded equity before BUY evaluation. Never make an exit depend on
        // this optional capture. Pristine first activity needs no fake sample.
        if ($side==='buy') {
            require_once __DIR__.'/paper_drawdown_entry_gate.php';
            try {
                if (acts_drawdown_entry_gate_state($db)===1) {
                    acts_paper_capture_equity($db,$session,acts_priced_market_policy($pair)['quote'],$fixtureNow);
                }
            } catch(Throwable $e) { /* Actual settlement independently fails closed. */ }
        }
        $out=acts_priced_paper_trade($db,$session,$strategy,$plan['pair'],1,$key,$side,
            $fixture,$fixtureNow,auto:['id'=>$id,'candle'=>$signal['candle'],'close'=>$signal['close'],'exit'=>$exit,'rule'=>$rule,'decision'=>$decision]);
        return $log($out,$signal['candle'],$side);
    } finally {
        try { mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]); }
        catch (Throwable $ignored) { /* A terminated CLI connection also releases the lock. */ }
    }
}
