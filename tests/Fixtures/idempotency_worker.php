<?php
$root=dirname(__DIR__,2);require $root.'/vendor/autoload.php';require $root.'/tests/Support/IdempotencyHarness.php';
[$script,$database,$cache,$mode,$marker]=$argv;
$fault=$mode==='after_commit_crash'?'after_commit_crash':($mode==='no_cache_race'?'all':'');
$h=new Tests\Support\IdempotencyHarness($root,$database,$fault?null:$cache,$fault);
if($mode==='lease_hold')config(['idempotency.lock_seconds'=>1,'idempotency.max_processing_seconds'=>40]);
$request=$h->request('/api/v1/process-fixture',headers:['X-Idempotency-Key'=>'process-key']);
if($mode==='no_cache_race'){
    file_put_contents($marker.'.ready','ready');$deadline=microtime(true)+15;
    while(!is_file(dirname($marker).'/start.go')){if(microtime(true)>$deadline)throw new RuntimeException('fixture-start-timeout');usleep(10000);}
}
$response=(new App\Services\RequestIdempotency())->handle($request,function()use($h,$mode,$marker){
    $id=$h->effect();file_put_contents($marker,'handler-entered');
    if($mode==='no_cache_race')usleep(100000);
    if($mode==='before_commit_crash')exit(24);
    if(in_array($mode,['hold','lease_hold'],true)){
        $deadline=microtime(true)+30;
        while(!is_file($marker.'.release')){
            if(microtime(true)>$deadline)throw new RuntimeException('fixture-release-timeout');
            usleep(10000);
        }
    }
    return new Illuminate\Http\JsonResponse(['effect'=>$id],201);
});
echo json_encode(['status'=>$response->getStatusCode(),'body'=>json_decode($response->getContent(),true),
    'logs'=>array_column($h->app['log']->records,1)],JSON_THROW_ON_ERROR)."\n";
