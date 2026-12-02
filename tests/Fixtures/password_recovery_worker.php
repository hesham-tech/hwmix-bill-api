<?php
require dirname(__DIR__,2).'/vendor/autoload.php';
require dirname(__DIR__).'/Support/PasswordRecoveryHarness.php';
[$script,$db,$code,$own,$other]=$argv;
$h=new \Tests\Support\PasswordRecoveryHarness(dirname(__DIR__,2),$db);
$events=new \Illuminate\Events\Dispatcher($h->app);$h->connection()->setEventDispatcher($events);
$paused=false;
$h->connection()->listen(function($query)use(&$paused,$own,$other){
    if(!$paused && str_contains($query->sql,'"users"')){
        $paused=true;file_put_contents($own,'ready');$deadline=microtime(true)+8;
        while(!file_exists($other)){if(microtime(true)>$deadline)throw new \RuntimeException('fixture barrier timeout');usleep(10000);}
    }
});
try{(new \App\Services\PasswordRecovery)->reset('user1@example.test',$code,'new-password');echo 'completed';}
catch(\Illuminate\Validation\ValidationException $e){echo 'consumed';}
catch(\Illuminate\Database\QueryException $e){if(!in_array((int)($e->errorInfo[1] ?? 0),[5,6],true))throw $e;echo 'database-contention';}
finally{$h->close();}
