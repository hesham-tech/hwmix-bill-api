<?php
namespace Tests\Unit;

use App\Models\User;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Modules\AiPlatform\DTOs\ExecutionResultDTO;
use Modules\AiPlatform\Http\Controllers\CapabilityController;
use Modules\AiPlatform\Http\Middleware\EnsureAiAdministrator;
use Modules\AiPlatform\Services\TextGenerationAccess;
use PHPUnit\Framework\TestCase;

final class ProductAiAccessTest extends TestCase
{
    private Application $app;
    private Capsule $db;
    private User $user;
    private TextGenerationAccess $access;

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository([
            'app' => ['master_company_id' => 1],
            'permissions_keys' => require dirname(__DIR__, 2).'/config/permissions_keys.php',
        ]));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->app);
        $this->db = new Capsule($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent(); Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $db = $this->db->getConnection();
        $db->statement('CREATE TABLE company_user (user_id INTEGER, company_id INTEGER, status TEXT)');
        $db->statement('CREATE TABLE plans (id INTEGER PRIMARY KEY, code TEXT, company_id INTEGER, features TEXT)');
        $db->statement('CREATE TABLE company_subscriptions (id INTEGER PRIMARY KEY, company_id INTEGER, plan_id INTEGER, features TEXT, feature_overrides TEXT, status TEXT, starts_at TEXT, ends_at TEXT, trial_ends_at TEXT, deleted_at TEXT)');
        $db->table('company_user')->insert(['user_id' => 7, 'company_id' => 2, 'status' => 'active']);
        $db->table('plans')->insert(['id' => 1, 'company_id' => null, 'features' => json_encode(['flags' => ['ai_text_generation' => true]])]);
        $db->table('company_subscriptions')->insert(['id' => 1, 'company_id' => 2, 'plan_id' => 1, 'features' => '{}', 'feature_overrides' => '{}', 'status' => 'active']);
        $this->user = \Mockery::mock(User::class)->makePartial();
        $this->user->id = 7; $this->user->active_company_id = 2;
        $this->user->shouldReceive('hasPermissionTo', 'checkPermissionTo')->andReturn(false);
        $auth = \Mockery::mock(\Illuminate\Contracts\Auth\Guard::class); $auth->shouldReceive('check')->andReturn(true); $auth->shouldReceive('user')->andReturn($this->user);
        $this->app->instance('auth', $auth);
        $responses = \Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn($data = [], $status = 200) => new JsonResponse($data, $status));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responses);
        $this->app->instance('log', new \Psr\Log\NullLogger());
        $this->access = new TextGenerationAccess();
    }

    protected function tearDown(): void
    {
        \Mockery::close(); $this->db->getConnection()->disconnect();
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(null); Model::clearBootedModels();
        parent::tearDown();
    }

    private function request(array $input = []): Request
    {
        $request = Request::create('/api/v1/ai/capability/text.generate', 'POST', $input);
        $request->setUserResolver(fn() => $this->user);
        return $request;
    }

    public function test_company_member_gets_plan_access_without_admin_account_data(): void
    {
        $response = (new CapabilityController())->textGenerationStatus($this->request(), $this->access);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['enabled' => true, 'message' => null], $response->getData(true)['data']);
    }

    public function test_non_admin_can_generate_for_the_authenticated_company(): void
    {
        $builder = \Mockery::mock();
        $builder->shouldReceive('forCompany')->once()->with(2)->andReturnSelf();
        $builder->shouldReceive('with')->once()->with(['product_name' => 'Test'])->andReturnSelf();
        $builder->shouldReceive('prompt')->once()->with('product.description.generate')->andReturnSelf();
        $builder->shouldReceive('run')->once()->andReturn(ExecutionResultDTO::success('Generated description'));
        $manager = \Mockery::mock(); $manager->shouldReceive('capability')->once()->with('text.generate')->andReturn($builder);
        $this->app->instance('ai-platform', $manager);
        $response = (new CapabilityController())->run($this->request(['prompt_key' => 'product.description.generate', 'variables' => ['product_name' => 'Test']]), 'text.generate', $this->access);
        $this->assertSame('Generated description', $response->getData(true)['data']['result']);
    }

    public function test_unavailable_plan_does_not_block_status_but_denies_execution(): void
    {
        $this->db->getConnection()->table('plans')->where('id', 1)->update(['features' => '{}']);
        $manager = \Mockery::mock(); $manager->shouldNotReceive('capability'); $this->app->instance('ai-platform', $manager);
        $controller = new CapabilityController();
        $status = $controller->textGenerationStatus($this->request(), $this->access);
        $this->assertSame(200, $status->getStatusCode());
        $this->assertFalse($status->getData(true)['data']['enabled']);
        $response = $controller->run($this->request(), 'text.generate', $this->access);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('SUBSCRIPTION_FEATURE_UNAVAILABLE', $response->getData(true)['error_code']);
    }

    public function test_expired_or_suspended_subscriptions_are_denied(): void
    {
        foreach ([['status' => 'expired'], ['status' => 'active', 'ends_at' => '2020-01-01'], ['status' => 'active', 'ends_at' => null, 'starts_at' => '2099-01-01'], ['status' => 'trial', 'starts_at' => null, 'trial_ends_at' => '2020-01-01']] as $values) {
            $this->db->getConnection()->table('company_subscriptions')->where('id', 1)->update($values);
            $this->assertFalse($this->access->enabled(2));
        }
    }

    public function test_explicit_subscription_override_is_respected(): void
    {
        $this->db->getConnection()->table('company_subscriptions')->where('id', 1)->update(['feature_overrides' => json_encode(['flags' => ['ai_text_generation' => false]])]);
        $this->assertFalse($this->access->enabled(2));
    }

    public function test_payload_cannot_choose_another_company(): void
    {
        $this->expectException(HttpResponseException::class);
        $this->access->company($this->request(['company_id' => 1]));
    }

    public function test_header_cannot_choose_another_company(): void
    {
        $request = $this->request(); $request->headers->set('X-HWNIX-COMPANY', '1');
        $this->expectException(HttpResponseException::class); $this->access->company($request);
    }

    public function test_inactive_membership_is_denied(): void
    {
        $this->db->getConnection()->table('company_user')->update(['status' => 'inactive']);
        $this->expectException(HttpResponseException::class); $this->access->company($this->request());
    }

    public function test_missing_company_does_not_fall_back_to_company_one(): void
    {
        $this->user->active_company_id = null;
        $this->expectException(HttpResponseException::class); $this->access->company($this->request());
    }

    public function test_status_route_is_authenticated_but_not_administrative(): void
    {
        $router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher($this->app), $this->app);
        \Illuminate\Support\Facades\Route::swap($router);
        require dirname(__DIR__, 2).'/Modules/AiPlatform/routes/api.php';
        $router->getRoutes()->refreshNameLookups();
        $status = $router->getRoutes()->getByName('ai.text-generation.status');
        $this->assertNotNull($status);
        $this->assertContains('auth:sanctum', $status->middleware());
        $this->assertNotContains(EnsureAiAdministrator::class, $status->middleware());
        $admin = $router->getRoutes()->getByName('ai.admin.accounts.index');
        $this->assertContains(EnsureAiAdministrator::class, $admin->middleware());
    }

    public function test_accounts_management_remains_admin_only(): void
    {
        $response = (new EnsureAiAdministrator())->handle($this->request(), fn() => new JsonResponse(['leaked' => true]));
        $this->assertSame(403, $response->getStatusCode());
        $this->assertArrayNotHasKey('leaked', $response->getData(true));
    }
}
