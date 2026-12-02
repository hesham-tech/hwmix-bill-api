<?php
namespace Tests\Unit;

use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/** Resolve actual middleware configuration only; never bootstrap or handle a request. */
final class IdempotencyBootstrapPriorityTest extends TestCase
{
    public function test_actual_kernel_orders_identity_company_and_branch_before_durable_capture(): void
    {
        $app=require dirname(__DIR__,2).'/bootstrap/app.php';
        $app->instance('config',new \Illuminate\Config\Repository(['app'=>['debug'=>false,'env'=>'testing']]));
        Facade::clearResolvedInstances();Facade::setFacadeApplication($app);
        $priority=$app->make(Kernel::class)->getMiddlewarePriority();
        $classes=[AuthenticatesRequests::class,\App\Http\Middleware\MobileCompanyContextMiddleware::class,
            \App\Http\Middleware\EnsureCompanyIsActive::class,\App\Http\Middleware\ScopePermissionsByCompany::class,
            \App\Http\Middleware\BranchContextMiddleware::class,\Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class,\App\Http\Middleware\IdempotencyMiddleware::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class];
        $last=-1;
        foreach($classes as $class){$position=array_search($class,$priority,true);$this->assertNotFalse($position,$class);$this->assertGreaterThan($last,$position,$class);$last=$position;}
        $this->assertFalse($app->isBooted());
    }
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();Facade::setFacadeApplication(null);parent::tearDown();
    }
}
