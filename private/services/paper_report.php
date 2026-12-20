<?php
declare(strict_types=1);
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/paper_wallet.php';
require_once __DIR__ . '/../models/priced_paper.php';
require_once __DIR__ . '/../models/auto_paper_event.php';

function acts_report_filters(array $input): array
{
    $type=$input['type']??'fills'; $quote=$input['quote']??'ALL';
    $today=new DateTimeImmutable('today',new DateTimeZone('UTC'));
    $from=$input['from']??$today->modify('-6 days')->format('Y-m-d');
    $to=$input['to']??$today->format('Y-m-d');
    if (!in_array($type,['fills','decisions'],true) || !in_array($quote,['ALL','INR','USDT'],true)) {
        throw new InvalidArgumentException('Select a valid report and quote currency.');
    }
    $parse=static function(mixed $value): DateTimeImmutable {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/',$value)) {
            throw new InvalidArgumentException('Enter valid UTC dates.');
        }
        $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value,new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d')!==$value) { throw new InvalidArgumentException('Enter valid UTC dates.'); }
        return $date;
    };
    $first=$parse($from); $last=$parse($to);
    if ($first>$last || $first->diff($last)->days>30 || $last>$today ||
        $first<new DateTimeImmutable('2000-01-01',new DateTimeZone('UTC'))) {
        throw new InvalidArgumentException('Choose an inclusive range of at most 31 UTC days through today.');
    }
    return ['type'=>$type,'quote'=>$quote,'from'=>$from,'to'=>$to,
        'until'=>$last->modify('+1 day')->format('Y-m-d')];
}

function acts_report_text(string $value): string
{
    // Keep formula-like text inert in spreadsheets; generated numbers use their own formatter.
    return preg_match('/\A(?:[\x00-\x20]*[=+\-@]|[\x00-\x1f])/',$value)===1 ? "'".$value : $value;
}

function acts_report_utc(?int $ms): string
{
    return $ms===null ? '' : gmdate('Y-m-d\TH:i:s\Z',intdiv($ms,1000));
}

function acts_paper_report($db,array $session,array $input): ?array
{
    if (!acts_can($db,$session,'strategy.enable')) { return null; }
    $f=acts_report_filters($input);
    $args=$f+['owner'=>$session['acts_user_id'],'report'=>true];
    $isFills=$f['type']==='fills';
    $rows=$isFills ? PricedFills($db,$args) : AutoPaperEvents($db,$args);
    if (count($rows)>5000) { throw new LengthException('More than 5,000 records; choose a shorter date range.'); }
    $columns=$isFills
        ? ['fill_id','settled_utc','pair','quote_currency','side','lots','strategy_id','closed_candle_open_utc',
            'candle_close','notional','fee','realized_pnl','source','reserved_order_id','auto_plan_id']
        : ['decision_id','recorded_utc','pair','quote_currency','plan_id','strategy_id','reference_kind',
            'reference_utc','outcome','reason','side','fill_id'];
    $content=[$columns];
    foreach ($rows as $row) {
        $pair=$row['pair'];
        $quote=str_ends_with($pair,'_INR') ? 'INR' : (str_ends_with($pair,'_USDT') ? 'USDT' : '');
        $base=[(int)$row['id'],acts_report_text(str_replace(' ','T',$row['created']).'Z'),acts_report_text($pair),$quote];
        if ($isFills) {
            $close=(int)$row['close_micros'];
            $pnl=(int)$row['notional_minor']-(int)$row['fee_minor']-(int)$row['released_cost_minor'];
            $source=$row['auto_plan_id']!==null ? 'automatic_paper' : ($row['priced_order_id']!==null ? 'reserved_paper' : 'manual_paper');
            $content[]=array_merge($base,[acts_report_text($row['side']),(int)$row['lots'],(int)$row['strategy_id'],
                acts_report_utc((int)$row['candle_open_ms']),intdiv($close,1000000).'.'.str_pad((string)($close%1000000),6,'0',STR_PAD_LEFT),
                acts_demo_amount((int)$row['notional_minor']),acts_demo_amount((int)$row['fee_minor']),
                $row['side']==='sell' ? acts_demo_amount($pnl) : '',$source,
                $row['priced_order_id']===null ? '' : (int)$row['priced_order_id'],
                $row['auto_plan_id']===null ? '' : (int)$row['auto_plan_id']]);
        } else {
            $content[]=array_merge($base,[(int)$row['plan_id'],(int)$row['strategy_id'],acts_report_text($row['bucket_kind']),
                acts_report_utc((int)$row['bucket_ms']),acts_report_text($row['outcome']),acts_report_text($row['reason']),
                acts_report_text($row['side']??''),$row['fill_id']===null ? '' : (int)$row['fill_id']]);
        }
    }
    return ['filename'=>'acts-demo-'.$f['type'].'-'.$f['quote'].'-'.$f['from'].'-to-'.$f['to'].'.csv','lines'=>$content];
}

function acts_paper_write_csv($stream,array $lines): void
{
    foreach ($lines as $line) {
        if (fputcsv($stream,$line,',','"','',"\r\n")===false) { throw new RuntimeException('CSV output failed.'); }
    }
}
