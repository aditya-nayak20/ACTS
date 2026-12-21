<?php
declare(strict_types=1);
require_once __DIR__.'/risk.php';
require_once __DIR__.'/../models/live_risk_plan.php';
function acts_live_risk_plan_fields():array
{
    return ['max_order_minor','max_exposure_minor','max_daily_loss_minor','max_fee_minor','stop_loss_bps','take_profit_bps'];
}
function acts_live_risk_plan_validate(array $r):?array
{
    $v=[];
    foreach(acts_live_risk_plan_fields() as $k){
        $x=$r[$k]??null;
        if ((!is_int($x)&&!(is_string($x)&&preg_match('/\A[0-9]{1,11}\z/',$x))) || (int)$x<1||(int)$x>99999999999) {return null;}
        $v[$k]=(int)$x;
    }
    if($v['max_order_minor']>$v['max_exposure_minor']||$v['max_daily_loss_minor']>$v['max_exposure_minor']||
        $v['max_fee_minor']>=$v['max_order_minor']||$v['stop_loss_bps']>10000||$v['take_profit_bps']>10000){return null;}
    return $v;
}
function acts_live_risk_plan_view($db,array $session):?array
{
    if(!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return null;}
    $out=['INR'=>null,'USDT'=>null];
    foreach(LiveRiskPlans($db,$session['acts_user_id']) as $r){
        if(array_key_exists($r['quote'],$out)){
            $out[$r['quote']]=(int)$r['status']===0?acts_live_risk_plan_validate($r):null;
        }
    }return $out;
}
function acts_live_risk_plan_save($db,array $session,string $quote,array $form,string $confirm):bool
{
    if (!in_array(getenv('ACTS_ENV'),['local','test'],true)||!in_array($quote,['INR','USDT'],true)||
        $confirm!=='SAVE OFF DRAFT'||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){return false;}
    $v=[];foreach(acts_live_risk_plan_fields() as $k){$v[$k]=acts_risk_minor($form[$k]??null);}
    $v=acts_live_risk_plan_validate($v);if($v===null){return false;}
    $owner=$session['acts_user_id'];
    mysqli_begin_transaction($db);
    try{
        $identity=mysqli_fetch_assoc(mysqli_execute_query($db,"SELECT id FROM app_user WHERE id=? AND user=id AND role='admin' AND status=1 FOR UPDATE",[$owner]));
        if($identity===null||!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')){mysqli_rollback($db);return false;}
        $prior=LiveRiskPlan($db,$owner,$quote);
        $ok=$prior===null?LiveRiskPlanNew($db,$owner,$quote,$v):((int)$prior['status']===0&&LiveRiskPlanUpdate($db,$owner,$quote,$v));
        if(!$ok){mysqli_rollback($db);return false;}
        mysqli_commit($db);return true;
    }catch(Throwable $e){mysqli_rollback($db);return false;}
}
