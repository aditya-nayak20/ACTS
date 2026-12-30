<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' || getenv('ACTS_ENV')!=='test' ||
    !in_array(getenv('ACTS_DB_NAME'),['acts_test','acts_test_upgrade','acts_test_restore'],true)) {
    exit(1);
}
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_reconcile.php';

function fingerprint_rows($db,string $query): array
{
    return mysqli_fetch_all(mysqli_query($db,$query),MYSQLI_ASSOC);
}

$mode=$argv[1] ?? '';
$db=acts_app_db();
if ($mode==='business') {
    /* Hash only fixture records. No passwords, wallet contents or dumps go to console. */
    $selected=['app_user','app_strategy','app_user_strategy','app_paper_wallet',
        'app_paper_order','app_paper_ledger','app_risk_control'];
    $data=[];
    foreach ($selected as $table) {
        // The new read-only seed may be present only on the upgraded installation.
        $where=match($table) {
            'app_strategy'=>" WHERE strategy_key<>'DEMO_PRICED_USDT'",
            'app_risk_control'=>" WHERE control_key<>'paper_drawdown_buy_gate'",
            default=>'',
        };
        $columns=$table==='app_strategy'
            ? 'id,user,status,created,created_at,modified,modified_at,`by`,strategy_key,version,title,quote_currency'
            : '*';
        $data[$table]=fingerprint_rows($db,"SELECT $columns FROM $table$where ORDER BY id");
    }
    if (count($data['app_user'])!==3 || count($data['app_paper_wallet'])!==2 ||
        count($data['app_paper_order'])!==2 || count($data['app_paper_ledger'])!==4 ||
        (int)($data['app_risk_control'][0]['status'] ?? -1)!==0) { exit(1); }
    foreach ($data['app_paper_wallet'] as $wallet) {
        if (!acts_paper_reconcile($db,(int)$wallet['user'],$wallet)['matched']) { exit(1); }
    }
} elseif ($mode==='contract') {
    /* Ignore row counts, timestamps and auto-increment counters in schema comparison. */
    $data=[
        fingerprint_rows($db,"SELECT TABLE_NAME,ENGINE,TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME"),
        fingerprint_rows($db,"SELECT TABLE_NAME,ORDINAL_POSITION,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,
            COLUMN_DEFAULT,EXTRA,CHARACTER_SET_NAME,COLLATION_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION"),
        fingerprint_rows($db,"SELECT TABLE_NAME,INDEX_NAME,NON_UNIQUE,SEQ_IN_INDEX,COLUMN_NAME,SUB_PART,INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            ORDER BY TABLE_NAME,INDEX_NAME,SEQ_IN_INDEX"),
        fingerprint_rows($db,"SELECT migration_key,checksum,status FROM app_migration ORDER BY id"),
    ];
    if (count($data[3])!==count(glob(dirname(__DIR__).'/sql/migrations/*.sql') ?: [])) { exit(1); }
    foreach ($data[3] as $m) { if ((int)$m['status']!==4) { exit(1); } }
} else {
    exit(1);
}
mysqli_close($db);
echo hash('sha256',json_encode($data,JSON_THROW_ON_ERROR)) . PHP_EOL;
