<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('ACTS_ENV')!=='test'||getenv('ACTS_DB_NAME')!=='acts_test') { exit(1); }
require __DIR__.'/../private/config/db.php';
require __DIR__.'/../private/services/paper_pilot_report.php';
function pilot_expect(bool $ok,string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$range=acts_pilot_dates('2001-01-01','2001-01-02');
$db=acts_app_db();
foreach ([
 ['paper',4,'PAPER_CHECK_COMPLETE','2001-01-01 00:01:01'],
 ['paper',4,'PAPER_CHECK_COMPLETE','2001-01-01 00:01:59'],
 ['paper',0,'CHECK_FAILED','2001-01-01 00:02:01'],
 ['sync',4,'SYNC_ONLY','2001-01-01 00:03:01'],
] as [$mode,$state,$outcome,$date]) {
    mysqli_execute_query($db,"INSERT INTO app_paper_cycle_run
        (user,status,created,created_at,modified,modified_at,`by`,mode,outcome)
        VALUES (0,?,?,0,?,0,0,?,?)",[$state,$date,$date,$mode,$outcome]);
}
$r=acts_pilot_summary($range,PaperCycleRuns($db,$range+['pilot_range'=>true]));
pilot_expect($r['days'][0]['paper_completed_minutes']===1 && $r['days'][0]['observed_minutes']===3 &&
    $r['days'][0]['paper_incomplete']===1 && $r['days'][0]['unresolved']===1 &&
    $r['days'][0]['sync_cycles']===1 && $r['days'][1]['missing_paper_minutes']===1440 &&
    $r['complete_day_count']===0 && !$r['execution_allowed'],'Duplicate, sync-only or incomplete minute counted incorrectly.');
foreach ([['2001-01-01','2001-01-16'],['2001-02-31','2001-03-01'],[gmdate('Y-m-d'),gmdate('Y-m-d')]] as [$a,$b]) {
    $refused=false;try { acts_pilot_dates($a,$b); } catch (InvalidArgumentException $e) { $refused=true; }
    pilot_expect($refused,'Invalid pilot range accepted.');
}
// Disposable test fixtures remain reviewed instead of deleting history.
$rows=PaperCycleRuns($db,['unresolved'=>true]);
foreach ($rows as $row) {
    if ($row['created']==='2001-01-01 00:02:01') { PaperCycleRunStat($db,(int)$row['id'],6); }
}
mysqli_close($db);
echo "PASS: pilot evidence rejects incomplete days, deduplicates recorded minutes and never enables live.\n";
