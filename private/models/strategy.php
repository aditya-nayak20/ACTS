<?php
declare(strict_types=1);

function Strategy($db, int $id, bool $lock=false): ?array
{
    $stmt = mysqli_prepare($db, 'SELECT id,strategy_key,version,title,quote_currency,status,version_max_notional,auto_paper_allowed,signal_rule,signal_min_move_bps FROM app_strategy WHERE id=? AND user=0' . ($lock ? ' FOR UPDATE' : ''));
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $r = mysqli_stmt_get_result($stmt);
    $row = mysqli_fetch_assoc($r);
    mysqli_free_result($r);
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

function Strategies($db, array $filters): array
{
    /* The service authorizes the reviewer view before invoking this model. */
    $condition = ($filters['reviewer'] ?? false) === true ? 'status IN (0,2,6,11)' : 'status=11';
    $sort=($filters['recent']??false)===true ? 'DESC' : 'ASC';
    $r = mysqli_query($db, "SELECT id,strategy_key,version,title,quote_currency,status,version_max_notional,auto_paper_allowed,signal_rule,signal_min_move_bps
        FROM app_strategy WHERE user=0 AND $condition ORDER BY id $sort LIMIT 100");
    $rows = mysqli_fetch_all($r, MYSQLI_ASSOC);
    mysqli_free_result($r);
    return $rows;
}

function StrategyNew($db,array $f): int
{
    $r=mysqli_execute_query($db,'SELECT version FROM app_strategy
        WHERE user=0 AND strategy_key=? AND quote_currency=? ORDER BY version DESC LIMIT 1 FOR UPDATE',
        [$f['key'],$f['quote']]);
    $latest=mysqli_fetch_assoc($r);
    if ($latest===null || (int)$latest['version']>=65535) { return 0; }
    mysqli_execute_query($db,'INSERT INTO app_strategy
        (user,status,created,created_at,modified,modified_at,`by`,strategy_key,version,title,quote_currency,version_max_notional,auto_paper_allowed,signal_rule,signal_min_move_bps)
        VALUES (0,2,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?,?,?)',
        [$f['actor'],$f['key'],(int)$latest['version']+1,$f['title'],$f['quote'],$f['limit'],($f['auto']??false) ? 1 : 0,$f['signal_rule']??'reversal',$f['signal_min_move_bps']??0]);
    return (int)mysqli_insert_id($db);
}
function StrategyUpdate($db, array $fields): bool { return false; }

function StrategyStat($db, int $id, int $status, int $actor): bool
{
    if ($actor < 1 || !in_array($status,[0,6,11],true)) { return false; }
    $stmt = mysqli_prepare($db, "UPDATE app_strategy s
        JOIN app_user u ON u.id=? AND u.user=u.id AND u.status=1 AND u.role='admin'
        JOIN app_role_permission rp ON rp.role=u.role AND rp.user=0 AND rp.status=1 AND rp.permission_key='strategy.review'
        SET s.status=?,s.`by`=u.id,s.modified=UTC_TIMESTAMP(),s.modified_at=UNIX_TIMESTAMP()
        WHERE s.id=? AND s.user=0 AND s.status=?");
    $from=$status===0 ? 11 : 2;
    mysqli_stmt_bind_param($stmt, 'iiii', $actor, $status, $id, $from);
    mysqli_stmt_execute($stmt);
    $ok = mysqli_stmt_affected_rows($stmt) === 1;
    mysqli_stmt_close($stmt);
    return $ok;
}
