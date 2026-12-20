<?php
declare(strict_types=1);
require_once __DIR__ . '/paper_report.php';

function acts_paper_daily($db,array $session,mixed $date=null): ?array
{
    $date??=gmdate('Y-m-d');
    $f=acts_report_filters(['from'=>$date,'to'=>$date]);
    mysqli_query($db,'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'strategy.enable')) { mysqli_rollback($db); return null; }
        $args=$f+['owner'=>$session['acts_user_id'],'report'=>true];
        $fills=PricedFills($db,$args);
        $decisions=AutoPaperEvents($db,$args);
        if (count($fills)>5000 || count($decisions)>5000) { throw new LengthException('Too many records for a complete daily summary.'); }
        $zero=['fills'=>0,'manual'=>0,'reserved'=>0,'automatic'=>0,'fees_minor'=>0,'realized_minor'=>0,
            'no_trade'=>0,'no_signal'=>0,'decision_fill'=>0];
        $groups=['INR'=>$zero,'USDT'=>$zero];
        $quote=static function(string $pair): string {
            if (str_ends_with($pair,'_INR')) { return 'INR'; }
            if (str_ends_with($pair,'_USDT')) { return 'USDT'; }
            throw new RuntimeException('Unknown report currency.');
        };
        foreach ($fills as $row) {
            $g=&$groups[$quote($row['pair'])];
            $g['fills']++;
            $g[$row['auto_plan_id']!==null ? 'automatic' : ($row['priced_order_id']!==null ? 'reserved' : 'manual')]++;
            $g['fees_minor']+=(int)$row['fee_minor'];
            if ($row['side']==='sell') {
                $g['realized_minor']+=(int)$row['notional_minor']-(int)$row['fee_minor']-(int)$row['released_cost_minor'];
            }
            unset($g);
        }
        foreach ($decisions as $row) {
            $key=match($row['outcome']) {'fill'=>'decision_fill','no_trade'=>'no_trade','no_signal'=>'no_signal',
                default=>throw new RuntimeException('Unknown decision outcome.')};
            $groups[$quote($row['pair'])][$key]++;
        }
        mysqli_commit($db);
        return ['date'=>$f['from'],'groups'=>$groups,'live'=>false];
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}
