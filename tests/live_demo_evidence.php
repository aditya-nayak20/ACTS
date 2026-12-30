<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit(1);}
require __DIR__.'/../private/services/live_demo_evidence.php';
function live_demo_check(bool $ok,string $label):void{if(!$ok){throw new RuntimeException($label);}echo "PASS: $label\n";}
$start=new DateTimeImmutable('2026-12-01',new DateTimeZone('UTC'));
$day=static fn(int $n):array=>['date'=>$start->modify("+$n day")->format('Y-m-d'),'started_minutes'=>1440,'finished_minutes'=>1440,
    'missing_finished_minutes'=>0,'incomplete_runs'=>0,'review_runs'=>0];
$days=array_map($day,range(0,14));
$r=acts_live_demo_window($days);
live_demo_check($r['valid']&&$r['complete_days']===15&&$r['longest_run']===15&&$r['review_required']&&!$r['execution_allowed'],'Complete synthetic coverage cannot unlock live');
$gap=$days; unset($gap[7]);$r=acts_live_demo_window(array_values($gap));
live_demo_check($r['valid']&&$r['longest_run']===7&&$r['complete_days']===14,'Missing UTC date breaks continuity');
$partial=$days;$partial[4]['finished_minutes']=1439;$partial[4]['missing_finished_minutes']=1;
live_demo_check(acts_live_demo_window($partial)['longest_run']===10,'Partial day breaks streak');
$review=$days;$review[7]['review_runs']=1;
live_demo_check(acts_live_demo_window($review)['longest_run']===7,'Review-required runs break streak');
$incomplete=$days;$incomplete[7]['incomplete_runs']=1;
live_demo_check(acts_live_demo_window($incomplete)['longest_run']===7,'Incomplete run breaks streak');
$duplicate=$days;$duplicate[7]=$duplicate[6];
live_demo_check(!acts_live_demo_window($duplicate)['valid'],'Duplicate day not double-counted');
$invalid=$days;$invalid[0]['date']='2026-11-31';
live_demo_check(!acts_live_demo_window($invalid)['valid'],'Invalid calendar date rejected');
$overflow=$days;$overflow[]=$day(15);
live_demo_check(!acts_live_demo_window($overflow)['valid'],'Oversized pilot window rejected');
$inflated=$days;$inflated[7]['finished_minutes']=1441;
live_demo_check(acts_live_demo_window($inflated)['longest_run']===7,'Inflated minute count not accepted');
live_demo_check(acts_live_demo_window([])['longest_run']===0,'No pilot records means no coverage');
