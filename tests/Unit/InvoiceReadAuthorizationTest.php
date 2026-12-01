<?php
namespace Tests\Unit;

use App\Models\User;
use App\Services\{InvoiceReadAccess, PDFService};
use Illuminate\Auth\{AuthManager, AuthenticationException};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\{JsonResponse, Request, Response};
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** No application bootstrap, env, persistent DB, renderer, email or external service. */
final class InvoiceReadAuthorizationTest extends TestCase
{
    private Application $app;
    private Capsule $db;
    private Router $router;
    private User $user;
    private array $permissions = ['admin.company'];
    private bool $staff = true;
    private array $allowed = [10];
    private array $rendered = [];

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository(['app' => ['active_branch_id' => null],
            'auth' => ['defaults' => ['guard' => 'sanctum'], 'guards' => ['sanctum' => ['driver' => 'fixture']]],
            'permissions_keys' => require dirname(__DIR__, 2).'/config/permissions_keys.php']));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->app);
        $events = new Dispatcher($this->app); $this->app->instance('events', $events);
        $this->db = new Capsule($this->app); $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher($events); $this->db->bootEloquent(); Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $db = $this->db->getConnection();
        // Minimal verified read columns; synthetic fixture, not a migration-completeness claim.
        $db->statement('CREATE TABLE invoices (id INTEGER PRIMARY KEY, company_id INTEGER, branch_id INTEGER, user_id INTEGER, created_by INTEGER, invoice_number TEXT, deleted_at TEXT)');
        $db->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $db->statement('CREATE TABLE branches (id INTEGER PRIMARY KEY, company_id INTEGER, deleted_at TEXT)');
        $db->statement('CREATE TABLE company_user (company_id INTEGER, user_id INTEGER, created_by INTEGER, status TEXT)');
        $db->table('companies')->insert([['id'=>1],['id'=>2]]);
        $db->table('branches')->insert([['id'=>10,'company_id'=>1],['id'=>11,'company_id'=>1],['id'=>20,'company_id'=>2]]);
        foreach ([[1,7,0],[1,8,7],[1,9,8],[2,19,7]] as [$company,$user,$creator])
            $db->table('company_user')->insert(['company_id'=>$company,'user_id'=>$user,'created_by'=>$creator,'status'=>'active']);
        foreach ([[1,1,10,50,7],[2,1,10,51,8],[3,1,11,50,9],[4,2,20,50,19],[5,1,20,50,7],[6,1,null,50,7]] as [$id,$company,$branch,$owner,$creator])
            $db->table('invoices')->insert(['id'=>$id,'company_id'=>$company,'branch_id'=>$branch,'user_id'=>$owner,'created_by'=>$creator,'invoice_number'=>'FIXTURE-'.$id]);
        $this->user = \Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id'=>7,'active_company_id'=>1,'branch_id'=>10]);
        $this->user->shouldReceive('checkPermissionTo','hasPermissionTo')->andReturnUsing(fn ($p)=>in_array($p,$this->permissions,true));
        $this->user->shouldReceive('getAllowedBranchIds')->andReturnUsing(fn ()=>$this->allowed);
        $this->user->shouldReceive('isStaffOrAdmin')->andReturnUsing(fn ()=>$this->staff);
        $registrar=\Mockery::mock(\Spatie\Permission\PermissionRegistrar::class);
        $registrar->shouldReceive('setPermissionsTeamId'); $this->app->instance(\Spatie\Permission\PermissionRegistrar::class,$registrar);
        $auth=new AuthManager($this->app);$auth->viaRequest('fixture',fn(Request $r)=>$r->bearerToken()==='fixture'?$this->user:null);
        $this->app->instance('auth',$auth);$this->app->bind(\Illuminate\Contracts\Auth\Factory::class,fn()=>$auth);
        $responses=\Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn($data=[],$status=200,$headers=[])=>new JsonResponse($data,$status,$headers));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,$responses);
        $pdf=\Mockery::mock(PDFService::class);
        $pdf->shouldReceive('generateInvoicePDF')->andReturnUsing(function($invoice){
            $this->assertSame([], $invoice->getRelations(), 'authorization must precede relation hydration');
            $this->rendered[]=(int)$invoice->id;return new Response('%PDF-fixture-'.$invoice->id,200,['Content-Type'=>'application/pdf']);
        });
        $this->app->instance(PDFService::class,$pdf);
        $this->router=new Router($events,$this->app);$this->app->instance('router',$this->router);
        $this->router->aliasMiddleware('auth',\Illuminate\Auth\Middleware\Authenticate::class);
        $this->router->group(['prefix'=>'api'],dirname(__DIR__,2).'/Modules/Sales/routes/api.php');
    }

    private function call(int $id, bool $auth=true, array $headers=[], bool $details=false)
    {
        $r=Request::create($details?'/api/v1/invoices/'.$id:'/api/v1/invoice/'.$id.'/pdf');
        $r->headers->set('Accept','application/json'); if($auth)$r->headers->set('Authorization','Bearer fixture');
        foreach($headers as $key=>$value)$r->headers->set($key,$value);
        $this->app->instance('request',$r);$this->app['auth']->forgetGuards();
        try{return $this->router->dispatch($r);}catch(AuthenticationException){return new JsonResponse([],401);}
    }

    public function test_guest_is_denied_before_any_invoice_query_or_renderer(): void
    {
        $db=$this->db->getConnection();$db->enableQueryLog();$db->flushQueryLog();
        $this->assertSame(401,$this->call(1,false)->getStatusCode());
        $this->assertSame([],$db->getQueryLog());$this->assertSame([],$this->rendered);
    }
    public function test_company_manager_all_cannot_render_foreign_or_inconsistent_invoice(): void
    {
        foreach([4,5,999] as $id)foreach([false,true] as $show)
            $this->assertSame(404,$this->call($id,true,['X-Branch-Id'=>'all'],$show)->getStatusCode());
        $this->assertSame([],$this->rendered);
        $this->assertSame(200,$this->call(1,true,['X-Branch-Id'=>'all'])->getStatusCode());
        $this->assertSame([1],$this->rendered);
        $this->assertStringContainsString('no-store',$this->call(1)->headers->get('Cache-Control'));
    }
    public function test_staff_requires_read_permission_even_if_invoice_is_owned(): void
    {
        $this->permissions=['invoices.update_all'];$this->user->id=50;
        foreach([false,true] as $show)$this->assertSame(404,$this->call(1,true,[],$show)->getStatusCode());
        $this->assertSame([],$this->rendered);
    }
    public function test_self_and_children_are_scoped_to_creator_company_and_assigned_branch(): void
    {
        $this->permissions=['invoices.view_self'];
        $this->assertSame(200,$this->call(1)->getStatusCode());
        $this->assertSame(404,$this->call(2)->getStatusCode());
        $this->permissions=['invoices.view_children'];
        $this->assertSame(200,$this->call(2)->getStatusCode());
        $this->assertSame(404,$this->call(3)->getStatusCode());
        $this->allowed=[10,11];$this->assertSame(200,$this->call(3)->getStatusCode());
        $this->assertSame(404,$this->call(4,true,['X-Branch-Id'=>'all'])->getStatusCode());
    }
    public function test_company_membership_branch_selection_and_soft_delete_fail_closed(): void
    {
        foreach(['20','11','garbage','0'] as $branch)$this->assertSame(404,$this->call(1,true,['X-Branch-Id'=>$branch])->getStatusCode());
        $this->assertSame(200,$this->call(1,true,['X-Branch-Id'=>'10'])->getStatusCode());
        $this->db->getConnection()->table('company_user')->where('user_id',7)->update(['status'=>'inactive']);
        $this->assertSame(404,$this->call(1)->getStatusCode());
        $this->db->getConnection()->table('company_user')->where('user_id',7)->update(['status'=>'active']);
        $this->db->getConnection()->table('invoices')->where('id',1)->update(['deleted_at'=>'2026-12-02']);
        $this->assertSame(404,$this->call(1)->getStatusCode());
    }
    public function test_customer_can_only_read_own_invoice_without_staff_branch_assignment(): void
    {
        $this->staff=false;$this->permissions=[];$this->user->id=50;$this->user->active_company_id=null;
        $this->assertSame(200,$this->call(1)->getStatusCode());
        $this->assertSame(200,$this->call(4)->getStatusCode());
        $this->assertSame(404,$this->call(2)->getStatusCode());
        $this->assertSame(404,$this->call(1,true,['X-Branch-Id'=>'20'])->getStatusCode());
    }
    public function test_super_has_explicit_selected_company_boundary_and_unselected_global_read(): void
    {
        $this->permissions=['admin.super'];
        $this->assertSame(200,$this->call(1)->getStatusCode());
        $this->assertSame(404,$this->call(4)->getStatusCode());
        $this->user->active_company_id=null;
        $this->assertSame(200,$this->call(4)->getStatusCode());
        $this->assertSame(404,$this->call(5)->getStatusCode());
    }
    public function test_legacy_entry_points_share_gate_before_relations_email_or_pdf(): void
    {
        $controller=new \App\Http\Controllers\InvoiceController();
        $this->call(4); // Establish request identity; no remote route exists for legacy controller.
        foreach(['show','downloadPDF','getInvoiceForPDF'] as $method)
            $this->assertSame(404,$controller->$method(4)->getStatusCode());
        $this->assertSame(404,$controller->emailPDF(4,$this->app['request'])->getStatusCode());
        $this->assertSame([],$this->rendered);
    }
    public function test_invalid_ids_and_company_request_overrides_cannot_widen_access(): void
    {
        $this->call(1);$access=new InvoiceReadAccess();
        foreach(['1 OR 1=1','-1',[],null] as $id)$this->assertSame(404,$access->find(\Modules\Sales\Models\Invoice::class,$id)->getStatusCode());
        $this->assertSame(404,$this->call(4,true,['X-Company-Id'=>'2','X-Branch-Id'=>'all'])->getStatusCode());
    }
    public function test_active_hierarchy_company_and_branch_boundaries_remain_required(): void
    {
        $this->permissions=['invoices.view_all'];
        $this->assertSame(200,$this->call(2)->getStatusCode());
        $this->assertSame(404,$this->call(3,true,['X-Branch-Id'=>'all'])->getStatusCode());
        $this->permissions=['invoices.view_children'];$this->allowed=[10,11];
        $this->db->getConnection()->table('company_user')->where('user_id',8)->update(['status'=>'inactive']);
        $this->assertSame(404,$this->call(2)->getStatusCode());
        $this->assertSame(404,$this->call(3)->getStatusCode());
        $this->permissions=['admin.company'];
        $this->assertSame(200,$this->call(6,true,['X-Branch-Id'=>'all'])->getStatusCode());
        $this->assertSame(404,$this->call(6,true,['X-Branch-Id'=>'0'])->getStatusCode());
        $this->db->getConnection()->table('branches')->where('id',10)->update(['deleted_at'=>'2026-12-02']);
        $this->assertSame(404,$this->call(1)->getStatusCode());
        $this->db->getConnection()->table('companies')->where('id',1)->update(['deleted_at'=>'2026-12-02']);
        $this->assertSame(404,$this->call(6)->getStatusCode());
    }

    public function test_pdf_service_accepts_both_existing_models_with_mocked_rendering(): void
    {
        $document=\Mockery::mock();
        $document->shouldReceive('setPaper')->with('a4','portrait')->twice()->andReturnSelf();
        $document->shouldReceive('download')->with('invoice_FIXTURE.pdf')->twice()->andReturn(new Response('%PDF-fixture'));
        $renderer=\Mockery::mock();
        $renderer->shouldReceive('loadView')->with('pdf.invoice', \Mockery::on(fn($data)=>$data['financials']['net_amount']==='120.00'))->twice()->andReturn($document);
        \Barryvdh\DomPDF\Facade\Pdf::swap($renderer);
        foreach([\App\Models\Invoice::class,\Modules\Sales\Models\Invoice::class] as $class) {
            $invoice=\Mockery::mock($class)->makePartial();$invoice->shouldReceive('load')->once()->andReturnSelf();
            $invoice->setRawAttributes(['invoice_number'=>'FIXTURE','gross_amount'=>120,'total_discount'=>0,'total_tax'=>0,'net_amount'=>120,
                'paid_amount'=>20,'remaining_amount'=>100,'previous_balance'=>0,'user_balance_after'=>100]);
            foreach(['company','customer'] as $relation)$invoice->setRelation($relation,null);
            $invoice->setRelation('items',collect());
            $this->assertSame('%PDF-fixture',(new PDFService())->generateInvoicePDF($invoice)->getContent());
        }
    }

    protected function tearDown(): void
    {
        $this->db->getConnection()->disconnect();Model::clearBootedModels();Facade::clearResolvedInstances();Facade::setFacadeApplication(null);
        \Mockery::close();parent::tearDown();
    }
}
