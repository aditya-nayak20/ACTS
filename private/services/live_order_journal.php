<?php
declare(strict_types=1);
require_once __DIR__.'/live_order_contract.php';
require_once __DIR__.'/../models/live_order_intent.php';

require_once __DIR__.'/../models/live_order_event.php';

function acts_live_journal_owner_exists($db,int $owner): bool
{
    return (int)(mysqli_fetch_row(mysqli_execute_query($db,'SELECT COUNT(*) FROM app_user WHERE id=? AND user=id AND status=1',[$owner]))[0]??0)===1;
}

function acts_live_journal_stage($db,int $owner,array $intent): array
{
    if (!acts_live_journal_fixture_allowed($db) || $owner<1 || !acts_live_journal_owner_exists($db,$owner)) { throw new RuntimeException('Fixture journal only.'); }
    foreach (['client_order_id','market','side','total_quantity','price_per_unit'] as $name) {
        if (!is_string($intent[$name]??null)) { throw new InvalidArgumentException('Malformed intent.'); }
    }
    // Use the same exact contract as reconciliation; fake observation is not saved.
    $probe=$intent+['id'=>'1','order_type'=>'limit_order','status'=>'init','remaining_quantity'=>$intent['total_quantity'],'updated_at'=>1];
    if (acts_live_contract_observation($intent,$probe)===null) { throw new InvalidArgumentException('Unverified intent.'); }
    $key=$intent['client_order_id'];
    mysqli_begin_transaction($db);
    try {
        $created=false;
        try { LiveOrderIntentNew($db,$owner,$intent); $created=true; }
        catch (mysqli_sql_exception $e) { if ($e->getCode()!==1062) { throw $e; } }
        $row=LiveOrderIntent($db,$owner,$key,true);
        if ($row===null) { throw new RuntimeException('Client order ID unavailable.'); }
        foreach (['market','side','total_quantity','price_per_unit'] as $name) {
            if ($row[$name]!==$intent[$name]) { throw new RuntimeException('Client order ID already tied to another intent.'); }
        }
        if ($created && !LiveOrderEventNew($db,$owner,(int)$row['id'],0,'DRAFT',null)) {
            throw new RuntimeException('Could not record journal event.');
        }
        mysqli_commit($db);
        return ['id'=>(int)$row['id'],'state'=>$row['recovery_state'],'execution_allowed'=>false,'retry_allowed'=>false];
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}

function acts_live_journal_observe($db,int $owner,string $client,?array $fixture): array
{
    if (!acts_live_journal_fixture_allowed($db) || $owner<1 || !acts_live_contract_client_id($client)) {
        throw new RuntimeException('Fixture journal only.');
    }
    mysqli_begin_transaction($db);
    try {
        $row=LiveOrderIntent($db,$owner,$client,true);
        if ($row===null) { throw new RuntimeException('Intent unavailable.'); }
        $previous=$row['observation_json']===null?null:json_decode($row['observation_json'],true,16,JSON_THROW_ON_ERROR);
        if ($previous!==null && !is_array($previous)) { throw new RuntimeException('Unverified journal record.'); }
        $r=acts_live_contract_reconcile($row,$previous,$fixture);
        $same=$row['recovery_state']===$r['state'] && $previous===$r['observation'];
        if (!$same) {
            $json=$r['observation']===null?null:json_encode($r['observation'],JSON_THROW_ON_ERROR);
            if (!LiveOrderIntentUpdate($db,$owner,$client,(int)$row['revision'],$r['state'],$json) ||
                !LiveOrderEventNew($db,$owner,(int)$row['id'],(int)$row['revision']+1,$r['state'],$json)) {
                throw new RuntimeException('Journal transition could not be saved.');
            }
        }
        mysqli_commit($db);
        return ['state'=>$r['state'],'execution_allowed'=>false,'retry_allowed'=>false,
            'revision'=>(int)$row['revision']+($same?0:1)];
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}
