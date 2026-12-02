<?php
namespace Tests\Support;
use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Cache\{DatabaseStore, Repository as CacheRepository, RateLimiter};
use Illuminate\Http\{Request, JsonResponse};

/** Disposable SQLite only. No bootstrap, .env, queues, SMTP or external connections. */
final class PasswordRecoveryHarness
{
    public Application $app;
    public Capsule $db;
    public array $logs=[];
    public function __construct(string $root, string $database=':memory:')
    {
        $this->app=new Application($root);
        $this->app->instance('config',new Repository([
            'app'=>['env'=>'testing','key'=>'fixture'],
            'hashing'=>['driver'=>'bcrypt','bcrypt'=>['rounds'=>4,'verify'=>true]],
            'session'=>['driver'=>'database','connection'=>null,'table'=>'sessions'],
        ]));
        Facade::clearResolvedInstances();Facade::setFacadeApplication($this->app);
        $this->db=new Capsule($this->app);$this->db->addConnection(['driver'=>'sqlite','database'=>$database,'foreign_key_constraints'=>false]);
        $this->db->bootEloquent();Model::clearBootedModels();
        $connection=$this->db->getConnection();$connection->statement('PRAGMA busy_timeout=3000');
        $this->app->instance('db',$this->db->getDatabaseManager());$this->app->instance('db.schema',$connection->getSchemaBuilder());
        $manager=new \Illuminate\Database\DatabaseTransactionsManager();$connection->setTransactionManager($manager);
        $this->app->instance('db.transactions',$manager);
        $this->app->instance('hash',new \Illuminate\Hashing\HashManager($this->app));
        $this->app->instance(RateLimiter::class,new RateLimiter(new CacheRepository(new DatabaseStore($connection,'cache','fixture-'))));
        $translator=new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(),'en');
        $this->app->instance('validator',new \Illuminate\Validation\Factory($translator,$this->app));
        $auth=\Mockery::mock(\Illuminate\Contracts\Auth\Guard::class);$auth->shouldReceive('check')->andReturn(false);$this->app->instance('auth',$auth);
        $this->ip('127.0.0.1');
        $log=new class extends \Psr\Log\AbstractLogger {
            public array $records=[];
            public function log($level,string|\Stringable $message,array $context=[]): void{$this->records[]=[$level,(string)$message,$context];}
        };
        $this->app->instance('log',$log);
        $responses=\Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn($data=[],$status=200,$headers=[],$options=0)=>new JsonResponse($data,$status,$headers,$options));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,$responses);
    }
    public function migrate(): void
    {
        foreach(['0001_01_01_000004_create_users_table.php','0001_01_01_000005_create_cache_table.php','2024_11_15_094219_create_personal_access_tokens_table.php','2026_05_16_012155_rename_company_id_to_active_company_id_in_users_table.php'] as $file){
            (require $this->app->basePath('database/migrations/'.$file))->up();
        }
    }
    public function seed(): void
    {
        foreach([1,2] as $id){
            $this->connection()->table('users')->insert(['id'=>$id,'phone'=>'fixture-'.$id,'email'=>'user'.$id.'@example.test','password'=>\Illuminate\Support\Facades\Hash::make('old-password'),'remember_token'=>'old-remember']);
            $this->connection()->table('sessions')->insert(['id'=>'session-'.$id,'user_id'=>$id,'payload'=>'fixture','last_activity'=>time()]);
            $this->connection()->table('personal_access_tokens')->insert(['tokenable_id'=>$id,'tokenable_type'=>\App\Models\User::class,'name'=>'fixture','token'=>hash('sha256','token-'.$id)]);
        }
    }
    public function ip(string $ip): void {$this->app->instance('request',Request::create('/api/v1/verify-otp','POST',[],[],[],['REMOTE_ADDR'=>$ip]));}
    public function connection(){return $this->db->getConnection();}
    public function close(): void{$this->connection()->disconnect();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);Model::clearBootedModels();\Carbon\Carbon::setTestNow();}
}
