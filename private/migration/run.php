<?php
declare(strict_types=1);
require_once __DIR__.'/../config/db.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/* Development-only. This file is never reachable through the public web root. */
function acts_scalar($db, string $sql): mixed
{
    $result = mysqli_query($db, $sql);
    $row = mysqli_fetch_row($result);
    mysqli_free_result($result);
    return $row[0] ?? null;
}

function acts_verify_migration($db, int $step): bool
{
    if ($step === 1) {
        $count = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_market'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','symbol','quote_currency')");
        $key = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_market'
            AND INDEX_NAME = 'uq_market_symbol' AND COLUMN_NAME = 'symbol' AND NON_UNIQUE = 0");
        return (int) $count === 10 && (int) $key === 1;
    }
    if ($step === 2) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_market'
            AND COLUMN_NAME = 'data_source' AND COLUMN_TYPE = 'varchar(32)' AND IS_NULLABLE = 'YES'") === 1;
    }
    if ($step === 3) {
        $count = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_user'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','email','display_name','password_hash','role')");
        $key = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_user'
            AND INDEX_NAME='uq_user_email' AND COLUMN_NAME='email' AND NON_UNIQUE=0");
        return (int) $count === 12 && (int) $key === 1;
    }
    if ($step === 4) {
        $count = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_role_permission'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','role','permission_key')");
        $key = acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_role_permission'
            AND INDEX_NAME='uq_role_permission' AND NON_UNIQUE=0
            AND COLUMN_NAME IN ('role','permission_key')");
        return (int) $count === 10 && (int) $key === 2;
    }
    if ($step === 5) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_role_permission WHERE user=0
            AND ((role='user' AND permission_key='account.view.self')
              OR (role='admin' AND permission_key IN ('account.view.self','admin.status.view')))") === 3;
    }
    if ($step === 6 || $step === 7) {
        $table = $step === 6 ? 'app_strategy' : 'app_user_strategy';
        $index = $step === 6 ? 'uq_strategy_version' : 'uq_user_strategy';
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$index' AND NON_UNIQUE=0") === 2;
    }
    if ($step === 8) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_role_permission WHERE user=0
            AND ((role='admin' AND permission_key IN ('strategy.review','strategy.enable'))
              OR (role='user' AND permission_key='strategy.enable'))") === 3;
    }
    if ($step === 9) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_strategy
            WHERE user=0 AND strategy_key='DEMO_PAPER' AND version=1") === 1;
    }
    if ($step === 10) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_risk_control'
            AND INDEX_NAME='uq_risk_control_key' AND COLUMN_NAME='control_key' AND NON_UNIQUE=0") === 1;
    }
    if ($step === 11) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_risk_control WHERE user=0 AND control_key='paper_entries'") === 1;
    }
    if ($step === 12) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_role_permission
            WHERE user=0 AND role='admin' AND permission_key='risk.control'") === 1;
    }
    if ($step >= 13 && $step <= 15) {
        $checks = [13=>['app_paper_wallet','uq_paper_wallet_user',1],
            14=>['app_paper_order','uq_paper_order_request',2],
            15=>['app_paper_ledger','uq_paper_ledger_entry',2]];
        [$table,$index,$expected] = $checks[$step];
        return (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$index' AND NON_UNIQUE=0") === $expected;
    }
    if ($step === 16) {
        return (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_alert'
            AND INDEX_NAME='uq_alert_event' AND NON_UNIQUE=0
            AND COLUMN_NAME IN ('user','event_type','reference_id')") === 3;
    }
    if ($step === 17) {
        return (int) acts_scalar($db,"SELECT COUNT(*) FROM app_role_permission
            WHERE user=0 AND role IN ('admin','user') AND permission_key='alert.inbox'") === 2;
    }
    if ($step === 18 || $step === 19) {
        $table = $step === 18 ? 'app_priced_wallet' : 'app_priced_fill';
        $index = $step === 18 ? 'uq_priced_wallet' : 'uq_priced_request';
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$index' AND NON_UNIQUE=0") === 2;
    }
    if ($step === 20) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_fill' AND IS_NULLABLE='NO'
            AND ((COLUMN_NAME='side' AND COLUMN_DEFAULT='buy' AND DATA_TYPE='enum')
              OR (COLUMN_NAME='released_cost_minor' AND COLUMN_DEFAULT='0' AND COLUMN_TYPE='bigint unsigned'))") === 2;
    }
    if ($step === 21) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM app_strategy
            WHERE user=0 AND strategy_key='DEMO_PRICED_USDT' AND version=1
            AND quote_currency='USDT' AND status IN (2,6,11)") === 1;
    }
    if ($step === 22) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_order'
            AND INDEX_NAME='uq_priced_order_request' AND NON_UNIQUE=0 AND COLUMN_NAME IN ('user','request_key')") === 2;
    }
    if ($step === 23) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_fill' AND COLUMN_NAME='priced_order_id'
            AND IS_NULLABLE='YES' AND COLUMN_TYPE='bigint unsigned'") === 1 &&
            (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_fill' AND INDEX_NAME='ix_priced_order_fill'
            AND COLUMN_NAME IN ('user','priced_order_id')") === 2;
    }
    if ($step === 24) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy' AND COLUMN_NAME='version_max_notional'
            AND COLUMN_TYPE='decimal(8,2)' AND IS_NULLABLE='YES'") === 1;
    }
    if ($step === 25) {
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy_event' AND INDEX_NAME='uq_strategy_event_action'
            AND NON_UNIQUE=0 AND COLUMN_NAME IN ('strategy_id','action')") === 2;
    }
    if ($step===26 || $step===27) {
        [$table,$index]=$step===26 ? ['app_worker_status','uq_worker_status'] :
            ['app_market_snapshot','uq_market_snapshot_pair'];
        return (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND INDEX_NAME='$index' AND NON_UNIQUE=0")===2;
    }
    if ($step===28 || $step===29) {
        $table=$step===28 ? 'app_worker_status' : 'app_market_snapshot';
        $columns=$step===28 ? "'pair_set','recovery_count','last_recovery_ms'" : "'failure_streak','warning_since_ms'";
        return (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND COLUMN_NAME IN ($columns)")===($step===28 ? 3 : 2);
    }
    if ($step===30 || $step===32) {
        [$table,$column]=$step===30 ? ['app_strategy','auto_paper_allowed'] : ['app_priced_fill','auto_plan_id'];
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table' AND COLUMN_NAME='$column'")===1;
    }
    if ($step===31) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_plan'
            AND INDEX_NAME='uq_auto_plan_owner_pair' AND NON_UNIQUE=0")===2;
    }
    if ($step===33) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_event' AND NON_UNIQUE=0
            AND INDEX_NAME IN ('uq_auto_event_bucket','uq_auto_event_fill')")===7;
    }
    if ($step===34) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_order'
            AND COLUMN_NAME IN ('ttl_minutes','expired_ms')")===2 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_order' AND INDEX_NAME='ix_priced_order_due'")===2;
    }
    if ($step===35) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_feed_gate'
            AND INDEX_NAME='uq_auto_feed_pair' AND NON_UNIQUE=0")===2;
    }
    if ($step===36) {
        return (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_system_audit_event'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','event_type','from_status','to_status')")===11 &&
            (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_system_audit_event'
            AND INDEX_NAME='ix_system_audit_owner_id' AND COLUMN_NAME IN ('user','id')")===2;
    }
    if ($step===37) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_cycle_run'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','mode','outcome')")===10 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_cycle_run'
            AND INDEX_NAME='ix_cycle_recovery'")===3;
    }
    if ($step===38) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by','quote',
            'pair_exposure_minor','pair_daily_loss_minor','account_exposure_minor','account_daily_loss_minor',
            'stop_loss_bps','take_profit_bps')")===15 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND INDEX_NAME='uq_paper_risk_owner_quote' AND NON_UNIQUE=0")===2;
    }
    if ($step===39) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM app_paper_risk_rule WHERE user=0 AND status=1
            AND quote IN ('INR','USDT')")===2;
    }
    if ($step===40) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_plan' AND COLUMN_NAME='exit_enabled'
            AND IS_NULLABLE='NO'")===1;
    }
    if ($step===41) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy'
            AND COLUMN_NAME IN ('signal_rule','signal_min_move_bps') AND IS_NULLABLE='NO'")===2;
    }
    if ($step===42) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_api_profile'
            AND INDEX_NAME='uq_api_provider' AND NON_UNIQUE=0")==2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_api_profile'
            AND COLUMN_NAME IN ('provider','encrypted_credentials') AND IS_NULLABLE='NO'")===2;
    }
    if ($step===43) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_candle_history'
            AND INDEX_NAME='uq_candle_history' AND NON_UNIQUE=0")==4
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_candle_history'
            AND COLUMN_NAME IN ('open_price','high_price','low_price','close_price','volume')
            AND DATA_TYPE='decimal' AND NUMERIC_PRECISION=48 AND NUMERIC_SCALE=18")==5;
    }
    if ($step===44) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_live_order_intent'
            AND COLUMN_NAME IN ('id','user','status','created','created_at','modified','modified_at','by',
            'client_order_id','market','side','total_quantity','price_per_unit','source','recovery_state','observation_json','revision')")==17 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_live_order_intent'
            AND INDEX_NAME='uq_live_client' AND NON_UNIQUE=0 AND COLUMN_NAME='client_order_id'")==1 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_live_order_intent'
            AND INDEX_NAME='ix_live_owner_state'")==3;
    }
    if ($step===45) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_live_order_event'
            AND INDEX_NAME='uq_live_event_revision' AND NON_UNIQUE=0")==2 &&
            (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_live_order_event'
            AND INDEX_NAME='ix_live_event_owner'")==3;
    }
    if ($step===46) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_api_profile' AND COLUMN_NAME='provider'
            AND COLUMN_TYPE LIKE '%bybit_demo%binance_testnet%'")==1;
    }
    if ($step===47) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND INDEX_NAME='uq_demo_exchange_client' AND NON_UNIQUE=0")==2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND INDEX_NAME='ix_demo_exchange_owner'")==3;
    }
    if ($step===57) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_equity_snapshot'
            AND INDEX_NAME='uq_paper_equity_bucket' AND NON_UNIQUE=0")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_equity_snapshot'
            AND COLUMN_NAME IN ('quote','bucket_ms','wallet_set','wallet_count','equity_minor')")===5;
    }
    if ($step===75) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_api_profile' AND COLUMN_NAME='profile_revision' AND IS_NULLABLE='NO'")===1;
    }
    if ($step===76) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_protection_control' AND INDEX_NAME='uq_demo_protection_control' AND NON_UNIQUE=0")===7;
    }
    if ($step===78) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_execution_control' AND INDEX_NAME='uq_demo_execution_control' AND NON_UNIQUE=0")===8;
    }
    if ($step===81) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_fixture_job' AND INDEX_NAME IN ('uq_demo_fixture_job_reservation','uq_demo_fixture_job_consumption') AND NON_UNIQUE=0")===2;
    }
    if ($step===83) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_trailing_rule' AND INDEX_NAME='uq_demo_trailing_rule' AND NON_UNIQUE=0")===4;
    }
    if ($step===84) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_trailing_sample' AND INDEX_NAME IN ('uq_demo_trailing_sample','uq_demo_trailing_observation') AND NON_UNIQUE=0")===3;
    }
    if ($step===86) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_fixture_monitor' AND INDEX_NAME IN ('ix_demo_fixture_monitor_owner','ix_demo_fixture_monitor_due')")===7;
    }
    if ($step===89) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_auto_plan' AND COLUMN_NAME='plan_revision' AND IS_NULLABLE='NO'")===1;
    }
    if ($step===93) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_event' AND COLUMN_NAME IN ('decision_body','decision_sha256')")===2;
    }
    if ($step===92) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME='creation_transport_mode'")===1;
    }
    if ($step===91) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('creation_scope_body','creation_scope_sha256')")===2;
    }
    if ($step===90) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_pilot_run' AND COLUMN_NAME IN ('scope_body','scope_sha256','scope_state')")===3;
    }
    if ($step===88) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_capability_receipt' AND INDEX_NAME='uq_demo_capability_receipt' AND NON_UNIQUE=0")===1;
    }
    if ($step===87) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_fixture_monitor_event' AND INDEX_NAME='uq_demo_monitor_event' AND NON_UNIQUE=0")===2;
    }
    if ($step===85) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_trailing_head' AND INDEX_NAME='uq_demo_trailing_head' AND NON_UNIQUE=0")===1;
    }
    if ($step===82) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_fixture_job_event' AND INDEX_NAME='uq_demo_fixture_job_event' AND NON_UNIQUE=0")===2;
    }
    if ($step===80) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_protection_fixture_submit' AND INDEX_NAME IN ('uq_demo_fixture_reservation','uq_demo_fixture_consumption','uq_demo_fixture_observation','uq_demo_fixture_order','uq_demo_fixture_client') AND NON_UNIQUE=0")===6;
    }
    if ($step===79) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_protection_consumption' AND INDEX_NAME IN ('uq_demo_consumption_reservation','uq_demo_consumption_observation','uq_demo_consumption_client') AND NON_UNIQUE=0")===4;
    }
    if ($step===77) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_protection_reservation' AND INDEX_NAME IN ('uq_demo_protection_claim','uq_demo_protection_observation','uq_demo_protection_client') AND NON_UNIQUE=0")===4;
    }
    if ($step===74) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exit_observation' AND INDEX_NAME='ix_demo_exit_scope'")===5
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exit_observation' AND INDEX_NAME='uq_demo_exit_observation' AND NON_UNIQUE=0")===1;
    }
    if ($step===73) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('protection_rule_body','protection_rule_sha256') AND IS_NULLABLE='YES'")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND CONSTRAINT_NAME='ck_demo_buy_protection' AND CONSTRAINT_TYPE='CHECK'")===1;
    }
    if ($step===72) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('sell_admission_body','sell_admission_sha256') AND IS_NULLABLE='YES'")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND CONSTRAINT_NAME='ck_demo_sell_admission' AND CONSTRAINT_TYPE='CHECK'")===1;
    }
    if ($step===71) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND COLUMN_NAME IN ('fee_observed_ms','fee_response_body','verified_free_quote_units') AND IS_NULLABLE='YES'")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND CONSTRAINT_NAME='ck_demo_instrument_fee' AND CONSTRAINT_TYPE='CHECK'")===1;
    }
    if ($step===70) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND COLUMN_NAME IN ('band_observed_ms','band_response_body') AND IS_NULLABLE='YES'")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND CONSTRAINT_NAME='ck_demo_instrument_band' AND CONSTRAINT_TYPE='CHECK'")===1;
    }
    if ($step===69) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('instrument_evidence_id','instrument_evidence_sha256') AND IS_NULLABLE='YES'")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND CONSTRAINT_NAME='ck_demo_order_instrument_evidence' AND CONSTRAINT_TYPE='CHECK'")===1;
    }
    if ($step===68) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND INDEX_NAME='ix_demo_instrument_scope'")===5
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND COLUMN_NAME IN ('provider','symbol','key_digest','observed_at','response_body','evidence_sha256')")===6;
    }
    if ($step===67) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM app_risk_control WHERE user=0 AND control_key='paper_drawdown_buy_gate'
            AND ((status=0 AND `by`=0) OR (status=1 AND `by`>0))")===1;
    }
    if ($step===66) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_pristine_optin' AND INDEX_NAME='uq_pristine_drawdown_optin'
            AND COLUMN_NAME IN ('user','quote') AND NON_UNIQUE=0")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_pristine_optin' AND COLUMN_NAME IN ('bootstrap_sha256','cap_bps','optin_sha256')")===3;
    }
    if ($step===65) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_optin' AND INDEX_NAME='uq_paper_drawdown_optin'
            AND COLUMN_NAME IN ('user','quote') AND NON_UNIQUE=0")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_optin' AND COLUMN_NAME IN ('bootstrap_sha256','checkpoint_sha256','verified_samples','cap_bps','optin_sha256')")===5;
    }
    if ($step===64) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_checkpoint' AND INDEX_NAME='uq_paper_checkpoint_count'
            AND COLUMN_NAME IN ('user','quote','verified_samples') AND NON_UNIQUE=0")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_checkpoint' AND INDEX_NAME='uq_paper_checkpoint_bucket'
            AND COLUMN_NAME IN ('user','quote','last_bucket_ms') AND NON_UNIQUE=0")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_checkpoint' AND COLUMN_NAME IN ('peak_gain_minor','bootstrap_sha256','proof_chain_sha256','previous_checkpoint_sha256','checkpoint_sha256')")===5;
    }
    if ($step===63) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_bootstrap' AND INDEX_NAME='uq_paper_drawdown_bootstrap'
            AND COLUMN_NAME IN ('user','quote') AND NON_UNIQUE=0")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_drawdown_bootstrap' AND COLUMN_NAME IN ('opening_policy_minor','drawdown_cap_bps','approval_sha256')")===3;
    }
    if ($step===62) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_equity_evidence' AND INDEX_NAME='uq_paper_equity_evidence'
            AND COLUMN_NAME IN ('user','quote','bucket_ms') AND NON_UNIQUE=0")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_paper_equity_evidence' AND COLUMN_NAME IN ('population_sha256','evidence_sha256','members_json','principal_minor')")===4;
    }
    if ($step===60) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_funding_setting' AND INDEX_NAME='uq_priced_funding_setting'
            AND COLUMN_NAME IN ('user','quote') AND NON_UNIQUE=0")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_funding_setting' AND COLUMN_NAME='opening_minor'
            AND COLUMN_TYPE='int unsigned' AND IS_NULLABLE='NO'")===1;
    }
    if ($step===61) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM app_priced_funding_setting WHERE user=0 AND status=1 AND
            ((quote='INR' AND opening_minor BETWEEN 1 AND 1000000) OR (quote='USDT' AND opening_minor BETWEEN 1 AND 100000))")===2;
    }
    if ($step===59) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_wallet_funding' AND INDEX_NAME='uq_priced_funding_wallet'
            AND COLUMN_NAME='wallet_id' AND NON_UNIQUE=0")===1
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_wallet_funding' AND INDEX_NAME='uq_priced_funding_owner_pair'
            AND COLUMN_NAME IN ('user','pair') AND NON_UNIQUE=0")===2
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_wallet_funding' AND COLUMN_NAME IN ('wallet_id','opening_minor','wallet_created_at')
            AND COLUMN_TYPE='bigint unsigned' AND IS_NULLABLE='NO'")===3
            && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_priced_wallet_funding' AND COLUMN_NAME='receipt_sha256'
            AND COLUMN_TYPE='char(64)' AND IS_NULLABLE='NO'")===1;
    }
    if ($step===58) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME='max_drawdown_bps' AND IS_NULLABLE='NO' AND COLUMN_TYPE='smallint unsigned'")===1;
    }
    if ($step===55) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME IN ('trade_risk_budget_minor','min_reward_risk_hundredths')
            AND COLUMN_TYPE='int unsigned' AND IS_NULLABLE='NO'")===2;
    }
    if ($step===56) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM app_paper_risk_rule WHERE
            trade_risk_budget_minor=0 OR trade_risk_budget_minor>pair_daily_loss_minor OR
            min_reward_risk_hundredths NOT BETWEEN 100 AND 1000")===0;
    }
    if ($step===53) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME IN ('account_weekly_loss_minor','account_monthly_loss_minor')
            AND COLUMN_TYPE='int unsigned' AND IS_NULLABLE='NO'")===2;
    }
    if ($step===54) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM app_paper_risk_rule WHERE
            account_weekly_loss_minor<account_daily_loss_minor OR account_monthly_loss_minor<account_weekly_loss_minor OR
            account_weekly_loss_minor=0 OR account_monthly_loss_minor=0")===0;
    }
    if ($step===52) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_pilot_run' AND INDEX_NAME='ix_demo_pilot_scope' AND COLUMN_NAME IN ('user','plan_id','created_at')")===3;
    }
    if ($step===51) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_wallet_baseline' AND INDEX_NAME='uq_demo_wallet_baseline' AND NON_UNIQUE=0")===3;
    }
    if ($step===50) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_fill_reconciliation' AND INDEX_NAME='uq_demo_fill_order' AND NON_UNIQUE=0")===1;
    }
    if ($step===49) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_live_risk_plan' AND INDEX_NAME='uq_live_risk_owner_quote' AND NON_UNIQUE=0")===2;
    }
    if ($step===48) {
        return (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_auto_plan' AND INDEX_NAME='uq_demo_auto_plan' AND NON_UNIQUE=0")==3;
    }
    return false;
}

