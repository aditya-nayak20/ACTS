<?php
declare(strict_types=1);
require_once __DIR__.'/priced_funding_identity.php';
require_once __DIR__.'/../models/priced_funding_setting.php';
require_once __DIR__.'/rbac.php';

function acts_priced_funding_ceiling(string $quote): ?int
{
    // Safety ceiling, not active opening cash. Active capital always comes from DB.
    return match($quote) {'INR'=>1000000,'USDT'=>100000,default=>null};
}
function acts_priced_funding_current($db,int $owner,string $quote): ?int
{
    $ceiling=acts_priced_funding_ceiling($quote);
    if ($owner<1||$ceiling===null) { return null; }
    $base=PricedFundingSetting($db,0,$quote);
    $limit=(int)($base['status']??0)===1?acts_priced_funding_int($base['opening_minor']??null,1,$ceiling):null;
    if ($limit===null) { return null; }
    $row=PricedFundingSetting($db,$owner,$quote);
    if ($row===null) { return $limit; }
    return (int)$row['status']===1?acts_priced_funding_int($row['opening_minor'],1,$limit):null;
}
function acts_priced_funding_save($db,array $session,string $quote,mixed $minor): bool
{
    $owner=$session['acts_user_id']??null;
    $ceiling=acts_priced_funding_ceiling($quote);
    if (!is_int($owner)||$owner<1||$ceiling===null||($amount=acts_priced_funding_int($minor,1,$ceiling))===null||
        !acts_can($db,$session,'strategy.enable')) { return false; }
    mysqli_begin_transaction($db);
    try {
        $control=mysqli_fetch_assoc(mysqli_query($db,"SELECT status FROM app_risk_control WHERE user=0 AND control_key='paper_entries' FOR UPDATE"));
        $identity=mysqli_fetch_assoc(mysqli_execute_query($db,'SELECT id FROM app_user WHERE id=? AND user=id AND status=1 FOR UPDATE',[$owner]));
        $base=PricedFundingSetting($db,0,$quote);
        $limit=(int)($base['status']??0)===1?acts_priced_funding_int($base['opening_minor']??null,1,$ceiling):null;
        if ((int)($control['status']??-1)!==0||$identity===null||$limit===null||$amount>$limit||
            !acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db);return false; }
        $row=PricedFundingSetting($db,$owner,$quote);
        if ($row!==null&&(int)$row['status']!==1) { mysqli_rollback($db);return false; }
        $ok=$row===null?PricedFundingSettingNew($db,$owner,$quote,$amount):PricedFundingSettingUpdate($db,$owner,$quote,$amount);
        if (!$ok||acts_priced_funding_current($db,$owner,$quote)!==$amount) { mysqli_rollback($db);return false; }
        mysqli_commit($db);return true;
    } catch(Throwable $e) { mysqli_rollback($db);return false; }
}
