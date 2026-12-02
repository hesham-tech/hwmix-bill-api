<?php
namespace Tests\Unit;

use App\Models\User;
use App\Http\Middleware\EnsureReportAccess;
use Illuminate\Auth\{AuthManager, AuthenticationException};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\{Request, JsonResponse};
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** Real route/middleware/query tests; no app boot, env, persistent DB, email or renderer. */
final class ReportAuthorizationTest extends TestCase
{
    private Application $app;
    private Capsule $db;
    private Router $router;
    private User $user;
    private array $permissions=['admin.company'];
    private array $allowed=[10];
    private $team=1;

    protected function setUp(): void
    {
        $this->app=new Application(dirname(__DIR__,2));
        $this->app->instance('config',new Repository(['app'=>['active_branch_id'=>null],
            'auth'=>['defaults'=>['guard'=>'sanctum'],'guards'=>['sanctum'=>['driver'=>'fixture']]],
            'permissions_keys'=>require dirname(__DIR__,2).'/config/permissions_keys.php']));
        Facade::clearResolvedInstances();Facade::setFacadeApplication($this->app);
        if(!class_exists('DB'))class_alias(\Illuminate\Support\Facades\DB::class,'DB');
        $events=new Dispatcher($this->app);$this->app->instance('events',$events);
        $this->db=new Capsule($this->app);$this->db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
        $this->db->setEventDispatcher($events);$this->db->bootEloquent();Model::clearBootedModels();
        $this->app->instance('db',$this->db->getDatabaseManager());
        // User display appenders (images/balances/etc.) are outside report SQL isolation tests.
        User::retrieved(fn(User $model)=>$model->setAppends([]));
        $db=$this->db->getConnection();
        // Read-column fixtures verified from query/model sources, not migration-completeness evidence.
        foreach([
            'companies'=>'id INTEGER PRIMARY KEY,name TEXT,deleted_at TEXT',
            'branches'=>'id INTEGER PRIMARY KEY,company_id INTEGER,deleted_at TEXT',
            'users'=>'id INTEGER PRIMARY KEY,active_company_id INTEGER,full_name TEXT,nickname TEXT,email TEXT,deleted_at TEXT',
            'company_user'=>'company_id INTEGER,user_id INTEGER,status TEXT,created_by INTEGER',
            'products'=>'id INTEGER PRIMARY KEY,company_id INTEGER,name TEXT,product_type TEXT,deleted_at TEXT',
            'invoice_types'=>'id INTEGER PRIMARY KEY,context TEXT,code TEXT,name TEXT,deleted_at TEXT',
            'invoices'=>'id INTEGER PRIMARY KEY,company_id INTEGER,branch_id INTEGER,user_id INTEGER,invoice_type_id INTEGER,invoice_type_code TEXT,net_amount REAL,paid_amount REAL,remaining_amount REAL,total_tax REAL,total_discount REAL,status TEXT,issue_date TEXT,created_at TEXT,updated_at TEXT,deleted_at TEXT',
            'invoice_items'=>'id INTEGER PRIMARY KEY,invoice_id INTEGER,company_id INTEGER,product_id INTEGER,variant_id INTEGER,service_id INTEGER,subscription_id INTEGER,quantity REAL,total REAL,unit_price REAL,deleted_at TEXT',
            'subscriptions'=>'id INTEGER PRIMARY KEY,company_id INTEGER,user_id INTEGER,status TEXT',
            'transactions'=>'id INTEGER PRIMARY KEY,company_id INTEGER,branch_id INTEGER,cashbox_id INTEGER,type TEXT,amount REAL,created_at TEXT',
            'cash_boxes'=>'id INTEGER PRIMARY KEY,company_id INTEGER,branch_id INTEGER,name TEXT,deleted_at TEXT',
            'product_variants'=>'id INTEGER PRIMARY KEY,product_id INTEGER,purchase_price REAL,retail_price REAL',
            'stocks'=>'id INTEGER PRIMARY KEY,company_id INTEGER,variant_id INTEGER,status TEXT,quantity REAL,cost REAL,updated_at TEXT',
            'daily_sales_summary'=>'id INTEGER PRIMARY KEY,company_id INTEGER,date TEXT,total_revenue REAL,total_cogs REAL,total_expenses REAL',
            'financial_ledger'=>'id INTEGER PRIMARY KEY,company_id INTEGER,branch_id INTEGER,source_type TEXT,source_id INTEGER,account_type TEXT,entry_date TEXT,type TEXT,amount REAL,description TEXT',
        ] as $table=>$columns)$db->statement('CREATE TABLE '.$table.' ('.$columns.')');
        $db->table('companies')->insert([['id'=>1,'name'=>'A'],['id'=>2,'name'=>'B']]);
        $db->table('branches')->insert([['id'=>10,'company_id'=>1],['id'=>11,'company_id'=>1],['id'=>20,'company_id'=>2]]);
        foreach([7,50,60] as $id)$db->table('users')->insert(['id'=>$id,'active_company_id'=>1,'full_name'=>'Fixture '.$id,'nickname'=>'Fixture','email'=>'fixture@example.invalid']);
        foreach([[1,7],[1,50],[2,50],[2,60]] as [$company,$id])$db->table('company_user')->insert(['company_id'=>$company,'user_id'=>$id,'status'=>'active']);
        $db->table('invoice_types')->insert(['id'=>1,'context'=>'sales','code'=>'sale','name'=>'Sale']);
        foreach([1,2] as $company){
            $amount=$company===1?100:900;
            $db->table('products')->insert(['id'=>$company,'company_id'=>$company,'name'=>'Product '.$company,'product_type'=>'physical']);
            $db->table('invoices')->insert(['id'=>$company,'company_id'=>$company,'branch_id'=>$company===1?10:20,'user_id'=>50,'invoice_type_id'=>1,'invoice_type_code'=>'sale','net_amount'=>$amount,'paid_amount'=>$amount,'remaining_amount'=>0,'total_tax'=>$amount/10,'total_discount'=>0,'status'=>'paid','issue_date'=>'2026-12-01','created_at'=>'2026-12-01 12:00:00']);
            $db->table('invoice_items')->insert(['id'=>$company,'invoice_id'=>$company,'company_id'=>$company,'product_id'=>$company,'quantity'=>1,'unit_price'=>$amount,'total'=>$amount,'subscription_id'=>$company]);
            $db->table('subscriptions')->insert(['id'=>$company,'company_id'=>$company,'user_id'=>50,'status'=>'active']);
            $db->table('cash_boxes')->insert(['id'=>$company,'company_id'=>$company,'name'=>'Box '.$company]);
            $db->table('transactions')->insert(['id'=>$company,'company_id'=>$company,'cashbox_id'=>$company,'type'=>'deposit','amount'=>$amount,'created_at'=>'2026-12-01 12:00:00']);
            $db->table('product_variants')->insert(['id'=>$company,'product_id'=>$company,'purchase_price'=>$amount,'retail_price'=>$amount*2]);
            $db->table('stocks')->insert(['id'=>$company,'company_id'=>$company,'variant_id'=>$company,'status'=>'available','quantity'=>1,'cost'=>$amount]);
            $db->table('daily_sales_summary')->insert(['id'=>$company,'company_id'=>$company,'date'=>'2026-12-01','total_revenue'=>$amount,'total_cogs'=>0,'total_expenses'=>0]);
            $db->table('financial_ledger')->insert(['id'=>$company,'company_id'=>$company,'branch_id'=>$company===1?10:20,'source_type'=>User::class,'source_id'=>50,'account_type'=>'asset','entry_date'=>'2026-12-01','type'=>'debit','amount'=>$amount,'description'=>'Ledger '.$company]);
        }
        // Inactive linked subscription and a foreign-company subscription for the same customer.
        $db->table('subscriptions')->where('id',1)->update(['status'=>'inactive']);
        $translator=new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(),'en');
        $validator=new \Illuminate\Validation\Factory($translator,$this->app);
        $validator->setPresenceVerifier(new \Illuminate\Validation\DatabasePresenceVerifier($this->db->getDatabaseManager()));
        $this->app->instance('validator',$validator);
        Request::macro('validate',function(array $rules){return app('validator')->validate($this->all(),$rules);});
        $responses=\Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn($data=[],$status=200,$headers=[])=>new JsonResponse($data,$status,$headers));
        $responses->shouldReceive('stream')->andReturnUsing(fn($callback,$status=200,$headers=[])=>new \Symfony\Component\HttpFoundation\StreamedResponse($callback,$status,$headers));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,$responses);
        $registrar=\Mockery::mock(\Spatie\Permission\PermissionRegistrar::class);
        $registrar->shouldReceive('setPermissionsTeamId')->andReturnUsing(function($team){$this->team=$team;});
        $registrar->shouldReceive('getPermissionsTeamId')->andReturnUsing(fn()=>$this->team);
        $this->app->instance(\Spatie\Permission\PermissionRegistrar::class,$registrar);
        $this->user=\Mockery::mock(User::class)->makePartial();$this->user->setRawAttributes(['id'=>7,'active_company_id'=>1,'branch_id'=>10]);
        $this->user->shouldReceive('checkPermissionTo','hasPermissionTo')->andReturnUsing(fn($p)=>in_array($p,$this->permissions,true));
        $this->user->shouldReceive('getAllowedBranchIds')->andReturnUsing(fn()=>$this->allowed);
        $this->user->shouldReceive('hasCapability')->andReturn(false);$this->user->shouldReceive('getBalanceAttribute')->andReturn(0);
        $auth=new AuthManager($this->app);$auth->viaRequest('fixture',fn(Request $r)=>$r->bearerToken()==='fixture'?$this->user:null);
        $this->app->instance('auth',$auth);$this->app->bind(\Illuminate\Contracts\Auth\Factory::class,fn()=>$auth);
        $this->router=new Router($events,$this->app);$this->app->instance('router',$this->router);
        $this->router->aliasMiddleware('auth',\Illuminate\Auth\Middleware\Authenticate::class);
        $this->router->aliasMiddleware('scope_company',\App\Http\Middleware\ScopePermissionsByCompany::class);
        $this->router->aliasMiddleware('branch_context',\App\Http\Middleware\BranchContextMiddleware::class);
        $this->router->aliasMiddleware('throttle',\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $limiter=new \Illuminate\Cache\RateLimiter(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        $limiter->for('api',fn()=>\Illuminate\Cache\RateLimiting\Limit::none());$this->app->instance(\Illuminate\Cache\RateLimiter::class,$limiter);
        $this->router->group(['prefix'=>'api/v1'],dirname(__DIR__,2).'/routes/api.php');
    }
    private function call(string $path,array $params=[],array $headers=[],bool $authenticated=true)
    {
        $r=Request::create('/api/v1/reports/'.$path,'GET',$params);$r->headers->set('Accept','application/json');
        if($authenticated)$r->headers->set('Authorization','Bearer fixture');
        foreach($headers as $k=>$v)$r->headers->set($k,$v);
        $this->app->instance('request',$r);$this->app['auth']->forgetGuards();
        $r->setUserResolver(fn()=>$this->app['auth']->user());
        try{return $this->router->dispatch($r);}catch(AuthenticationException){return new JsonResponse([],401);}
    }
    private function body($r): array{return json_decode($r->getContent(),true,512,JSON_THROW_ON_ERROR);}
    private function period(): array{return ['date_from'=>'2026-11-30','date_to'=>'2026-12-02'];}
    private function routes(): array
    {
        $routes=[];foreach($this->router->getRoutes() as $route)if(str_contains($route->getActionName(),'Controllers\\Reports\\'))$routes[]=$route;
        return $routes;
    }
    private function probes(): void
    {
        foreach($this->routes() as $route){$class=explode('@',$route->getActionName())[0];$this->app->instance($class,new class extends \App\Http\Controllers\Controller {
            public function callAction($method,$parameters){return new JsonResponse(['company'=>auth()->user()->active_company_id,'context'=>request()->attributes->get(EnsureReportAccess::CONTEXT)]);}
        });}
    }
    public function test_sales_report_company_query_cannot_select_other_tenant(): void
    {
        $r=$this->call('sales',['company_id'=>2,'group_by'=>'day'],['X-Branch-Id'=>'all']);
        $this->assertSame(403,$r->getStatusCode(),'Synthetic foreign total: '.($this->body($r)['summary']['total_amount'] ?? 'none'));
    }
    public function test_every_report_route_denies_guests_and_wrong_permissions_before_business_queries(): void
    {
        $this->permissions=['reports.page','reports.export'];$db=$this->db->getConnection();$db->enableQueryLog();
        $this->assertGreaterThanOrEqual(25,count($this->routes()));
        foreach($this->routes() as $route){
            $path=substr($route->uri(),strlen('api/v1/reports/'));
            foreach([false,true] as $auth){$db->flushQueryLog();$r=$this->call($path,[],[],$auth);
                $this->assertSame($auth?403:401,$r->getStatusCode(),$path);
                $this->assertSame([],$db->getQueryLog(),$path);
            }
        }
    }
    public function test_permission_matrix_all_routes_and_export_are_explicit(): void
    {
        $this->probes();
        $map=['SalesReportController'=>'reports.sales','CustomerSupplierReportController'=>'reports.sales','ItemProfitabilityController'=>'reports.profit','ProfitLossReportController'=>'reports.profit','StockReportController'=>'reports.stock','CashFlowReportController'=>'reports.cash_flow','TaxReportController'=>'reports.tax'];
        foreach($this->routes() as $route){
            $path=substr($route->uri(),strlen('api/v1/reports/'));$class=class_basename(explode('@',$route->getActionName())[0]);
            $this->permissions=[$map[$class]==='reports.sales'?'reports.profit':'reports.sales'];
            $this->assertSame(403,$this->call($path)->getStatusCode(),$path);
            $this->permissions=[$map[$class]];
            $this->assertSame(200,$this->call($path)->getStatusCode(),$path);
            $this->assertSame(403,$this->call($path,['export'=>'csv'])->getStatusCode(),$path);
            $this->permissions[]='reports.export';$this->assertSame(200,$this->call($path,['export'=>'csv'])->getStatusCode(),$path);
            $this->permissions=['reports.view_all'];$this->assertSame(200,$this->call($path)->getStatusCode(),$path);
        }
    }
    public function test_sales_summary_raw_products_and_subscription_or_never_mix_companies(): void
    {
        $data=$this->body($this->call('sales',$this->period()+['group_by'=>'day']));
        $this->assertEquals(100,$data['summary']['total_amount']);$this->assertSame(1,$data['summary']['total_invoices']);
        $this->assertSame(0,$data['summary']['services_summary']['active_subscriptions_count']);
        $products=$this->body($this->call('sales/top-products',$this->period()));
        $this->assertSame(['Product 1'],array_column($products['top_products'],'product_name'));
    }
    public function test_raw_stock_cash_tax_and_profit_use_the_authorized_company(): void
    {
        $stock=$this->body($this->call('stock/valuation'));$this->assertEquals(100,$stock['summary']['total_cost_value']);
        $cash=$this->body($this->call('cash-flow/by-cash-box',$this->period()));$this->assertCount(1,$cash['by_cash_box']);$this->assertEquals(100,$cash['by_cash_box'][0]['total_deposits']);
        $tax=$this->body($this->call('tax/net',$this->period()));$this->assertEquals(10,$tax['collected']);
        $profit=$this->body($this->call('profit-loss',$this->period()));$this->assertEquals(100,$profit['summary']['total_revenue']);
    }
    public function test_super_explicit_company_selection_is_request_local_and_requires_a_company(): void
    {
        $this->permissions=['admin.super'];
        $data=$this->body($this->call('sales',$this->period()+['company_id'=>2,'group_by'=>'day']));
        $this->assertEquals(900,$data['summary']['total_amount']);$this->assertSame(1,$this->user->active_company_id);
        $this->assertSame($this->user,$this->app['auth']->user());$this->assertSame(1,$this->team);
        $this->assertSame(1,$this->db->getConnection()->table('users')->where('id',7)->value('active_company_id'));
        $data=$this->body($this->call('sales',$this->period()+['group_by'=>'day']));$this->assertEquals(100,$data['summary']['total_amount']);
        $this->user->active_company_id=null;$this->assertSame(422,$this->call('sales')->getStatusCode());
    }
    public function test_filter_company_membership_and_original_branch_headers_fail_closed(): void
    {
        foreach([['user_id'=>60],['product_id'=>2],['company_id'=>[]]] as $params)$this->assertSame(422,$this->call('sales',$params)->getStatusCode());
        foreach([['X-Branch-Id'=>'20'],['X-Branch-Id'=>'bad'],['X-HWNIX-COMPANY'=>'2']] as $headers)$this->assertSame(403,$this->call('sales',[],$headers)->getStatusCode());
        $this->permissions=['reports.sales'];$this->assertSame(403,$this->call('sales',[],['X-Branch-Id'=>'11'])->getStatusCode());
        $this->db->getConnection()->table('company_user')->where('user_id',7)->update(['status'=>'inactive']);
        $this->assertSame(403,$this->call('sales')->getStatusCode());
    }
    public function test_customer_statement_and_performance_scope_every_component_for_shared_customer(): void
    {
        $this->permissions=['reports.sales'];
        $r=$this->call('customers/performance',$this->period()+['user_id'=>50]);
        $data=$this->body($r);$this->assertEquals(100,$data['sales_stats']['total_amount']);
        $this->assertSame(['Product 1'],array_column($data['top_products'],'name'));
        $r=$this->call('reports/stakeholder-statement',$this->period()+['user_id'=>50]);
        $data=$this->body($r);$this->assertEquals(100,$data['data']['final_balance']);
        $this->assertSame([1],array_column($data['data']['data'],'id'));
    }
    public function test_selected_company_identity_headers_and_team_restore_after_exception(): void
    {
        $this->permissions=['admin.super'];
        $this->user->setRelation('activeCompany', new \App\Models\Company(['id'=>1]));
        $this->app->instance(\App\Http\Controllers\Reports\SalesReportController::class,new class extends \App\Http\Controllers\Controller {
            public function callAction($method,$parameters){
                if(auth()->user()->relationLoaded('activeCompany'))throw new \LogicException('stale-tenant-relation');
                throw new \LogicException('fixture-failure');
            }
        });
        try{$this->call('sales',['company_id'=>2]);$this->fail('fixture exception expected');}catch(\LogicException $e){$this->assertSame('fixture-failure',$e->getMessage());}
        $this->assertSame(1,$this->user->active_company_id);$this->assertSame($this->user,$this->app['auth']->user());
        $this->assertSame(1,$this->team);$this->assertSame(10,config('app.active_branch_id'));
        $this->assertFalse($this->app['request']->hasHeader('X-HWNIX-COMPANY'));
        $this->assertFalse($this->app['request']->attributes->has(EnsureReportAccess::CONTEXT));
        $this->assertTrue($this->user->relationLoaded('activeCompany'));
    }

    public function test_raw_joins_do_not_disclose_foreign_objects_even_with_inconsistent_references(): void
    {
        $db=$this->db->getConnection();
        $db->table('stocks')->insert(['id'=>3,'company_id'=>1,'variant_id'=>2,'status'=>'available','quantity'=>1,'cost'=>900]);
        $db->table('transactions')->insert(['id'=>3,'company_id'=>1,'cashbox_id'=>2,'type'=>'deposit','amount'=>900,'created_at'=>'2026-12-01 12:00:00']);
        $db->table('invoice_items')->insert(['id'=>3,'invoice_id'=>1,'company_id'=>1,'product_id'=>2,'quantity'=>1,'unit_price'=>900,'total'=>900]);
        $stock=$this->body($this->call('stock/valuation'));$this->assertEquals(100,$stock['summary']['total_cost_value']);
        $cash=$this->body($this->call('cash-flow/by-cash-box',$this->period()));$this->assertSame(['Box 1'],array_column($cash['by_cash_box'],'cash_box_name'));
        $products=$this->body($this->call('sales/top-products',$this->period()));$this->assertSame(['Product 1'],array_column($products['top_products'],'product_name'));
    }

    protected function tearDown(): void
    {
        $this->db->getConnection()->disconnect();Model::clearBootedModels();Request::flushMacros();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);\Mockery::close();parent::tearDown();
    }
}
