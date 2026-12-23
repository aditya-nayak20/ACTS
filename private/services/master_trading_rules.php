<?php
declare(strict_types=1);

function acts_master_rule_catalog(): array
{
    $catalog=json_decode(file_get_contents(__DIR__.'/../data/master_trading_rules.json'),true,512,JSON_THROW_ON_ERROR);
    $states=['preview','foundation','pending','out_of_scope','manual_review'];
    $counts=array_fill_keys($states,0); $expected=1;
    if (($catalog['schema']??null)!==1 || count($catalog['groups']??[])!==13) { throw new RuntimeException('Invalid rule register.'); }
    foreach ($catalog['groups'] as $index=>$group) {
        if (($group['id']??null)!==$index+1 || !is_string($group['title']??null) || empty($group['rules'])) { throw new RuntimeException('Invalid group.'); }
        foreach ($group['rules'] as $rule) {
            $state=$rule['state']??null;
            if (($rule['id']??null)!==$expected++ || !is_string($rule['title']??null) || trim($rule['title'])==='' ||
                !in_array($state,$states,true) || !is_string($rule['evidence']??null)) { throw new RuntimeException('Invalid rule.'); }
            if (in_array($state,['preview','foundation'],true) && $rule['evidence']==='') { throw new RuntimeException('Missing coverage reference.'); }
            $counts[$state]++;
        }
    }
    if ($expected!==151) { throw new RuntimeException('Incomplete rule register.'); }
    return ['groups'=>$catalog['groups'],'counts'=>$counts,'total'=>150,'execution_allowed'=>false,'live'=>false];
}