function acts_start_record($db, string $key, string $sha): void
{
    $stmt = mysqli_prepare($db, 'INSERT INTO app_migration
        (user,status,created,created_at,modified,modified_at,`by`,migration_key,checksum)
        VALUES (0,3,UTC_TIMESTAMP(),UNIX_TIMESTAMP(),UTC_TIMESTAMP(),UNIX_TIMESTAMP(),0,?,?)');
    mysqli_stmt_bind_param($stmt, 'ss', $key, $sha);
    mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}

function acts_complete_record($db, string $key): void
{
    $stmt = mysqli_prepare($db, 'UPDATE app_migration SET status=4,modified=UTC_TIMESTAMP(),
        modified_at=UNIX_TIMESTAMP() WHERE migration_key=? AND status=3');
    mysqli_stmt_bind_param($stmt, 's', $key);
    mysqli_stmt_execute($stmt);
    $updated = mysqli_stmt_affected_rows($stmt);
    mysqli_stmt_close($stmt);
    if ($updated !== 1) {
        throw new RuntimeException('Migration history needs inspection.');
    }
}

$db = null;
$exit = 0;
try {
    $name=getenv('ACTS_DB_NAME');
    // Shared guard validates the exact schema, TCP port and supported engine before any DDL.
    $db=acts_app_db();
    $lock = 'acts_migrate_' . substr(hash('sha256', $name), 0, 40);
    if ((int) acts_scalar($db, "SELECT GET_LOCK('$lock', 0)") !== 1) {
        throw new RuntimeException('Another migration runner is active.');
    }
    $files = ['20261220_001_create_market.sql', '20261220_002_add_market_source.sql', '20261220_003_create_user.sql',
        '20261220_004_create_role_permission.sql', '20261220_005_seed_role_permission.sql',
        '20261220_006_create_strategy.sql', '20261220_007_create_user_strategy.sql',
        '20261220_008_seed_strategy_permissions.sql', '20261220_009_seed_demo_strategy.sql',
        '20261220_010_create_risk_control.sql', '20261220_011_seed_risk_control.sql',
        '20261220_012_seed_risk_control_permission.sql','20261220_013_create_paper_wallet.sql',
        '20261220_014_create_paper_order.sql','20261220_015_create_paper_ledger.sql',
        '20261220_016_create_alert.sql','20261220_017_seed_alert_permissions.sql',
        '20261220_018_create_priced_wallet.sql','20261220_019_create_priced_fill.sql','20261220_020_add_priced_sell.sql','20261220_021_seed_usdt_priced_strategy.sql',
        '20261220_022_create_priced_order.sql','20261220_023_link_priced_order_fills.sql',
        '20261220_024_add_strategy_version_limit.sql','20261220_025_create_strategy_event.sql',
        '20261220_026_create_worker_status.sql','20261220_027_create_market_snapshot.sql',
        '20261220_028_worker_recovery_state.sql','20261220_029_market_failure_streak.sql',
        '20261220_030_strategy_auto_permission.sql','20261220_031_create_auto_paper_plan.sql',
        '20261220_032_link_auto_paper_fills.sql','20261220_033_create_auto_paper_event.sql',
        '20261220_034_add_priced_order_expiry.sql','20261220_035_create_auto_feed_gate.sql','20261220_036_create_system_audit.sql','20261220_037_create_paper_cycle_run.sql','20261220_038_create_paper_risk_rule.sql','20261220_039_seed_paper_risk_rule.sql','20261220_040_add_auto_paper_exit.sql','20261220_041_add_strategy_signal_rules.sql','20261221_042_create_api_profile.sql','20261221_043_create_candle_history.sql','20261221_044_create_live_order_intent.sql','20261221_045_create_live_order_event.sql','20261221_046_add_demo_api_profiles.sql','20261221_047_create_demo_exchange_order.sql','20261221_048_create_demo_auto_plan.sql','20261221_049_create_live_risk_plan.sql','20261221_050_create_demo_fill_reconciliation.sql','20261222_051_create_demo_wallet_baseline.sql','20261222_052_create_demo_pilot_run.sql','20261223_053_add_paper_period_caps.sql','20261223_054_seed_paper_period_caps.sql','20261223_055_add_paper_position_plan_rules.sql','20261223_056_seed_paper_position_plan_rules.sql','20261223_057_create_paper_equity_snapshot.sql','20261223_058_add_paper_drawdown_preview_cap.sql','20261230_059_create_priced_wallet_funding.sql','20261230_060_create_priced_funding_setting.sql','20261230_061_seed_priced_funding_setting.sql','20261230_062_create_paper_equity_evidence.sql','20261230_063_create_paper_drawdown_bootstrap.sql','20261230_064_create_paper_drawdown_checkpoint.sql','20261230_065_create_paper_drawdown_optin.sql','20261230_066_create_paper_drawdown_pristine_optin.sql','20261230_067_seed_paper_drawdown_buy_gate.sql','20261231_068_create_demo_instrument_evidence.sql','20261231_069_link_demo_buy_instrument_evidence.sql','20261231_070_add_demo_instrument_price_band.sql','20261231_071_add_demo_instrument_fee_evidence.sql','20261231_072_add_demo_sell_admission.sql','20261231_073_add_demo_buy_protection_snapshot.sql','20261231_074_create_demo_exit_observation.sql','20261231_075_add_api_profile_generation.sql','20261231_076_create_demo_protection_control.sql','20261231_077_create_demo_protection_reservation.sql','20261231_078_create_demo_execution_control.sql','20261231_079_create_demo_protection_consumption.sql','20261231_080_create_demo_protection_fixture_submit.sql','20261231_081_create_demo_fixture_job.sql','20261231_082_create_demo_fixture_job_event.sql','20261231_083_create_demo_trailing_rule.sql','20261231_084_create_demo_trailing_sample.sql','20261231_085_create_demo_trailing_head.sql','20261231_086_create_demo_fixture_monitor.sql','20261231_087_create_demo_fixture_monitor_event.sql','20261231_088_create_demo_capability_receipt.sql','20261231_089_add_demo_plan_generation.sql','20261231_090_add_demo_pilot_scope.sql','20261231_091_add_demo_order_creation_scope.sql','20261231_092_add_demo_order_transport_mode.sql','20261231_093_add_paper_decision_evidence.sql'];
    $dir = dirname(__DIR__, 2) . '/sql/migrations/';
    $supported = [];
    foreach ($files as $file) {
        $sql = file_get_contents($dir . $file);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('One of the reviewed migration files is missing or empty.');
        }
        $supported[$file] = [$sql, hash('sha256', $sql)];
    }
    $actual = glob($dir . '*.sql');
    if ($actual === false || array_diff(array_map('basename', $actual), $files)) {
        throw new RuntimeException('Unreviewed migration found. Add its verification before continuing.');
    }
    mysqli_query($db, "CREATE TABLE IF NOT EXISTS app_migration (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user BIGINT UNSIGNED NOT NULL, status TINYINT UNSIGNED NOT NULL,
        created DATETIME NOT NULL, created_at BIGINT UNSIGNED NOT NULL,
        modified DATETIME NOT NULL, modified_at BIGINT UNSIGNED NOT NULL,
        `by` BIGINT UNSIGNED NOT NULL,
        migration_key VARCHAR(128) NOT NULL, checksum CHAR(64) NOT NULL,
        PRIMARY KEY (id), UNIQUE KEY uq_migration_key (migration_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $result = mysqli_query($db, 'SELECT migration_key,checksum,status FROM app_migration ORDER BY id');
    $completed = 0;
    while ($row = mysqli_fetch_assoc($result)) {
        $key = $row['migration_key'];
        if (($files[$completed] ?? null) !== $key || (int) $row['status'] !== 4 ||
            !hash_equals($supported[$key][1], $row['checksum']) ||
            !acts_verify_migration($db, $completed + 1)) {
            throw new RuntimeException('Migration history or schema mismatch. Inspect before retrying; no replay.');
        }
        $completed++;
    }
    mysqli_free_result($result);
    /* Detect schema already ahead of the history before running pending DDL. */
    if (($completed === 0 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_market'") > 0)
        || ($completed < 2 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_market' AND COLUMN_NAME = 'data_source'") > 0)
        || ($completed < 3 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_user'") > 0)
        || ($completed < 4 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_role_permission'") > 0)
        || ($completed < 6 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy'") > 0)
        || ($completed < 7 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_user_strategy'") > 0)
        || ($completed < 10 && (int) acts_scalar($db, "SELECT COUNT(*) FROM information_schema.TABLES
           WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_risk_control'") > 0)) {
        throw new RuntimeException('Schema already contains an unapplied change. Inspect before retrying.');
    }
    foreach ([13=>'app_paper_wallet',14=>'app_paper_order',15=>'app_paper_ledger',16=>'app_alert',18=>'app_priced_wallet',19=>'app_priced_fill',22=>'app_priced_order',25=>'app_strategy_event',26=>'app_worker_status',27=>'app_market_snapshot',31=>'app_auto_paper_plan',33=>'app_auto_paper_event',35=>'app_auto_feed_gate',36=>'app_system_audit_event',37=>'app_paper_cycle_run',38=>'app_paper_risk_rule',42=>'app_api_profile',43=>'app_candle_history',44=>'app_live_order_intent',45=>'app_live_order_event',47=>'app_demo_exchange_order',48=>'app_demo_auto_plan',59=>'app_priced_wallet_funding',60=>'app_priced_funding_setting',62=>'app_paper_equity_evidence',63=>'app_paper_drawdown_bootstrap',64=>'app_paper_drawdown_checkpoint',65=>'app_paper_drawdown_optin',66=>'app_paper_drawdown_pristine_optin',68=>'app_demo_instrument_evidence',74=>'app_demo_exit_observation',76=>'app_demo_protection_control',77=>'app_demo_protection_reservation',78=>'app_demo_execution_control',79=>'app_demo_protection_consumption',80=>'app_demo_protection_fixture_submit',81=>'app_demo_fixture_job',82=>'app_demo_fixture_job_event',83=>'app_demo_trailing_rule',84=>'app_demo_trailing_sample',85=>'app_demo_trailing_head',86=>'app_demo_fixture_monitor',87=>'app_demo_fixture_monitor_event',88=>'app_demo_capability_receipt'] as $step=>$table) {
        if ($completed < $step && (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$table'") > 0) {
            throw new RuntimeException('Unrecorded paper table exists. Inspect before retrying.');
        }
    }
    for ($i = $completed; $i < count($files); $i++) {
        $key = $files[$i];
        [$sql, $sha] = $supported[$key];
        if ($i === 4 && (int) acts_scalar($db, 'SELECT COUNT(*) FROM app_role_permission') !== 0) {
            throw new RuntimeException('Unrecorded role mappings exist. Inspect before retrying.');
        }
        if (($i === 7 && (int) acts_scalar($db, "SELECT COUNT(*) FROM app_role_permission
                WHERE permission_key IN ('strategy.review','strategy.enable')") !== 0)
            || ($i === 8 && (int) acts_scalar($db, "SELECT COUNT(*) FROM app_strategy
                WHERE strategy_key='DEMO_PAPER' AND version=1") !== 0)) {
            throw new RuntimeException('Unrecorded strategy seed data exists. Inspect before retrying.');
        }
        if (($i===66 && (int)acts_scalar($db,"SELECT COUNT(*) FROM app_risk_control WHERE control_key='paper_drawdown_buy_gate'")!==0) || ($i === 10 && (int) acts_scalar($db, "SELECT COUNT(*) FROM app_risk_control WHERE control_key='paper_entries'") !== 0)
            || ($i === 11 && (int) acts_scalar($db, "SELECT COUNT(*) FROM app_role_permission
                WHERE role='admin' AND permission_key='risk.control'") !== 0)) {
            throw new RuntimeException('Unrecorded risk control seed data exists. Inspect before retrying.');
        }
        if ($i === 16 && (int) acts_scalar($db,"SELECT COUNT(*) FROM app_role_permission
                WHERE role IN ('admin','user') AND permission_key='alert.inbox'") !== 0) {
            throw new RuntimeException('Unrecorded inbox permissions exist. Inspect before retrying.');
        }
        if ($i === 20 && (int) acts_scalar($db,"SELECT COUNT(*) FROM app_strategy
                WHERE strategy_key='DEMO_PRICED_USDT'") !== 0) {
            throw new RuntimeException('Unrecorded USDT strategy seed exists. Inspect before retrying.');
        }
        if ($i === 22 && (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_fill' AND COLUMN_NAME='priced_order_id'") !== 0) {
            throw new RuntimeException('Unrecorded priced fill link exists. Inspect before retrying.');
        }
        if ($i === 23 && (int) acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy' AND COLUMN_NAME='version_max_notional'") !== 0) {
            throw new RuntimeException('Unrecorded strategy limit exists. Inspect before retrying.');
        }
        if (($i===27 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_worker_status'
                AND COLUMN_NAME IN ('pair_set','recovery_count','last_recovery_ms')")!==0) ||
            ($i===28 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_market_snapshot'
                AND COLUMN_NAME IN ('failure_streak','warning_since_ms')")!==0)) {
            throw new RuntimeException('Unrecorded worker recovery schema exists. Inspect before retrying.');
        }
        if (($i===29 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy' AND COLUMN_NAME='auto_paper_allowed'")!==0) ||
            ($i===31 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_fill' AND COLUMN_NAME='auto_plan_id'")!==0)) {
            throw new RuntimeException('Unrecorded automatic-paper change exists. Inspect before retrying.');
        }
        if ($i===33 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_priced_order'
                AND COLUMN_NAME IN ('ttl_minutes','expired_ms')")!==0) {
            throw new RuntimeException('Unrecorded paper expiry schema exists. Inspect before retrying.');
        }
        if ($i===40 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_strategy' AND COLUMN_NAME IN ('signal_rule','signal_min_move_bps')")!==0) {
            throw new RuntimeException('Unrecorded strategy signal schema exists. Inspect before retrying.');
        }
        if ($i===39 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_plan' AND COLUMN_NAME='exit_enabled'")!==0) {
            throw new RuntimeException('Unrecorded automatic exit schema exists. Inspect before retrying.');
        }
        if ($i===38 && (int)acts_scalar($db,'SELECT COUNT(*) FROM app_paper_risk_rule WHERE user=0')!==0) {
            throw new RuntimeException('Unrecorded risk settings exist. Inspect before retrying.');
        }
        if ($i===45 && acts_verify_migration($db,46)) { throw new RuntimeException('Unrecorded demo API profile change exists.'); }
        if ($i===52 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME IN ('account_weekly_loss_minor','account_monthly_loss_minor')")!==0) {
            throw new RuntimeException('Unrecorded paper period caps exist. Inspect before retrying.');
        }
        if ($i===53 && (int)acts_scalar($db,"SELECT COUNT(*) FROM app_paper_risk_rule
            WHERE account_weekly_loss_minor<>0 OR account_monthly_loss_minor<>0")!==0) {
            throw new RuntimeException('Unrecorded paper period cap values exist. Inspect before retrying.');
        }
        if ($i===54 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule'
            AND COLUMN_NAME IN ('trade_risk_budget_minor','min_reward_risk_hundredths')")!==0) {
            throw new RuntimeException('Unrecorded paper planning columns exist. Inspect before retrying.');
        }
        if ($i===55 && (int)acts_scalar($db,"SELECT COUNT(*) FROM app_paper_risk_rule
            WHERE trade_risk_budget_minor<>0 OR min_reward_risk_hundredths<>0")!==0) {
            throw new RuntimeException('Unrecorded paper planning rules exist. Inspect before retrying.');
        }
        if ($i===56 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_equity_snapshot'")!==0) {
            throw new RuntimeException('Unrecorded paper equity snapshot schema exists. Inspect before retrying.');
        }
        if ($i===57 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_paper_risk_rule' AND COLUMN_NAME='max_drawdown_bps'")!==0) {
            throw new RuntimeException('Unrecorded drawdown setting exists. Inspect before retrying.');
        }
        if ($i===60 && (int)acts_scalar($db,"SELECT COUNT(*) FROM app_priced_funding_setting WHERE user=0")!==0) {
            throw new RuntimeException('Unrecorded paper funding defaults exist. Inspect before retrying.');
        }
        if ($i===68 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('instrument_evidence_id','instrument_evidence_sha256')")!==0) {
            throw new RuntimeException('Unrecorded demo instrument order link exists. Inspect before retrying.');
        }
        if ($i===69 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND COLUMN_NAME IN ('band_observed_ms','band_response_body')")!==0) {
            throw new RuntimeException('Unrecorded demo price band evidence columns exist. Inspect before retrying.');
        }
        if ($i===70 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_instrument_evidence' AND COLUMN_NAME IN ('fee_observed_ms','fee_response_body','verified_free_quote_units')")!==0) {
            throw new RuntimeException('Unrecorded demo fee evidence columns exist. Inspect before retrying.');
        }
        if ($i===71 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('sell_admission_body','sell_admission_sha256')")!==0) {
            throw new RuntimeException('Unrecorded demo SELL admission columns exist. Inspect before retrying.');
        }
        if ($i===72 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('protection_rule_body','protection_rule_sha256')")!==0) {
            throw new RuntimeException('Unrecorded demo protective rule columns exist. Inspect before retrying.');
        }
        if ($i===88 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_auto_plan' AND COLUMN_NAME='plan_revision'")!==0) {
            throw new RuntimeException('Unrecorded demo plan generation. Review migration history.');
        }
        if ($i===92 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_auto_paper_event' AND COLUMN_NAME IN ('decision_body','decision_sha256')")!==0) {
            throw new RuntimeException('Unrecorded paper decision evidence. Review migration history.');
        }
        if ($i===91 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME='creation_transport_mode'")!==0) {
            throw new RuntimeException('Unrecorded demo order transport marker. Review migration history.');
        }
        if ($i===90 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_exchange_order' AND COLUMN_NAME IN ('creation_scope_body','creation_scope_sha256')")!==0) {
            throw new RuntimeException('Unrecorded demo order creation scope. Review migration history.');
        }
        if ($i===89 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_demo_pilot_run' AND COLUMN_NAME IN ('scope_body','scope_sha256','scope_state')")!==0) {
            throw new RuntimeException('Unrecorded demo pilot scope. Review migration history.');
        }
        if ($i===74 && (int)acts_scalar($db,"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='app_api_profile' AND COLUMN_NAME='profile_revision'")!==0) {
            throw new RuntimeException('Unrecorded API profile generation exists. Inspect before retrying.');
        }
        acts_start_record($db, $key, $sha);
        mysqli_query($db, $sql);
        if (!acts_verify_migration($db, $i + 1)) {
            throw new RuntimeException('Migration verification failed. Inspect before retrying.');
        }
        acts_complete_record($db, $key);
        echo "Applied and verified $key\n";
    }
    if ($completed === count($files)) {
        echo "Already current; no migrations applied.\n";
    }
} catch (Throwable $e) {
    /* Do not emit connection details, SQL payloads, credentials or backtraces. */
    fwrite(STDERR, $e instanceof mysqli_sql_exception
        ? "Database operation failed. Check local configuration and schema history.\n"
        : $e->getMessage() . "\n");
    $exit = 1;
} finally {
    if ($db !== null && $db !== false) {
        mysqli_close($db); /* Session close releases the advisory lock. */
    }
}
exit($exit);
