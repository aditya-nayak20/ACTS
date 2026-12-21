<?php
declare(strict_types=1);
require_once __DIR__.'/../adapters/demo_market.php';
require_once __DIR__.'/../models/demo_auto_plan.php';
require_once __DIR__.'/rbac.php';

function acts_demo_chart_parse(string $provider,string $symbol,string $interval,array $reply,int $now): ?array
{
    $step=acts_history_interval($interval);
    if (!acts_demo_provider($provider)||!acts_demo_symbol($symbol)||$step===null||
        ($reply['status']??null)!==200||!is_string($reply['body']??null)||strlen($reply['body'])>65536) { return null; }
    try { $data=json_decode($reply['body'],true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING); } catch(Throwable $e) { return null; }
    if ($provider==='bybit_demo') {
        if (($data['retCode']??null)!==0||($data['result']['category']??null)!=='spot'||($data['result']['symbol']??null)!==$symbol) { return null; }
        $data=$data['result']['list']??null;
    }
    if (!is_array($data)||!array_is_list($data)||count($data)>100) { return null; }
    $bars=[];$seen=[];
    foreach($data as $r) {
        if (!is_array($r)||!array_is_list($r)||count($r)<7) { return null; }
        $t=$r[0];if(is_string($t)&&preg_match('/\A[0-9]{13}\z/',$t)){$t=(int)$t;}
        if (!is_int($t)||$t<1000000000000||$t>$now||$t%$step!==0||isset($seen[$t])||
            ($provider==='binance_testnet'&&(!is_int($r[6])||$r[6]!==$t+$step-1))) { return null; }
        $seen[$t]=true;
        if ($t+$step>$now) { continue; }
        $bar=acts_history_bar('B-'.substr($symbol,0,-4).'_USDT',$interval,
            ['open_time_ms'=>$t,'open'=>$r[1],'high'=>$r[2],'low'=>$r[3],'close'=>$r[4],'volume'=>$r[5]],$now);
        if ($bar===null) { return null; }
        unset($bar['pair'],$bar['interval'],$bar['fetched_ms']);$bars[$t]=$bar;
    }
    ksort($bars,SORT_NUMERIC);$candles=array_values($bars);$gaps=0;$last=null;
    foreach($candles as $bar){if($last!==null&&$bar['open_time_ms']!==$last+$step){$gaps++;}$last=$bar['open_time_ms'];}
    return ['provider'=>$provider,'symbol'=>$symbol,'interval'=>$interval,'candles'=>$candles,
        'gaps'=>$gaps,'state'=>$last===null?'missing':($now-$last-$step>max(120000,$step*2)?'stale':'fresh'),
        'checked_ms'=>$now,'execution_allowed'=>false,'live'=>false];
}

function acts_demo_chart_plan($db,array $session,int $id): ?array
{
    if (!acts_can($db,$session,'admin.status.view')||!acts_can($db,$session,'risk.control')) { return null; }
    $p=DemoAutoPlan($db,$id);
    return $p!==null&&(int)$p['user']===$session['acts_user_id']&&acts_demo_provider($p['provider'])&&acts_demo_symbol($p['symbol'])?$p:null;
}
