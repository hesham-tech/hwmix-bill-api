<?php
namespace Tests\Support;

use Illuminate\Auth\GenericUser;
use Illuminate\Cache\{ArrayStore, CacheManager, Repository as CacheRepository};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

class IdempotencyUser extends GenericUser
{
    public array $permissionNames=['invoices.create'];
    public function checkPermissionTo(string $name): bool{return in_array($name,$this->permissionNames,true);}
    public function getAllPermissions(){return collect($this->permissionNames)->map(fn($name)=>['name'=>$name]);}
}
class IdempotencyFaultStore extends ArrayStore
{
    public string $fault='';
    public function put($key,$value,$seconds)
    {
        if($this->fault==='after_commit_crash')exit(23);
        if(in_array($this->fault,['write','all'],true))throw new \RuntimeException('fixture-cache-write');
        return parent::put($key,$value,$seconds);
    }
    public function get($key)
    {
        if($this->fault==='all')throw new \RuntimeException('fixture-cache-read');
        return parent::get($key);
    }
    public function lock($name,$seconds=0,$owner=null)
    {
        if($this->fault==='all')throw new \RuntimeException('fixture-cache-lock');
        return parent::lock($name,$seconds,$owner);
    }
}
final class IdempotencyHarness
{
    public Application $app;
    public Capsule $db;
    public IdempotencyUser $user;
    public IdempotencyFaultStore $faultStore;
    public array $logs=[];
    public function __construct(string $root,string $database=':memory:',?string $cacheDirectory=null,string $fault='')
    {
        $this->app=new Application($root);
        $this->app->instance('files',new \Illuminate\Filesystem\Filesystem());
        $this->app->instance('config',new Repository([
            'app'=>['active_branch_id'=>10], 'permissions_keys'=>require $root.'/config/permissions_keys.php', 'idempotency'=>require $root.'/config/idempotency.php',
            'cache'=>['default'=>$cacheDirectory?'file':'fault','prefix'=>'fixture-',
                'stores'=>['fault'=>['driver'=>'fault'],'file'=>['driver'=>'file','path'=>$cacheDirectory]]],
        ]));
        $this->app['config']->set('idempotency.allow_empty_rollback',true);
        Facade::clearResolvedInstances();Facade::setFacadeApplication($this->app);
        $this->db=new Capsule($this->app);$this->db->addConnection(['driver'=>'sqlite','database'=>$database,'foreign_key_constraints'=>true]);
        $this->app->instance('db',$this->db->getDatabaseManager());
        $this->app->instance('db.schema',$this->db->getConnection()->getSchemaBuilder());
        $this->db->getConnection()->statement('PRAGMA busy_timeout = 3000');
        $this->app->instance('encrypter',new Encrypter(str_repeat('x',32),'AES-256-CBC'));
        $this->faultStore=new IdempotencyFaultStore();$this->faultStore->fault=$fault;
        $manager=new CacheManager($this->app);$store=$this->faultStore;
        $manager->extend('fault',fn()=>new CacheRepository($store));$this->app->instance('cache',$manager);
        $logger=new class extends \Psr\Log\AbstractLogger {
            public array $records=[];
            public function log($level,string|\Stringable $message,array $context=[]): void{$this->records[]=[$level,(string)$message,$context];}
        };
        $this->app->instance('log',$logger);
        $this->user=new IdempotencyUser(['id'=>7,'active_company_id'=>1,'branch_id'=>10]);
    }
    public function migrate(): void
    {
        (require $this->app->basePath('database/migrations/2026_12_02_000001_create_idempotency_requests_table.php'))->up();
        $this->db->getConnection()->statement('CREATE TABLE effects (id INTEGER PRIMARY KEY AUTOINCREMENT, amount INTEGER NOT NULL)');
        $this->connection()->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $this->connection()->statement('CREATE TABLE company_user (company_id INTEGER, user_id INTEGER, status TEXT)');
        $this->connection()->table('companies')->insert([['id'=>1],['id'=>2]]);
        $this->connection()->table('company_user')->insert(['company_id'=>1,'user_id'=>7,'status'=>'active']);
    }
    public function request(string $path='/api/v1/fixture',array $body=['amount'=>1],array $headers=['X-Idempotency-Key'=>'fixture-key'],string $method='POST'): Request
    {
        $r=Request::create($path,$method,[],[],[],['CONTENT_TYPE'=>'application/json'],json_encode($body,JSON_THROW_ON_ERROR));
        foreach($headers as $key=>$value)$r->headers->set($key,$value);
        $r->setUserResolver(fn()=>$this->user);$this->app->instance('request',$r);return $r;
    }
    public function connection(){return $this->db->getConnection();}
    public function effect(){return $this->connection()->table('effects')->insertGetId(['amount'=>1]);}
    public function effects(): int{return $this->connection()->table('effects')->count();}
}
