<?php
declare(strict_types=1);
require_once __DIR__ . '/risk.php';
require_once __DIR__ . '/../models/paper.php';
require_once __DIR__ . '/../models/alert.php';
require_once __DIR__ . '/paper_reconcile.php';
require_once __DIR__ . '/account_paper_risk.php';

function acts_demo_amount(int $v): string
{
    $sign = $v < 0 ? '-' : '';
    $v = abs($v);
    return $sign . intdiv($v,100) . '.' . str_pad((string)($v%100),2,'0',STR_PAD_LEFT);
}

function acts_paper_lock_identity($db, int $owner): bool
{
    $r = mysqli_execute_query($db,"SELECT id FROM app_user WHERE id=? AND user=id AND status=1
        AND role IN ('user','admin') FOR UPDATE",[$owner]);
    return mysqli_fetch_assoc($r) !== null;
}

/* The old fixed-value DEMO is a deterministic engineering fixture only.
 * Local ACTS trading uses the separately verified market-priced path. Existing
 * legacy records remain readable and are never deleted or silently converted. */
function acts_fixed_paper_fixture_context(mixed $env,mixed $name): bool
{
    return $env==='test'&&is_string($name)&&preg_match('/\Aacts_test(?:_[a-z0-9_]+)?\z/',$name)===1;
}
function acts_fixed_paper_fixture_enabled($db): bool
{
    $name=getenv('ACTS_DB_NAME');
    if (!acts_fixed_paper_fixture_context(getenv('ACTS_ENV'),$name)) { return false; }
    $actual=mysqli_fetch_row(mysqli_query($db,'SELECT DATABASE()'))[0]??null;
    return $name===$actual;
}

function acts_paper_open_wallet($db, array $session): bool
{
    if (!acts_fixed_paper_fixture_enabled($db)) { return false; }
    if (!acts_can($db,$session,'strategy.enable')) { return false; }
    $owner = $session['acts_user_id'];
    mysqli_begin_transaction($db);
    try {
        if (!acts_paper_lock_identity($db,$owner) || !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return false;
        }
        if (PaperWallet($db,$owner,true) === null) {
            PaperWalletNew($db,['owner'=>$owner,'cash'=>1000000]);
            PaperLedgerNew($db,['owner'=>$owner,'order'=>null,'key'=>'demo_funding','cash'=>1000000,'units'=>0]);
        }
        mysqli_commit($db);
        return true;
    } catch (Throwable $e) {
        mysqli_rollback($db); return false;
    }
}

/* Fixed fictional INR fixture. This is not an exchange order or a market quote. */
function acts_paper_simulate($db, array $session, int $strategy, string $side, int $units, string $key): array
{
    $deny = static fn(string $why): array => ['filled'=>false,'reason'=>$why,'live'=>false];
    if (!acts_fixed_paper_fixture_enabled($db)) { return $deny('FIXED_FIXTURE_DISABLED'); }
    if (!in_array($side,['buy','sell'],true) || $strategy < 1 || $units < 1 || $units > 100 ||
        !preg_match('/\A[a-f0-9]{32}\z/',$key) || !acts_can($db,$session,'strategy.enable')) {
        return $deny('INVALID_OR_UNAUTHORIZED');
    }
    $owner = $session['acts_user_id'];
    $price = 1000;
    $fee = 10;
    $cost = $units * $price;
    mysqli_begin_transaction($db);
    try {
        /* Serialize simulated fills with the stop switch, identity and wallet. */
        $control = mysqli_execute_query($db,"SELECT status FROM app_risk_control
            WHERE user=0 AND control_key='paper_entries' FOR UPDATE");
        $state = mysqli_fetch_assoc($control);
        if (!acts_paper_lock_identity($db,$owner) || !acts_can($db,$session,'strategy.enable')) {
            mysqli_rollback($db); return $deny('UNAUTHORIZED');
        }
        $wallet = PaperWallet($db,$owner,true);
        if ($wallet === null) { mysqli_rollback($db); return $deny('WALLET_NOT_OPEN'); }
        $recon = acts_paper_reconcile($db,$owner,$wallet);
        if (!$recon['matched']) { mysqli_rollback($db); return $deny('PAPER_LEDGER_MISMATCH'); }
        $prior = PaperOrder($db,$owner,$key);
        if ($prior !== null) {
            mysqli_rollback($db);
            return (int)$prior['strategy_id']===$strategy && $prior['side']===$side && (int)$prior['units']===$units
                ? ['filled'=>true,'reason'=>'ALREADY_SIMULATED','id'=>(int)$prior['id'],'live'=>false]
                : $deny('REQUEST_KEY_CONFLICT');
        }
        $r = mysqli_execute_query($db,"SELECT LEAST(us.paper_max_notional,COALESCE(s.version_max_notional,us.paper_max_notional)) AS paper_max_notional FROM app_strategy s
            JOIN app_user_strategy us ON us.strategy_id=s.id AND us.user=? AND us.status=1
            WHERE s.id=? AND s.user=0 AND s.status=11 AND s.strategy_key='DEMO_PAPER' AND s.quote_currency='INR' FOR UPDATE",
            [$owner,$strategy]);
        $cfg = mysqli_fetch_assoc($r);
        $day = gmdate('Y-m-d');
        $fees = $wallet['fee_day'] === $day ? (int)$wallet['daily_fees_minor'] : 0;
        $held = (int)$wallet['demo_units'];
        $cash = (int)$wallet['cash_minor'];
        $rules=acts_paper_rule_current($db,$owner,'INR');
        if ($rules===null) { mysqli_rollback($db); return $deny('ACCOUNT_RISK_UNVERIFIED'); }
        $risk = acts_risk_evaluate(['mode'=>'paper','side'=>$side,'units'=>$units,'quote'=>'INR',
            'notional'=>acts_demo_amount($cost)],[
            'entries_open'=>$state !== null && (int)$state['status']===1,
            'approved_version'=>$cfg !== null,'enabled_for_user'=>$cfg !== null,
            'market_state'=>'fresh','order_state_known'=>true,'quote'=>'INR',
            'paper_available'=>acts_demo_amount($cash),'estimated_fee'=>acts_demo_amount($fee),
            'order_limit'=>$cfg['paper_max_notional'] ?? null,'owned_units'=>$held,
            'current_exposure'=>acts_demo_amount($held*$price),'exposure_limit'=>acts_demo_amount($rules['pair_exposure_minor']),
            'daily_realized_loss'=>acts_demo_amount($fees+$fee),'daily_loss_limit'=>acts_demo_amount($rules['pair_daily_loss_minor'])]);
        if ($risk['decision'] !== 'PAPER_CHECKS_PASSED') {
            mysqli_rollback($db); return $deny($risk['reason']);
        }
        $accountReason=acts_account_paper_gate($db,$owner,'INR',$side==='buy' ? $cost : -$cost,$fee,$side==='buy');
        if ($accountReason!==null) { mysqli_rollback($db); return $deny($accountReason); }
        $deltaCash = $side === 'buy' ? -$cost-$fee : $cost-$fee;
        $deltaUnits = $side === 'buy' ? $units : -$units;
        $id = PaperOrderNew($db,['owner'=>$owner,'strategy'=>$strategy,'key'=>$key,'side'=>$side,'units'=>$units,'price'=>$price,'fee'=>$fee]);
        if ($id < 1 || !PaperWalletUpdate($db,['owner'=>$owner,'cash'=>$cash+$deltaCash,'units'=>$held+$deltaUnits,'fee'=>$fees+$fee,'day'=>$day])) {
            throw new RuntimeException('Paper database state mismatch.');
        }
        PaperLedgerNew($db,['owner'=>$owner,'order'=>$id,'key'=>$key,'cash'=>$deltaCash,'units'=>$deltaUnits]);
        if (!AlertNew($db,['owner'=>$owner,'order'=>$id])) {
            throw new RuntimeException('Paper alert not recorded.');
        }
        mysqli_commit($db);
        return ['filled'=>true,'reason'=>'SIMULATED_FILL','id'=>$id,'live'=>false];
    } catch (Throwable $e) {
        mysqli_rollback($db); return $deny('SIMULATOR_UNAVAILABLE');
    }
}
