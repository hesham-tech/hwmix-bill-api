<?php
namespace App\Support;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
final class SafeDiagnostics
{
    public static function id(?Request $request=null): string
    {
        $request ??= app()->bound('request') ? request() : null;
        $id=$request?->attributes->get('_safe_request_id');
        if(!is_string($id)||!preg_match('/^[a-f0-9-]{36}$/D',$id))$id=(string)Str::uuid();
        $request?->attributes->set('_safe_request_id',$id);
        return $id;
    }
    public static function write(string $event,int $status,?\Throwable $exception=null): string
    {
        $request=app()->bound('request')?request():null;$id=self::id($request);
        $route=$request?->route();$method=$request?->method();
        $context=['request_id'=>$id,'status'=>$status,'method'=>in_array($method,['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'],true)?$method:'OTHER',
            'route'=>$route instanceof Route ? substr($route->uri(),0,200) : 'unmatched'];
        if($exception){
            $class=get_class($exception);
            $context['exception_class']=preg_match('/^[A-Za-z_\\\\][A-Za-z0-9_\\\\]{0,180}$/D',$class)?$class:'Throwable';
            $context['exception_site']=substr(hash('sha256',$exception->getFile().':'.$exception->getLine()),0,24);
        }
        $event=preg_match('/^[a-z0-9_.]{1,60}$/D',$event)?$event:'diagnostic';
        try{Log::log($status>=500?'error':($status>=400?'warning':'info'),'api.'.$event,$context);}catch(\Throwable $ignored){}
        return $id;
    }
}
