<?php
declare(strict_types=1);
function DemoExchangeOrder($db,int $owner,string $provider,string $client): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT * FROM app_demo_exchange_order WHERE user=? AND provider=? AND client_id=? AND status=1',
        [$owner,$provider,$client])) ?: null;
}
function DemoExchangeOrders($db,int $owner,string $provider): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT provider,client_id,symbol,side,quantity,limit_price,filled_quantity,state,exchange_state,modified
        FROM app_demo_exchange_order WHERE user=? AND provider=? AND status=1 ORDER BY id DESC LIMIT 100',[$owner,$provider]),MYSQLI_ASSOC);
}
function DemoExchangeOrderNew($db,int $owner,string $provider,string $digest,array $f,?array $instrument=null,?array $sellEvidence=null,?array $protection=null,?array $creation=null): bool
{
    mysqli_execute_query($db,"INSERT INTO app_demo_exchange_order
        (user,status,created,created_at,modified,modified_at,`by`,provider,key_digest,client_id,symbol,side,quantity,limit_price,instrument_evidence_id,instrument_evidence_sha256,sell_admission_body,sell_admission_sha256,protection_rule_body,protection_rule_sha256,creation_scope_body,creation_scope_sha256,creation_transport_mode)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
        [$owner,$owner,$provider,$digest,$f['client_id'],$f['symbol'],$f['side'],$f['quantity'],$f['limit_price'],$instrument['id']??null,$instrument['evidence_sha256']??null,$sellEvidence['body']??null,$sellEvidence['sha']??null,$protection['body']??null,$protection['sha']??null,$creation['body']??null,$creation['sha']??null,$creation['mode']??null]);
    return mysqli_affected_rows($db)===1;
}
function DemoExchangeOrderUpdate($db,array $row,array $state): bool
{
    if (!in_array($state['state']??null,['UNKNOWN','ACKNOWLEDGED','OPEN','TERMINAL'],true)||$row['state']==='TERMINAL') { return false; }
    mysqli_execute_query($db,'UPDATE app_demo_exchange_order SET state=?,exchange_id=COALESCE(?,exchange_id),
        exchange_state=COALESCE(?,exchange_state),filled_quantity=COALESCE(?,filled_quantity),revision=revision+1,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP() WHERE id=? AND user=? AND revision=? AND status=1',
        [$state['state'],$state['exchange_id']??null,$state['exchange_state']??null,$state['filled_quantity']??null,$row['id'],$row['user'],$row['revision']]);
    return mysqli_affected_rows($db)===1;
}
function DemoExchangeOrderStat($db,int $id,int $status): bool { return false; }
