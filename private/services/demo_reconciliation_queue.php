<?php
declare(strict_types=1);
require_once __DIR__.'/demo_fill_reconciliation.php';

// Read-only inventory of terminal, owned orders lacking active matched fill evidence.
// Includes old credential generations: they must not disappear from review.
function acts_demo_reconciliation_backlog($db,int $owner,string $provider,?string $digest=null):array
{
    if($owner<1||!acts_demo_provider($provider)){throw new InvalidArgumentException('Invalid queue scope.');}
    $sql="SELECT COUNT(*) AS pending, MIN(o.modified_at) AS oldest FROM app_demo_exchange_order o
        WHERE o.user=? AND o.provider=? AND o.status=1 AND o.state='TERMINAL'
        AND NOT EXISTS (SELECT 1 FROM app_demo_fill_reconciliation f WHERE f.user=o.user AND f.order_id=o.id AND f.status=1)";
    $args=[$owner,$provider];
    if($digest!==null){$sql.=' AND o.key_digest=?';$args[]=$digest;}
    $row=mysqli_fetch_assoc(mysqli_execute_query($db,$sql,$args));
    return ['pending'=>(int)$row['pending'],'oldest_terminal_epoch'=>$row['oldest']===null?null:(int)$row['oldest']];
}

// Only the hourly local CLI runs this; dashboard reads the backlog, never calls the exchange.
// Oldest first, bounded ten per provider per invocation; unresolved evidence stays visible.
function acts_demo_reconciliation_queue($db,array $session,string $provider,?callable $fixture=null):array
{
    $owner=$session['acts_user_id']??0;$env=getenv('ACTS_ENV');
    $result=['provider'=>$provider,'demo_only'=>true,'live'=>false,'submitted_orders'=>0,'attempted'=>0,'matched'=>0,'review'=>[]];
    if(PHP_SAPI!=='cli'||!is_int($owner)||$owner<1||!acts_demo_provider($provider)||
        !in_array($env,['local','test'],true)||($env==='test'&&$fixture===null)||($env==='local'&&$fixture!==null)||
        !acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')||
        getenv('ACTS_ENABLE_DEMO_EXCHANGES')!=='1'||acts_api_source()!=='database'){
        return $result+['state'=>'DISABLED_OR_DENIED'];
    }
    $name=(string)mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0];
    $lock='acts_demo_queue_'.substr(hash('sha256',$name.':'.$provider),0,40);
    if((int)mysqli_fetch_row(mysqli_execute_query($db,'SELECT GET_LOCK(?,0)',[$lock]))[0]!==1){return $result+['state'=>'BUSY'];}
    try{
        $before=acts_demo_reconciliation_backlog($db,$owner,$provider);
        $result['before']=$before;
        if($before['pending']===0){return $result+['state'=>'UP_TO_DATE','remaining'=>$before];}
        $keys=acts_api_credentials($provider);
        if($keys===null){return $result+['state'=>'DEMO_PROFILE_NOT_CONFIGURED','remaining'=>$before];}
        $digest=hash('sha256',$provider.':'.$keys['key']);
        $eligible=acts_demo_reconciliation_backlog($db,$owner,$provider,$digest);
        $result['other_credential_pending']=$before['pending']-$eligible['pending'];
        // Select only the current key generation. The per-order service independently rechecks it.
        $rows=mysqli_fetch_all(mysqli_execute_query($db,"SELECT o.client_id FROM app_demo_exchange_order o
            WHERE o.user=? AND o.provider=? AND o.key_digest=? AND o.status=1 AND o.state='TERMINAL'
            AND NOT EXISTS(SELECT 1 FROM app_demo_fill_reconciliation f WHERE f.user=o.user AND f.order_id=o.id AND f.status=1)
            ORDER BY o.modified_at,o.id LIMIT 10",[$owner,$provider,$digest]),MYSQLI_ASSOC);
        foreach($rows as $row){
            $result['attempted']++;
            $r=acts_demo_reconcile_fills($db,$session,$provider,$row['client_id'],$fixture);
            if($r['state']==='FILL_EVIDENCE_MATCHED'){$result['matched']++;}
            else{$result['review'][]=['client_id'=>$row['client_id'],'state'=>$r['state']];}
        }
        $remaining=acts_demo_reconciliation_backlog($db,$owner,$provider);
        // No silent drops or guessed fill totals. Any persistent oldest failures need manual review.
        return $result+['state'=>$remaining['pending']===0&&$result['review']===[]?'UP_TO_DATE':'REVIEW_REQUIRED',
            'remaining'=>$remaining,'bounded_limit'=>10];
    }catch(Throwable $e){return $result+['state'=>'REVIEW_REQUIRED'];}
    finally{try{mysqli_execute_query($db,'SELECT RELEASE_LOCK(?)',[$lock]);}catch(Throwable $ignored){}}
}
