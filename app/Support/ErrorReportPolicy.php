<?php
namespace App\Support;
final class ErrorReportPolicy
{
    public const MAX_BODY=1572864;
    public const MAX_FILE=1048576;
    public const MAX_PIXELS=2000000;
    public const MAX_PAYLOAD=16384;
    public static function payload($value): ?array
    {
        if($value===null||$value==='')return null;
        if(is_string($value)){
            if(strlen($value)>self::MAX_PAYLOAD)throw new \InvalidArgumentException('payload');
            try{$value=json_decode($value,true,7,JSON_THROW_ON_ERROR);}catch(\JsonException $e){throw new \InvalidArgumentException('payload');}
        }
        if(!is_array($value))throw new \InvalidArgumentException('payload');
        $nodes=0;self::bounded($value,0,$nodes);
        try{if(strlen(json_encode($value,JSON_THROW_ON_ERROR))>self::MAX_PAYLOAD)throw new \InvalidArgumentException('payload');}
        catch(\JsonException $e){throw new \InvalidArgumentException('payload');}
        $safe=[];
        foreach(['timestamp'=>40,'timezone'=>80,'locale'=>20] as $key=>$max)if(isset($value[$key])&&is_string($value[$key]))$safe[$key]=SensitiveData::text($value[$key],$max);
        if(isset($value['screen'])&&is_array($value['screen']))foreach(['width','height'] as $dimension){$n=$value['screen'][$dimension]??null;if(is_int($n)&&$n>0&&$n<=10000)$safe['screen'][$dimension]=$n;}
        if(isset($value['request'])&&is_array($value['request'])){
            $method=$value['request']['method']??null;
            if(is_string($method)&&in_array(strtoupper($method),['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'],true))$safe['request']['method']=strtoupper($method);
            $status=$value['request']['status']??null;if(is_int($status)&&$status>=100&&$status<=599)$safe['request']['status']=$status;
            if(isset($value['request']['url'])&&is_string($value['request']['url']))$safe['request']['url']=SensitiveData::url($value['request']['url']);
        }
        return $safe;
    }
    private static function bounded(array $value,int $depth,int &$nodes): void
    {
        if($depth>=6)throw new \InvalidArgumentException('payload');
        foreach($value as $key=>$item){if(++$nodes>100||strlen((string)$key)>100)throw new \InvalidArgumentException('payload');
            if(is_array($item))self::bounded($item,$depth+1,$nodes);elseif(!is_scalar($item)&&$item!==null)throw new \InvalidArgumentException('payload');}
    }
}
