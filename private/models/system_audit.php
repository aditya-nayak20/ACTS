<?php
declare(strict_types=1);
/* System-owned records. The service authorizes access before using this model. */
function SystemAudit($db, int $id): ?array
{
    if ($id<1) { return null; }
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT id,created,`by` AS actor,event_type,from_status,to_status
          FROM app_system_audit_event WHERE user=0 AND status=4 AND id=?',[$id])) ?: null;
}
function SystemAudits($db,array $filters): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,
        'SELECT id,created,`by` AS actor,event_type,from_status,to_status
          FROM app_system_audit_event WHERE user=0 AND status=4 ORDER BY id DESC LIMIT 50'),MYSQLI_ASSOC);
}
/* Only a typed risk transition reaches storage. No arbitrary text or request payload. */
function SystemAuditNew($db,array $fields): bool
{
    $actor=$fields['actor']??null; $to=$fields['to']??null;
    if (!is_int($actor)||$actor<1||!in_array($to,[0,1],true)) { return false; }
    mysqli_execute_query($db,'INSERT INTO app_system_audit_event
        (user,status,created,created_at,modified,modified_at,`by`,event_type,from_status,to_status)
        VALUES (0,4,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?)',
        [$actor,$to===1?'PAPER_RESUMED':'PAPER_PAUSED',1-$to,$to]);
    return mysqli_affected_rows($db)===1;
}
function SystemAuditUpdate($db,array $fields): bool { return false; }
function SystemAuditStat($db,int $id,int $status): bool { return false; }
