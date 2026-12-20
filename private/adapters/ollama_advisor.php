<?php
declare(strict_types=1);

function acts_local_advisor_model(): ?string
{
    $model = getenv('ACTS_OLLAMA_MODEL');
    if (getenv('ACTS_ENABLE_LOCAL_AI')!=='1' || !is_string($model) ||
        !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,63}\z/',$model) ||
        stripos($model,'cloud')!==false) {
        return null;
    }
    return $model;
}

/* One optional local provider, no tools, no credentials, no remote URL. */
function acts_ollama_choose(array $input): string
{
    $model=acts_local_advisor_model();
    if ($model===null || !extension_loaded('curl')) { throw new RuntimeException('Local provider unavailable.'); }
    $ids=$input['candidate_ids']??[];
    if (!is_array($ids) || !$ids || count($ids)>50 ||
        $ids!==array_values(array_filter($ids,static fn($id)=>is_int($id) && $id>0))) {
        throw new RuntimeException('Invalid local candidate list.');
    }
    $schema=['type'=>'object','properties'=>[
        'strategy_id'=>['enum'=>[...$ids,null]],
        'reason'=>['type'=>'string','enum'=>['approved_candidate','abstain']]],
        'required'=>['strategy_id','reason'],'additionalProperties'=>false];
    $payload=json_encode(['model'=>$model,'stream'=>false,'format'=>$schema,
        'system'=>'This is a non-executing fictional paper review. Select one of the listed candidate IDs only if suitable for review, or abstain. For a listed ID, use reason approved_candidate. For null, use reason abstain. Never return financial recommendations, order instructions, parameters, or free text.',
        'prompt'=>json_encode($input,JSON_THROW_ON_ERROR),
        'options'=>['temperature'=>0,'num_predict'=>120]],JSON_THROW_ON_ERROR);
    $curl=curl_init('http://127.0.0.1:11434/api/generate');
    $body='';
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,CURLOPT_NOPROXY=>'*',
        CURLOPT_CONNECTTIMEOUT_MS=>1500,CURLOPT_TIMEOUT_MS=>12000,
        CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$body): int {
            if (strlen($body)+strlen($chunk)>65536) { return 0; }
            $body.=$chunk;
            return strlen($chunk);
        }]);
    $ok=curl_exec($curl);
    $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($ok===false || $status!==200) { throw new RuntimeException('Local provider unavailable.'); }
    $raw=json_decode($body,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($raw) || ($raw['done']??null)!==true || !is_string($raw['response']??null)) {
        throw new RuntimeException('Invalid local provider response.');
    }
    return $raw['response'];
}
