<?php
declare(strict_types=1);
function PaperEquityEvidence($db,int $owner,string $quote,int $bucket): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT user,status,quote,bucket_ms,principal_minor,population_sha256,members_json,evidence_sha256
        FROM app_paper_equity_evidence WHERE user=? AND quote=? AND bucket_ms=?',[$owner,$quote,$bucket]))?:null;
}
function PaperEquityEvidences($db,int $owner,string $quote,int $after=0,int $limit=100): array
{
    if ($owner<1||!in_array($quote,['INR','USDT'],true)||$after<0||$limit<1||$limit>250) { throw new InvalidArgumentException('Invalid equity evidence page.'); }
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT e.user,e.status,e.quote,e.bucket_ms,e.principal_minor,
        e.population_sha256,e.members_json,e.evidence_sha256,s.status sample_status,s.wallet_set,s.wallet_count,s.equity_minor
        FROM app_paper_equity_evidence e LEFT JOIN app_paper_equity_snapshot s
        ON s.user=e.user AND s.quote=e.quote AND s.bucket_ms=e.bucket_ms
        WHERE e.user=? AND e.quote=? AND e.bucket_ms>? ORDER BY e.bucket_ms LIMIT '.$limit,[$owner,$quote,$after]),MYSQLI_ASSOC);
}
function PaperEquityEvidenceNew($db,int $owner,string $quote,array $v): bool
{
    mysqli_execute_query($db,'INSERT INTO app_paper_equity_evidence
        (user,status,created,created_at,modified,modified_at,`by`,quote,bucket_ms,principal_minor,population_sha256,members_json,evidence_sha256)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?,?,?,?,?)',
        [$owner,$owner,$quote,$v['bucket_ms'],$v['principal_minor'],$v['population_sha256'],$v['members_json'],$v['evidence_sha256']]);
    return mysqli_affected_rows($db)===1;
}
function PaperEquityEvidenceUpdate($db,array $f): bool { return false; }
function PaperEquityEvidenceStat($db,int $id,int $status): bool { return false; }
