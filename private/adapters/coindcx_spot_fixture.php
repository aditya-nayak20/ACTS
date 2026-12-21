<?php
declare(strict_types=1);
require_once __DIR__.'/../services/live_order_contract.php';

/* Synthetic contract only. No transport, account credentials, live order or cancel functions. */
function acts_spot_fixture_allowed(): bool
{
    return PHP_SAPI==='cli' && getenv('ACTS_ENV')==='test' && getenv('ACTS_DB_NAME')==='acts_test';
}

function acts_spot_fixture_request(string $operation,array $intent,int $timestamp): array
{
    if (!acts_spot_fixture_allowed()) { throw new RuntimeException('Spot fixture only.'); }
    if ($timestamp<1000000000000||$timestamp>9999999999999||
        !acts_live_contract_client_id($intent['client_order_id']??null)) {
        throw new InvalidArgumentException('Invalid fixture identity or time.');
    }
    $client=json_encode($intent['client_order_id'],JSON_THROW_ON_ERROR);
    if ($operation==='status') {
        $path='/exchange/v1/orders/status';
        $body='{"client_order_id":'.$client.',"timestamp":'.$timestamp.'}';
    } elseif ($operation==='create') {
        $probe=['id'=>'1','order_type'=>'limit_order','status'=>'init','remaining_quantity'=>$intent['total_quantity']??null,
            'updated_at'=>$timestamp,'client_order_id'=>$intent['client_order_id'],'market'=>$intent['market']??null,
            'side'=>$intent['side']??null,'total_quantity'=>$intent['total_quantity']??null,'price_per_unit'=>$intent['price_per_unit']??null];
        if (acts_live_contract_observation($intent,$probe)===null) { throw new InvalidArgumentException('Invalid synthetic limit order.'); }
        $path='/exchange/v1/orders/create';
        // Validated decimal lexemes are emitted directly, without a floating-point conversion.
        $body='{"side":'.json_encode($intent['side'],JSON_THROW_ON_ERROR).',"order_type":"limit_order","market":'.
            json_encode($intent['market'],JSON_THROW_ON_ERROR).',"price_per_unit":'.$intent['price_per_unit'].
            ',"total_quantity":'.$intent['total_quantity'].',"timestamp":'.$timestamp.',"client_order_id":'.$client.'}';
    } else { throw new InvalidArgumentException('Unsupported fixture operation.'); }
    return ['path'=>$path,'method'=>'POST','body'=>$body,
        'headers'=>['Content-Type'=>'application/json','X-AUTH-APIKEY'=>'fixture-key-not-real',
            'X-AUTH-SIGNATURE'=>hash_hmac('sha256',$body,'fixture-secret-not-real')],
        'transport_allowed'=>false,'execution_allowed'=>false];
}

/* Parse already validated bounded JSON while preserving every numeric lexeme and rejecting duplicate keys.
   Object/array types remain distinct. No provider payload is logged or returned on failure. */
