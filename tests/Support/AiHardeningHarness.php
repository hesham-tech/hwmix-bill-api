<?php
namespace Tests\Support;
use App\Models\User;
use Illuminate\Auth\{AuthManager, AuthenticationException};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Modules\AiPlatform\Contracts\Security\SecretVaultInterface;


final class AiHardeningHarness
{
    public Application $app;
    public Capsule $db;
    public Router $router;
    public User $user;
    public array $permissions = ['admin.super'];

    public function __construct()
    {
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository([
            'app' => ['debug' => false],
            'auth' => ['defaults' => ['guard' => 'sanctum'], 'guards' => ['sanctum' => ['driver' => 'fixture']]],
            // The inner admin group must remain protected even if outer middleware is configurable.
            'ai-platform' => ['api' => ['prefix' => 'api/v1/ai', 'middleware' => []]],
            'permissions_keys' => require dirname(__DIR__, 2).'/config/permissions_keys.php',
        ]));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->app);
        $events = new Dispatcher($this->app); $this->app->instance('events', $events);
        $this->db = new Capsule($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $this->db->setEventDispatcher($events); $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        Model::clearBootedModels();
        $connection = $this->db->getConnection();
        $connection->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $connection->table('companies')->insert([['id' => 1], ['id' => 2]]);
        // Actual checked-in migrations, never an invented permissive AI schema.
        $migrations = dirname(__DIR__, 2).'/Modules/AiPlatform/database/migrations/';
        foreach (['000002_create_ai_providers_table', '000003_create_ai_models_table', '000008_create_ai_prompts_table',
            '000009_create_ai_prompt_versions_table', '000010_create_ai_prompt_variables_table', '000011_create_ai_agents_table', '000022_create_ai_provider_accounts_table'] as $file) {
            (require $migrations.'2024_01_01_'.$file.'.php')->up();
        }
        (require $migrations.'2026_07_30_000003_add_account_scope_to_ai_provider_accounts_table.php')->up();
        (require dirname(__DIR__,2).'/database/migrations/2026_12_03_000001_add_ai_admin_content_fields.php')->up();
        $connection->statement('CREATE TABLE ai_capabilities (id INTEGER PRIMARY KEY, is_active INTEGER)');
        $connection->statement('CREATE TABLE ai_usage_logs (id INTEGER PRIMARY KEY, company_id INTEGER, total_cost NUMERIC, total_tokens INTEGER, created_at TEXT)');
        $connection->table('ai_providers')->insert(['id' => 1, 'key' => 'openai', 'label' => 'Fixture', 'type' => 'llm', 'driver_class' => \Modules\AiPlatform\Drivers\OpenAiDriver::class, 'is_active' => 1]);
        foreach ([1, 2, null] as $index => $company) {
            $id = $index + 1;
            $connection->table('ai_provider_accounts')->insert(['id' => $id, 'company_id' => $company, 'ai_provider_id' => 1, 'label' => 'Account-'.$id, 'api_key_encrypted' => 'fixture-cipher-'.$id, 'api_key_hint' => 'hint', 'is_active' => 1]);
            $connection->table('ai_agents')->insert(['id' => $id, 'company_id' => $company, 'key' => 'agent-'.$id, 'label' => 'Agent-'.$id, 'is_active' => 1]);
            $connection->table('ai_prompts')->insert(['id' => $id, 'company_id' => $company, 'key' => 'prompt-'.$id, 'label' => 'Prompt-'.$id, 'type' => 'system', 'is_active' => 1]);
        }
        $connection->table('ai_usage_logs')->insert([['id' => 1, 'company_id' => 1, 'total_cost' => 3, 'total_tokens' => 10], ['id' => 2, 'company_id' => 2, 'total_cost' => 99, 'total_tokens' => 99]]);
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en');
        $factory = new \Illuminate\Validation\Factory($translator, $this->app);
        $factory->setPresenceVerifier(new \Illuminate\Validation\DatabasePresenceVerifier($this->db->getDatabaseManager()));
        $this->app->instance('validator', $factory);
        $responses = \Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn ($data = [], $status = 200, $headers = [], $options = 0) => new JsonResponse($data, $status, $headers, $options));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responses);
        $this->app->resolving(FormRequest::class, function ($form, $app) {
            FormRequest::createFrom($app['request'], $form);
            $form->setContainer($app);
        });
        $this->app->afterResolving(\Illuminate\Contracts\Validation\ValidatesWhenResolved::class, fn ($form) => $form->validateResolved());
        $vault = \Mockery::mock(SecretVaultInterface::class);
        $vault->shouldReceive('encrypt')->andReturnUsing(fn ($value) => 'encrypted-fixture-'.$value);
        $vault->shouldReceive('hint')->andReturn('hint');
        $this->app->instance(SecretVaultInterface::class, $vault);
        $this->user = \Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 7, 'active_company_id' => 1]);
        $this->user->shouldReceive('checkPermissionTo')->andReturnUsing(fn ($permission) => in_array($permission, $this->permissions, true));
        $auth = new AuthManager($this->app);
        $auth->viaRequest('fixture', fn (Request $r) => $r->bearerToken() === 'fixture' ? $this->user : null);
        $this->app->instance('auth', $auth); $this->app->bind(\Illuminate\Contracts\Auth\Factory::class, fn () => $auth);
        $this->router = new Router($events, $this->app); $this->app->instance('router', $this->router);
        $this->router->aliasMiddleware('auth', \Illuminate\Auth\Middleware\Authenticate::class);
        require dirname(__DIR__, 2).'/Modules/AiPlatform/routes/api.php';
    }

    public function call(string $method, string $path, array $body = [], bool $authenticated = true)
    {
        $r = Request::create('/api/v1/ai/admin/'.$path, $method, $body);
        $r->headers->set('Accept', 'application/json');
        if ($authenticated) $r->headers->set('Authorization', 'Bearer fixture');
        $r->setUserResolver(fn () => $this->app['auth']->user());
        $this->app->instance('request', $r); $this->app['auth']->forgetGuards();
        try { return $this->router->dispatch($r); }
        catch (AuthenticationException) { return new JsonResponse(['message' => 'unauthenticated'], 401); }
        catch (HttpResponseException $e) { return $e->getResponse(); }
    }

    public function data($response): array { return json_decode($response->getContent(), true)['data']; }

    public function close(): void
    {
        $this->db->getConnection()->disconnect(); Model::clearBootedModels();
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(null); \Mockery::close();
    }
}
