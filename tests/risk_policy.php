<?php
declare(strict_types=1);
require __DIR__ . '/../private/services/risk.php';

function verify_risk(bool $ok, string $reason): void
{
    if (!$ok) { fwrite(STDERR,$reason . PHP_EOL); exit(1); }
}
$intent = ['mode'=>'paper','quote'=>'INR','notional'=>'100.00'];
$snap = ['entries_open'=>true,'approved_version'=>true,'enabled_for_user'=>true,
    'market_state'=>'fresh','order_state_known'=>true,'quote'=>'INR',
    'paper_available'=>'120.00','estimated_fee'=>'1.00','order_limit'=>'100.00',
    'current_exposure'=>'20.00','exposure_limit'=>'120.00',
    'daily_realized_loss'=>'0.00','daily_loss_limit'=>'10.00'];
foreach ([
    [[], [], 'PAPER_CHECKS_PASSED'],
    [['mode'=>'live'], [], 'NON_PAPER_MODE'],
    [[], ['entries_open'=>false], 'STOPPED_OR_UNVERIFIED'],
    [[], ['approved_version'=>false], 'STRATEGY_UNAPPROVED_OR_DISABLED'],
    [[], ['enabled_for_user'=>false], 'STRATEGY_UNAPPROVED_OR_DISABLED'],
    [[], ['market_state'=>'stale'], 'MARKET_OR_ORDER_STATE_UNVERIFIED'],
    [[], ['order_state_known'=>false], 'MARKET_OR_ORDER_STATE_UNVERIFIED'],
    [[], ['quote'=>'USDT'], 'WRONG_CURRENCY'],
    [[], ['paper_available'=>null], 'MISSING_OR_INVALID_LIMITS'],
    [['notional'=>'0.00'], [], 'MISSING_OR_INVALID_LIMITS'],
    [['notional'=>'100.01'], [], 'ORDER_LIMIT'],
    [[], ['paper_available'=>'100.99'], 'INSUFFICIENT_PAPER_FUNDS'],
    [[], ['current_exposure'=>'20.01'], 'EXPOSURE_LIMIT'],
    [[], ['daily_realized_loss'=>'10.00'], 'DAILY_LOSS_LIMIT'],
] as [$intentPatch,$snapPatch,$expected]) {
    $got = acts_risk_evaluate(array_replace($intent,$intentPatch),array_replace($snap,$snapPatch));
    verify_risk($got['reason']===$expected && $got['execution_allowed']===false, 'Risk policy mismatch: '.$expected);
}
echo "PASS: risk rejects wrong mode, stop, stale data, missing limits, funds/exposure/loss; no executable result.\n";

if (($argv[1] ?? '') !== '--db') { exit; }
verify_risk(PHP_SAPI==='cli' && getenv('ACTS_ENV')==='test' &&
    preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',(string) getenv('ACTS_DB_NAME'))===1, 'Not a disposable test DB.');
require __DIR__ . '/../private/config/db.php';
$db = acts_app_db();
$r = mysqli_query($db, "SELECT id,email FROM app_user WHERE email IN ('a@example.invalid','c@example.invalid')");
$ids = array_column(mysqli_fetch_all($r, MYSQLI_ASSOC),'id','email');
$user = (int) ($ids['a@example.invalid'] ?? 0);
$admin = (int) ($ids['c@example.invalid'] ?? 0);
verify_risk($user>0 && $admin>0, 'Missing demo identities.');
verify_risk(acts_risk_preflight($db,$intent,$snap)['reason']==='STOPPED_OR_UNVERIFIED', 'Default pause ignored.');
verify_risk(!RiskControlStat($db,1,$user,0), 'Regular user reopened risk control.');
verify_risk(RiskControlStat($db,1,$admin,0), 'Admin could not resume paper checks.');
verify_risk(acts_risk_preflight($db,$intent,$snap)['reason']==='PAPER_CHECKS_PASSED', 'Approved open control not respected.');
verify_risk(!RiskControlStat($db,0,$user,1), 'Regular user could change risk control.');
verify_risk(RiskControlStat($db,0,$admin,1), 'Emergency stop failed.');
mysqli_close($db);
$db = acts_app_db();
$control = RiskControl($db,'paper_entries');
verify_risk((int) ($control['by'] ?? 0)===$admin && acts_risk_preflight($db,$intent,$snap)['reason']==='STOPPED_OR_UNVERIFIED',
    'Pause or actor did not persist across connections.');
mysqli_close($db);
echo "PASS: default pause, admin-only transition, persisted stop and recorded actor.\n";