function acts_spot_json_value(array $tokens,int &$i,int $depth): mixed
{
    if ($depth>16||!isset($tokens[$i])) { throw new RuntimeException('Invalid JSON structure.'); }
    $token=$tokens[$i++];
    if ($token==='{') {
        $object=new stdClass();$seen=[];
        if (($tokens[$i]??null)==='}') { $i++;return $object; }
        do {
            $raw=$tokens[$i++]??'';
            $key=json_decode($raw,true,2,JSON_THROW_ON_ERROR);
            if (!is_string($key)||isset($seen[$key])||($tokens[$i++]??null)!==':') { throw new RuntimeException('Duplicate or invalid object member.'); }
            $seen[$key]=true;
            $object->{$key}=acts_spot_json_value($tokens,$i,$depth+1);
            $end=$tokens[$i++]??null;
        } while ($end===',');
        if ($end!=='}') { throw new RuntimeException('Invalid object.'); }
        return $object;
    }
    if ($token==='[') {
        $list=[];
        if (($tokens[$i]??null)===']') { $i++;return $list; }
        do { $list[]=acts_spot_json_value($tokens,$i,$depth+1);$end=$tokens[$i++]??null; } while ($end===',');
        if ($end!==']') { throw new RuntimeException('Invalid array.'); }
        return $list;
    }
    if ($token[0]==='"') { return json_decode($token,true,2,JSON_THROW_ON_ERROR); }
    return match($token) {'true'=>true,'false'=>false,'null'=>null,default=>$token};
}
function acts_spot_lossless_json(string $raw,int $maxBytes=65536,int $maxTokens=4096): mixed
{
    if ($maxBytes<1||$maxBytes>4194304||$maxTokens<1||$maxTokens>350000||$raw===''||strlen($raw)>$maxBytes) { throw new RuntimeException('Response size invalid.'); }
    json_decode($raw,false,16,JSON_THROW_ON_ERROR);
    $pattern=<<<'REGEX'
~"(?:\\.|[^"\\])*"|-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null|[{}\[\]:,]~
REGEX;
    if (preg_match_all($pattern,$raw,$m)===false||count($m[0])>$maxTokens) { throw new RuntimeException('Response token limit.'); }
    $i=0;$result=acts_spot_json_value($m[0],$i,0);
    if ($i!==count($m[0])) { throw new RuntimeException('Unexpected JSON tokens.'); }
    return $result;
}
function acts_spot_decimal(mixed $value): ?string
{
    if (!is_string($value)||strlen($value)>80||
        !preg_match('/\A(0|[1-9][0-9]*)(?:\.([0-9]+))?(?:[eE]([+-]?[0-9]{1,2}))?\z/',$value,$m)) { return null; }
    $digits=$m[1].($m[2]??'');$point=strlen($m[1])+(int)($m[3]??0);
    if ($point< -40||$point>80) { return null; }
    if ($point<=0) { $whole='0';$fraction=str_repeat('0',-$point).$digits; }
    elseif ($point>=strlen($digits)) { $whole=$digits.str_repeat('0',$point-strlen($digits));$fraction=''; }
    else { $whole=substr($digits,0,$point);$fraction=substr($digits,$point); }
    $whole=ltrim($whole,'0');if ($whole==='') { $whole='0'; }
    $fraction=rtrim($fraction,'0');
    $out=$whole.($fraction===''?'':'.'.$fraction);
    return acts_live_contract_quantity($out)===null?null:$out;
}
function acts_spot_fixture_observation(string $operation,array $intent,int $http,string $raw): ?array
{
    if (!acts_spot_fixture_allowed()||!in_array($operation,['create','status'],true)||
        !in_array($http,[200,201],true)) { return null; }
    try {
        $parsed=acts_spot_lossless_json($raw);
        if ($operation==='create') {
            if (!$parsed instanceof stdClass||!is_array($parsed->orders??null)||count($parsed->orders)!==1) { return null; }
            $parsed=$parsed->orders[0];
        }
        if (!$parsed instanceof stdClass) { return null; }
        $row=(array)$parsed;$out=[];
        foreach (['id','client_order_id','market','side','order_type','status'] as $field) {
            if (!is_string($row[$field]??null)) { return null; }
            $out[$field]=$row[$field];
        }
        foreach (['total_quantity','price_per_unit','remaining_quantity'] as $key) {
            $out[$key]=acts_spot_decimal($row[$key]??null);
            if ($out[$key]===null) { return null; }
        }
        $stamp=$row['updated_at']??null;
        if (!is_string($stamp)||preg_match('/\A[1-9][0-9]{12}\z/',$stamp)!==1) { return null; }
        $out['updated_at']=(int)$stamp;
        return acts_live_contract_observation($intent,$out)===null?null:$out;
    } catch (Throwable $e) { return null; }
}
