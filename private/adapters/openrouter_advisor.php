<?php
declare(strict_types=1);

function acts_openrouter_key(): ?string
{
    $key=getenv('ACTS_OPENROUTER_API_KEY');
    return getenv('ACTS_ENABLE_OPENROUTER')==='1' && is_string($key) &&
        preg_match('/\A[!-~]{16,256}\z/',$key)===1 ? $key : null;
}

function acts_openrouter_payload(string $quote,int $slots): array
{
    if (!in_array($quote,['INR','USDT'],true) || $slots<1 || $slots>50) {
        throw new InvalidArgumentException('Invalid review context.');
    }
    return [
        'model'=>'openrouter/free',
        'stream'=>false,
        'max_tokens'=>120,
        'provider'=>[
            'require_parameters'=>true,'data_collection'=>'deny',
            'max_price'=>['prompt'=>0,'completion'=>0,'request'=>0],
        ],
        'messages'=>[
            ['role'=>'system','content'=>'You are reviewing fictional paper strategy slots, not trading. Return a single candidate_slot integer from the supplied range or zero to abstain. Abstract slot labels do not indicate quality. Abstain when you lack evidence. No trade directions, financial advice, or free text.'],
            ['role'=>'user','content'=>json_encode(['context'=>'fictional_paper_review','quote'=>$quote,'maximum_slot'=>$slots],JSON_THROW_ON_ERROR)],
        ],
        'response_format'=>['type'=>'json_schema','json_schema'=>[
            'name'=>'paper_review','strict'=>true,
            'schema'=>['type'=>'object','properties'=>['candidate_slot'=>['type'=>'integer','enum'=>range(0,$slots)]],
                'required'=>['candidate_slot'],'additionalProperties'=>false],
        ]],
    ];
}

function acts_openrouter_slot(string $raw,int $slots): int
{
    if ($slots<1 || $slots>50 || strlen($raw)>65536) { throw new RuntimeException('Invalid free response.'); }
    $json=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $cost=$json['usage']['cost']??null;
    $free=((is_int($cost) || is_float($cost)) && (float)$cost===0.0) ||
        (is_string($cost) && preg_match('/\A0(?:\.0+)?\z/',$cost)===1);
    if (!$free || !is_array($json['choices']??null) || count($json['choices'])!==1) {
        throw new RuntimeException('Free review not verified.');
    }
    $choice=$json['choices'][0]??null;
    $text=$choice['message']['content']??null;
    if (($choice['finish_reason']??null)!=='stop' || !is_string($text) || strlen($text)>1024) {
        throw new RuntimeException('Invalid free review response.');
    }
    $decision=json_decode($text,true,8,JSON_THROW_ON_ERROR);
    $slot=$decision['candidate_slot']??null;
    if (!is_array($decision) || count($decision)!==1 || !is_int($slot) || $slot<0 || $slot>$slots) {
        throw new RuntimeException('Invalid paper review slot.');
    }
    return $slot;
}

/* Single fixed HTTPS endpoint and payload builder; no caller-supplied URL or model. */
function acts_openrouter_exchange(string $key,string $quote,int $slots): array
{
    if (preg_match('/\A[!-~]{16,256}\z/',$key)!==1 || !extension_loaded('curl')) {
        throw new RuntimeException('Free advisor is off.');
    }
    $payload=json_encode(acts_openrouter_payload($quote,$slots),JSON_THROW_ON_ERROR);
    $request=curl_init('https://openrouter.ai/api/v1/chat/completions');
    $response='';
    curl_setopt_array($request,[
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT_MS=>3000,CURLOPT_TIMEOUT_MS=>18000,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json','Accept: application/json'],
        CURLOPT_WRITEFUNCTION=>static function ($handle,string $chunk) use (&$response): int {
            if (strlen($response)+strlen($chunk)>65536) { return 0; }
            $response.=$chunk;
            return strlen($chunk);
        },
    ]);
    $ok=curl_exec($request);
    $status=curl_getinfo($request,CURLINFO_RESPONSE_CODE);
    curl_close($request);
    return ['connected'=>$ok!==false,'status'=>$status,'body'=>$response];
}

function acts_openrouter_review_slot(string $quote,int $slots): int
{
    $key=acts_openrouter_key();
    if ($key===null) { throw new RuntimeException('Free advisor is off.'); }
    $response=acts_openrouter_exchange($key,$quote,$slots);
    if (!$response['connected'] || $response['status']!==200) { throw new RuntimeException('Free OpenRouter unavailable.'); }
    return acts_openrouter_slot($response['body'],$slots);
}
