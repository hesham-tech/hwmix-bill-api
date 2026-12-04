<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\{ErrorReportPolicy,SafeDiagnostics};
final class LimitErrorReports
{
    public function handle(Request $request,Closure $next)
    {
        $id=SafeDiagnostics::id($request);
        if((int)$request->server('CONTENT_LENGTH',0)>ErrorReportPolicy::MAX_BODY||strlen($request->getContent())>ErrorReportPolicy::MAX_BODY)
            return new JsonResponse(['message'=>'حجم التقرير أكبر من الحد المسموح.','request_id'=>$id],413);
        $ip=hash('sha256',(string)$request->ip());
        $limits=['errors:minute:'.$ip=>[5,60],'errors:hour:'.$ip=>[20,3600]];
        try{
            $retry=0;
            foreach($limits as $key=>[$max,$seconds])if(RateLimiter::hit($key,$seconds)>$max)$retry=max($retry,RateLimiter::availableIn($key));
            if($retry>0)return new JsonResponse(['message'=>'تم تجاوز حد البلاغات؛ حاول لاحقًا.','request_id'=>$id],429,['Retry-After'=>$retry]);
        }catch(\Throwable $e){SafeDiagnostics::write('error_report_limit_unavailable',503,$e);return new JsonResponse(['message'=>'خدمة البلاغات غير متاحة الآن.','request_id'=>$id],503);}
        return $next($request);
    }
}
