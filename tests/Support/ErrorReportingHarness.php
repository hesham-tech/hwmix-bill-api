<?php
namespace Tests\Support;
use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Http\{Request,JsonResponse};
use Illuminate\Auth\{AuthManager,GenericUser};
use Illuminate\Routing\Router;
use Illuminate\Events\Dispatcher;

class ErrorReportingUser extends GenericUser
{
    public array $permissions=['admin.super'];
    public function hasPermissionTo($permission): bool{return in_array($permission,$this->permissions,true);}
    public function checkPermissionTo($permission): bool{return $this->hasPermissionTo($permission);}
}
final class ErrorReportingHarness
{
    public Application $app;
    public Capsule $db;
    public Router $router;
    public string $temp;
    public string $root;
    public object $logger;
    public ErrorReportingUser $user;
    public function __construct()
    {
        if(!class_exists('Log',false))class_alias(\Illuminate\Support\Facades\Log::class,'Log');
        $this->root=dirname(__DIR__,2);$this->temp=sys_get_temp_dir().'/hwnix-errors-test-'.bin2hex(random_bytes(8));mkdir($this->temp);
        $this->app=new Application($this->temp);
        $this->app->instance('config',new Repository([
            'app'=>['env'=>'testing','debug'=>true,'key'=>'fixture'],
            'auth'=>['defaults'=>['guard'=>'sanctum'],'guards'=>['sanctum'=>['driver'=>'fixture']]],
            'permissions_keys'=>require $this->root.'/config/permissions_keys.php',
            'filesystems'=>['default'=>'local','disks'=>['local'=>['driver'=>'local','root'=>$this->temp.'/private','throw'=>true],
                'public'=>['driver'=>'local','root'=>$this->temp.'/public','throw'=>true]]],
            'cache'=>['default'=>'array','stores'=>['array'=>['driver'=>'array']]],
        ]));
        $this->app->instance('files',new \Illuminate\Filesystem\Filesystem);
        Facade::clearResolvedInstances();Facade::setFacadeApplication($this->app);
        $events=new Dispatcher($this->app);$this->app->instance('events',$events);
        $this->db=new Capsule($this->app);$this->db->addConnection(['driver'=>'sqlite','database'=>':memory:','foreign_key_constraints'=>true]);
        $this->db->setEventDispatcher($events);$this->db->bootEloquent();Model::clearBootedModels();
        $this->app->instance('db',$this->db->getDatabaseManager());$this->app->instance('db.schema',$this->db->getConnection()->getSchemaBuilder());
        $this->db->getConnection()->statement('CREATE TABLE users(id INTEGER PRIMARY KEY)');
        $this->db->getConnection()->statement('CREATE TABLE companies(id INTEGER PRIMARY KEY)');
        $this->db->getConnection()->statement('CREATE TABLE branches(id INTEGER PRIMARY KEY,company_id INTEGER)');
        $this->db->getConnection()->table('users')->insert(['id'=>7]);$this->db->getConnection()->table('companies')->insert(['id'=>1]);
        $this->db->getConnection()->table('branches')->insert(['id'=>10,'company_id'=>1]);
        foreach(['2026_01_15_000001_create_error_reports_table','2026_01_15_110435_add_user_notes_to_error_reports_table',
            '2026_01_25_074530_add_screenshot_url_to_error_reports_table','2026_05_09_045811_add_branch_id_to_error_reports_table'] as $file)
            (require $this->root.'/database/migrations/'.$file.'.php')->up();
        $translator=new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader,'en');
        $this->app->instance('validator',new \Illuminate\Validation\Factory($translator,$this->app));
        Request::macro('validate',function($rules,$messages=[]){return app('validator')->make($this->all(),$rules,$messages)->validate();});
        $this->logger=new class extends \Psr\Log\AbstractLogger{
            public array $records=[];public bool $fail=false;
            public function log($level,string|\Stringable $message,array $context=[]): void{if($this->fail)throw new \RuntimeException('fixture-log-outage');$this->records[]=[$level,(string)$message,$context];}
        };
        $this->app->instance('log',$this->logger);
        $this->app->instance('filesystem',new \Illuminate\Filesystem\FilesystemManager($this->app));
        $cache=new \Illuminate\Cache\CacheManager($this->app);$this->app->instance('cache',$cache);
        $this->app->instance(\Illuminate\Cache\RateLimiter::class,new \Illuminate\Cache\RateLimiter($cache->store()));
        $responses=\Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn($data=[],$status=200,$headers=[],$options=0)=>new JsonResponse($data,$status,$headers,$options));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,$responses);
        $this->user=new ErrorReportingUser(['id'=>7,'active_company_id'=>1,'branch_id'=>10]);
        $auth=new AuthManager($this->app);$auth->viaRequest('fixture',fn(Request $r)=>$r->bearerToken()==='fixture' ? $this->user : null);
        $this->app->instance('auth',$auth);
        $this->router=new Router($events,$this->app);$this->app->instance('router',$this->router);
        $this->request(Request::create('/api/v1/error-reports','POST'));
        $this->app->resolving(\Illuminate\Foundation\Http\FormRequest::class,function($form,$app){\Illuminate\Foundation\Http\FormRequest::createFrom($app['request'],$form);$form->setContainer($app);});
        $this->app->afterResolving(\Illuminate\Contracts\Validation\ValidatesWhenResolved::class,fn($form)=>$form->validateResolved());
        require $this->root.'/routes/error_reports.php';
        $this->router->get('/api/v1/error-reports/{id}/screenshot',[\App\Http\Controllers\Api\ErrorReportController::class,'screenshot']);

    }
    public function request(Request $r): void
    {
        $r->headers->set('Accept','application/json');$r->setUserResolver(fn($guard=null)=>$this->app['auth']->guard($guard)->user());
        $this->app->instance('request',$r);$this->app['auth']->forgetGuards();
    }
    public function call(array $data=[],string $path='/api/v1/error-reports',array $files=[],bool $authenticated=false,string $method='POST',array $server=[])
    {
        $r=Request::create($path,$method,$data,[],$files,$server+['REMOTE_ADDR'=>'127.0.0.1']);
        if($authenticated)$r->headers->set('Authorization','Bearer fixture');$this->request($r);
        try{return $this->router->dispatch($r);}
        catch(\Illuminate\Http\Exceptions\HttpResponseException $e){return $e->getResponse();}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return new JsonResponse(['message'=>'fixture-http-error'],$e->getStatusCode());}
    }
    public function close(): void
    {
        \Carbon\Carbon::setTestNow();
        $this->db->getConnection()->disconnect();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);Model::clearBootedModels();\Mockery::close();
        $real=realpath($this->temp);$parent=realpath(sys_get_temp_dir());
        if($real && $parent && dirname($real)===$parent && str_starts_with(basename($real),'hwnix-errors-test-')){
            $items=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::CHILD_FIRST);
            foreach($items as $item){if($item->isLink())unlink($item->getPathname());elseif($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}
            rmdir($real);
        }
    }
}
