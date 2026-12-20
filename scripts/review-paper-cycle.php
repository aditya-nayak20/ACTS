<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { exit(64); }
require __DIR__ . '/../private/config/db.php';
require __DIR__ . '/../private/services/paper_cycle.php';
$id=$argc===3 && $argv[1]==='--acknowledge-reviewed' ? filter_var($argv[2],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : false;
if (($argc!==1 && $id===false) || !in_array(getenv('ACTS_ENV'),['local','test'],true)) { exit(64); }
try {
    $db=acts_app_db();
    if ($id!==false) {
        if (!acts_paper_cycle_acknowledge($db,$id)) {
            fwrite(STDERR,"Recovery not acknowledged. Pause paper entries and review the interrupted run.\n"); exit(2);
        }
        echo "Recovery acknowledged; Emergency Stop remains unchanged.\n";
    } else {
        echo json_encode(['unresolved'=>PaperCycleRuns($db,['unresolved'=>true]),
            'recent'=>PaperCycleRuns($db,[]),'live'=>false],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
    }
    mysqli_close($db);
} catch (Throwable $e) { fwrite(STDERR,"Cycle recovery check unavailable.\n"); exit(1); }
