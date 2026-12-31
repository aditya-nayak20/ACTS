<?php
declare(strict_types=1);
require_once __DIR__.'/demo_pilot.php';
require_once __DIR__.'/demo_pnl.php';
require_once __DIR__.'/demo_reconciliation_queue.php';
require_once __DIR__.'/live_demo_account_evidence.php';

/* Live readiness is an observation of saved sandbox journals, never permission.
 * Only complete consecutive UTC days count; duplicates cannot inflate duration. */
function acts_live_demo_window(array $days):array
{
    $longest=0;$run=0;$complete=0;$prior=null;$valid=count($days)<=15&&array_is_list($days);
    foreach($days as $day){
        $date=$day['date']??null;
        $parsed=is_string($date)&&preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$date)?DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC')):false;
        if(!$parsed||$parsed->format('Y-m-d')!==$date||($prior!==null&&$parsed<=$prior)){$valid=false;break;}
        if($prior!==null&&$prior->modify('+1 day')->format('Y-m-d')!==$date){$run=0;}
        $prior=$parsed;
        $dayComplete=($day['started_minutes']??null)===1440&&($day['finished_minutes']??null)===1440&&
            ($day['missing_finished_minutes']??null)===0&&($day['incomplete_runs']??null)===0&&($day['review_runs']??null)===0;
        if($dayComplete){$complete++;$run++;$longest=max($longest,$run);}else{$run=0;}
    }
    return ['valid'=>$valid,'complete_days'=>$valid?$complete:0,'longest_run'=>$valid?$longest:0,
        'review_required'=>true,'execution_allowed'=>false];
}

/* One read-only transaction; no credential unsealing, network, fills, migrations,
 * scheduler registration or enable actions. Account/plan identity is session scoped. */
function acts_live_demo_evidence($db,array $session):?array
{
    $owner=$session['acts_user_id']??null;
    if(!is_int($owner)||$owner<1||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try{
        if(!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){mysqli_rollback($db);return null;}
        $planCount=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_auto_plan WHERE user=? AND status=1',[$owner]))[0];
        $plans=mysqli_fetch_all(mysqli_execute_query($db,'SELECT id,provider,symbol FROM app_demo_auto_plan WHERE user=? AND status=1 ORDER BY id LIMIT 13',[$owner]),MYSQLI_ASSOC);
        $out=['state'=>'stored_demo_evidence_pending','providers'=>[],'over_capacity'=>$planCount>12,
            'external_requests'=>0,'execution_allowed'=>false,'live'=>false];
        $present=false;
        foreach(['binance_testnet','bybit_demo'] as $provider){
            $providerCount=(int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_demo_auto_plan WHERE user=? AND provider=? AND status=1',[$owner,$provider]))[0];
            $scope=array_values(array_filter($plans,static fn(array $p):bool=>$p['provider']===$provider));
            $open=(int)mysqli_fetch_row(mysqli_execute_query($db,"SELECT COUNT(*) FROM app_demo_exchange_order WHERE user=? AND provider=? AND status=1 AND state<>'TERMINAL'",[$owner,$provider]))[0];
            $backlog=acts_demo_reconciliation_backlog($db,$owner,$provider);
            $pnl=acts_demo_pnl_report($db,$session,$provider);
            $groups=$pnl['groups']??[];
            $matched=($pnl['state']??null)==='REPORT'&&$groups!==[];
            $roundTrip=false;
            foreach($groups as $group){
                if(($group['state']??null)!=='MATCHED_ACTS_FILLS_ONLY'){$matched=false;continue;}
                $disposed=acts_demo_fill_units($group['disposed_quantity']??null);
                if($disposed!==null&&acts_live_u($disposed)!=='0'){$roundTrip=true;}
            }
            $windows=[];$allComplete=$scope!==[]&&!$out['over_capacity'];
            foreach($scope as $p){
                $report=acts_demo_pilot_report($db,$session,(int)$p['id']);
                $historical=acts_live_demo_window($report['daily']??[]);
                $currentDays=array_map(static function(array $d):array{
                    return array_replace($d,['started_minutes'=>$d['current_started_minutes'],'finished_minutes'=>$d['current_finished_minutes'],
                        'missing_finished_minutes'=>1440-$d['current_finished_minutes'],
                        'review_runs'=>$d['review_runs']+$d['current_scope_review_runs']+$d['other_or_unattested_runs']]);
                },$report['daily']??[]);
                $window=acts_live_demo_window($currentDays);
                // Even matched TEST fixture logs are never actual local coverage.
                if(($report['current_scope_mode']??null)!=='LOCAL_SCHEDULER'){$window=acts_live_demo_window([]);}
                if(!$window['valid']||$window['longest_run']<10){$allComplete=false;}
                $windows[]=['plan_id'=>(int)$p['id'],'symbol'=>$p['symbol'],'historical_complete_days'=>$historical['complete_days'],
                    'historical_longest_run'=>$historical['longest_run'],'scope_mode'=>$report['current_scope_mode']??'UNATTESTED']+$window;
            }
            $account=acts_live_demo_account_evidence($db,$session,$provider,$scope);
            $block=[];
            if($out['over_capacity']){$block[]='PLAN_CAPACITY_REVIEW';}
            if($providerCount===0){$block[]='NO_ENABLED_PLAN';}
            if(!$allComplete){$block[]='CURRENT_LOCAL_PLAN_PROFILE_PILOT_COVERAGE_REVIEW';}
            if($open>0){$block[]='UNRESOLVED_ORDER_REVIEW';}
            if($backlog['pending']>0){$block[]='TERMINAL_FILL_EVIDENCE_MISSING';}
            if(!$matched){$block[]='HISTORICAL_SAVED_PNL_EVIDENCE_INCOMPLETE';}
            if(!($account['actual_local_receipt_matched']??false)){$block[]='CURRENT_LOCAL_ACCOUNT_RECEIPT_HISTORY_REVIEW';}
            if(!($account['current_key_pnl_records_match']??false)){$block[]='CURRENT_ACCOUNT_PNL_EVIDENCE_INCOMPLETE';}
            if(!($account['current_key_disposal_present']??false)){$block[]='CURRENT_ACCOUNT_ENABLED_PAIR_DISPOSAL_REQUIRED';}
            if(!($account['current_revision_order_provenance_verified']??false)){$block[]='CURRENT_REVISION_ORDER_PROVENANCE_UNATTESTED';}
            if($block===[]){$present=true;}
            $state=$block===[]?'stored_demo_evidence_review_required':'demo_evidence_pending';
            if(getenv('ACTS_ENV')==='test'){$state='fixture_only_not_live_evidence';}
            $out['providers'][]=['provider'=>$provider,'state'=>$state,'enabled_plans'=>$providerCount,'plans'=>$windows,'plans_listed'=>count($scope),
                'unresolved_orders'=>$open,'terminal_fills_pending'=>$backlog['pending'],'pnl_records_match'=>$matched,
                'reconciled_disposal_present'=>$roundTrip,'current_account_evidence'=>$account,'blockers'=>$block,'execution_allowed'=>false];
        }
        if($present){$out['state']='stored_demo_evidence_review_required';}
        if(getenv('ACTS_ENV')==='test'){$out['state']='fixture_only_not_live_evidence';}
        mysqli_commit($db);
        return $out;
    }catch(Throwable $e){mysqli_rollback($db);throw $e;}
}
