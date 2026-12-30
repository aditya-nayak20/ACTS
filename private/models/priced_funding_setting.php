<?php
declare(strict_types=1);
function PricedFundingSetting($db,int $owner,string $quote): ?array
{
    return mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT user,status,quote,opening_minor
        FROM app_priced_funding_setting WHERE user=? AND quote=?',[$owner,$quote]))?:null;
}
function PricedFundingSettings($db,int $owner): array
{
    return mysqli_fetch_all(mysqli_execute_query($db,'SELECT user,status,quote,opening_minor
        FROM app_priced_funding_setting WHERE user=? ORDER BY quote',[$owner]),MYSQLI_ASSOC);
}
function PricedFundingSettingNew($db,int $owner,string $quote,int $amount): bool
{
    if ($owner<1) { return false; }
    mysqli_execute_query($db,'INSERT INTO app_priced_funding_setting
        (user,status,created,created_at,modified,modified_at,`by`,quote,opening_minor)
        VALUES (?,1,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),?,?,?)',[$owner,$owner,$quote,$amount]);
    return mysqli_affected_rows($db)===1;
}
function PricedFundingSettingUpdate($db,int $owner,string $quote,int $amount): bool
{
    if ($owner<1) { return false; }
    mysqli_execute_query($db,'UPDATE app_priced_funding_setting SET opening_minor=?,
        modified=UTC_TIMESTAMP(),modified_at=UNIX_TIMESTAMP(),`by`=? WHERE user=? AND quote=? AND status=1',
        [$amount,$owner,$owner,$quote]);
    return true;
}
function PricedFundingSettingStat($db,int $owner,string $quote,int $status): bool { return false; }
