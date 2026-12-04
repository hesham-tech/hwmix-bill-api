<?php
namespace App\Support;
final class SensitiveData
{
    public static function redact(array $data): array
    {
        $remaining=100;
        return self::walk($data,0,$remaining);
    }
    private static function walk(array $data,int $depth,int &$remaining): array
    {
        if($depth>=6)return ['_truncated'=>true];
        $result=[];
        foreach($data as $key=>$value){
            if(--$remaining<0){$result['_truncated']=true;break;}
            $name=strtolower((string)$key);
            $sensitive=preg_match('/password|passwd|secret|token|api.?key|private.?key|authorization|cookie|session|card|signature|hmac|credentials|config|phone|email|address|street|recipient|account_number/',$name)
                ||preg_match('/(^|_)(pan|iban|cvv|cvc|otp|code)($|_)/',$name);
            $safeKey=is_int($key)?$key:self::text((string)$key,100);
            $result[$safeKey]=$sensitive?'[REDACTED]':(is_array($value)?self::walk($value,$depth+1,$remaining):(is_string($value)?self::text($value,2000):(is_scalar($value)||$value===null?$value:'[REDACTED_OBJECT]')));
        }
        return $result;
    }
    public static function validationErrors(array $errors): array
    {
        $result=[];
        foreach(array_slice($errors,0,100,true) as $field=>$messages){
            $result[self::text((string)$field,100)]=array_map(fn($message)=>self::text((string)$message,1000),array_slice((array)$messages,0,10));
        }
        return $result;
    }
    public static function text(string $value,int $max=4000): string
    {
        $value=mb_strcut(mb_convert_encoding($value,'UTF-8','UTF-8'),0,$max,'UTF-8');
        $value=preg_replace('~[\x00-\x08\x0B-\x1F\x7F]~','',$value) ?? '';
        $value=preg_replace_callback('~https?://[^\s<>"\']+~i',fn($m)=>self::url($m[0]),$value) ?? '';
        $value=preg_replace('~\b(?:Bearer|Basic)\s+[^\s,;"\']+~i','[REDACTED_AUTH]',$value) ?? '';
        $value=preg_replace('~\b(?:password|passwd|pwd|secret|token|otp|api[-_]?key|authorization|cookie|session[-_]?id)["\']?\s*[:=]\s*["\']?[^\s,;}\]"\'&]+~i','[REDACTED]',$value) ?? '';
        $value=preg_replace('~\b(?:sk-[A-Za-z0-9_-]{12,}|AIza[A-Za-z0-9_-]{20,}|eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+)~','[REDACTED]',$value) ?? '';
        return preg_replace('~[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}~','[REDACTED_EMAIL]',$value) ?? '';
    }
    public static function url(?string $value): ?string
    {
        if(!$value)return null;
        try{$parts=parse_url($value);}catch(\Throwable $e){return '[REDACTED_URL]';}
        if(!is_array($parts)||!in_array($parts['scheme']??'', ['http','https'],true)||empty($parts['host'])
            ||!preg_match('/^[a-zA-Z0-9.\[\]:-]{1,253}$/D',$parts['host']))return '[REDACTED_URL]';
        $origin=$parts['scheme'].'://'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
        return strlen($origin)<=255?$origin:'[REDACTED_URL]';
    }
}
