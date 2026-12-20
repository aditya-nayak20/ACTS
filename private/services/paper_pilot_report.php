<?php
declare(strict_types=1);
require_once __DIR__.'/rbac.php';
require_once __DIR__.'/../models/paper_cycle_run.php';

function acts_pilot_dates(mixed $from,mixed $to,?DateTimeImmutable $today=null): array
{
    $utc=new DateTimeZone('UTC');
    $today??=new DateTimeImmutable('today',$utc);
    $last=$today->modify('-1 day')->format('Y-m-d');
    $from??=$last; $to??=$last;
    $parse=static function(mixed $d) use ($utc): DateTimeImmutable {
        if (!is_string($d) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$d)) { throw new InvalidArgumentException('Invalid UTC date.'); }
        $v=DateTimeImmutable::createFromFormat('!Y-m-d',$d,$utc);
        if (!$v || $v->format('Y-m-d')!==$d) { throw new InvalidArgumentException('Invalid UTC date.'); }
        return $v;
    };
    $a=$parse($from); $b=$parse($to);
    if ($a>$b || $b>=$today || $a->diff($b)->days>14 || $a<new DateTimeImmutable('2000-01-01',$utc)) {
        throw new InvalidArgumentException('Choose 1 to 15 complete past UTC days.');
    }
    $dates=[];
    for ($d=$a;$d<=$b;$d=$d->modify('+1 day')) { $dates[]=$d->format('Y-m-d'); }
    return ['from'=>$from,'to'=>$to,'until'=>$b->modify('+1 day')->format('Y-m-d'),'days'=>$dates];
}

function acts_pilot_summary(array $dates,array $rows): array
{
    $byDay=array_column($rows,null,'day'); $days=[];
    foreach ($dates['days'] as $date) {
        $row=$byDay[$date]??[];
        $runs=(int)($row['paper_runs']??0);
        $completed=(int)($row['paper_complete']??0);
        $minutes=(int)($row['completed_minutes']??0);
        $observed=(int)($row['observed_minutes']??0);
        if ($completed>$runs || $minutes>$completed || $minutes>$observed || $observed>1440 || min($runs,$completed,$minutes,$observed)<0) {
            throw new RuntimeException('Invalid cycle evidence.');
        }
        $days[]=['date'=>$date,'expected_minutes'=>1440,'observed_minutes'=>$observed,
            'paper_completed_minutes'=>$minutes,'missing_paper_minutes'=>1440-$minutes,
            'paper_cycles'=>$runs,'paper_incomplete'=>$runs-$completed,
            'sync_cycles'=>(int)($row['sync_runs']??0),'unresolved'=>(int)($row['unresolved']??0)];
    }
    return ['days'=>$days,'complete_day_count'=>count(array_filter($days,static fn(array $d):bool=>
        $d['missing_paper_minutes']===0 && $d['paper_incomplete']===0 && $d['unresolved']===0)),
        'live'=>false,'execution_allowed'=>false];
}

function acts_paper_pilot_report($db,array $session,mixed $from,mixed $to): ?array
{
    $range=acts_pilot_dates($from,$to);
    mysqli_begin_transaction($db,MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    try {
        if (!acts_can($db,$session,'admin.status.view')) { mysqli_rollback($db); return null; }
        $rows=PaperCycleRuns($db,$range+['pilot_range'=>true]);
        $result=acts_pilot_summary($range,$rows);
        mysqli_commit($db);
        return $result;
    } catch (Throwable $e) { mysqli_rollback($db); throw $e; }
}
