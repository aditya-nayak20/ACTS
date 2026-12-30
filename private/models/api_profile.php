<?php
declare(strict_types=1);

function ApiProfile($db,string $provider): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,
        'SELECT id,provider,status,encrypted_credentials,profile_revision FROM app_api_profile WHERE user=0 AND provider=?',
        [$provider])) ?: null;
}
function ApiProfiles($db,array $filter=[]): array
{
    if ($filter!==[]) { return []; }
    return mysqli_fetch_all(mysqli_query($db,'SELECT provider,status,modified FROM app_api_profile WHERE user=0 ORDER BY provider'),MYSQLI_ASSOC);
}
function ApiProfileNew($db,array $f): bool
{
    mysqli_execute_query($db,'INSERT INTO app_api_profile (user,status,created,created_at,modified,modified_at,`by`,provider,encrypted_credentials)
        VALUES (0,0,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?)',
        [$f['actor'],$f['provider'],$f['sealed']]);
    return mysqli_affected_rows($db)===1;
}
function ApiProfileUpdate($db,array $f): bool
{
    // Replacing credentials always disables the profile until explicitly enabled.
    mysqli_execute_query($db,'UPDATE app_api_profile SET status=0,profile_revision=profile_revision+1,encrypted_credentials=?,`by`=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()
        WHERE user=0 AND provider=?',[$f['sealed'],$f['actor'],$f['provider']]);
    return mysqli_affected_rows($db)===1;
}
function ApiProfileStat($db,string $provider,int $status,int $actor,string $expected): bool
{
    if (!in_array($status,[0,1],true)) { return false; }
    mysqli_execute_query($db,'UPDATE app_api_profile SET status=?,profile_revision=profile_revision+1,`by`=?,modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP()
        WHERE user=0 AND provider=? AND encrypted_credentials=? AND status IN (0,1)',[$status,$actor,$provider,$expected]);
    return mysqli_affected_rows($db)===1;
}
