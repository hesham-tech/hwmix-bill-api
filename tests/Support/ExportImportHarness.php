<?php

namespace Tests\Support;

use App\Models\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Facade;
use Modules\ExportImport\Http\Resources\ExportImportJobResource;
use Modules\ExportImport\Models\ExportImportJob;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Owned temporary filesystem, in-memory DB, real routes; no application bootstrap or network. */
abstract class ExportImportHarness extends TestCase
{
    protected Application $app;
    protected Capsule $db;
    protected Router $router;
    protected string $directory;
    protected ?User $user = null;
    protected array $permissions = ['products.export', 'admin.company'];
    protected ?int $permissionCompany = null;
    protected array $queued = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/hwnix-export-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->app = new Application($this->directory);
        $this->app->instance('config', new Repository([
            'app' => ['active_branch_id' => null],
            'auth' => ['defaults' => ['guard' => 'sanctum'], 'guards' => ['sanctum' => ['driver' => 'fixture']]],
            'filesystems' => ['disks' => ['public' => ['driver' => 'local', 'root' => $this->directory.'/public', 'throw' => true], 'local' => ['driver' => 'local', 'root' => $this->directory.'/private', 'throw' => true]]],
            'permissions_keys' => require dirname(__DIR__, 2).'/config/permissions_keys.php',
        ]));
        $events = new Dispatcher($this->app);
        $this->app->instance('events', $events);
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en');
        $validator = new \Illuminate\Validation\Factory($translator, $this->app);
        $this->app->instance('validator', $validator);
        Request::macro('validate', function (array $rules) use ($validator) { return $validator->make($this->all(), $rules)->validate(); });
        $responses = \Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn ($data = [], $status = 200, $headers = [], $options = 0) => new \Illuminate\Http\JsonResponse($data, $status, $headers, $options));
        $responses->shouldReceive('streamDownload')->andReturnUsing(function ($callback, $name, $headers = []) {
            $response = new \Symfony\Component\HttpFoundation\StreamedResponse($callback, 200, $headers);
            $response->headers->set('Content-Disposition', 'attachment; filename='.$name);
            return $response;
        });
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responses);
        $this->app->instance('log', new \Psr\Log\NullLogger());
        $bus = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $bus->shouldReceive('dispatch')->andReturnUsing(function ($job) { $this->queued[] = $job; });
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $bus);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $registrar = \Mockery::mock(\Spatie\Permission\PermissionRegistrar::class);
        $registrar->shouldReceive('setPermissionsTeamId')->andReturnUsing(function ($id) { $this->permissionCompany = $id; });
        $this->app->instance(\Spatie\Permission\PermissionRegistrar::class, $registrar);
        $this->db = new Capsule($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher($events);
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        Model::clearBootedModels();
        $connection = $this->db->getConnection();
        $this->app->instance('db.schema', $connection->getSchemaBuilder());
        $connection->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY)');
        $connection->statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        (require dirname(__DIR__, 2).'/Modules/ExportImport/database/migrations/2026_05_29_000005_create_export_import_jobs_table.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_04_000001_add_private_import_execution_ledger.php')->up();
        $connection->statement('CREATE TABLE company_user (user_id INTEGER, company_id INTEGER, status TEXT)');
        $connection->statement('CREATE TABLE branches (id INTEGER, company_id INTEGER, deleted_at TEXT)');
        $connection->statement('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, name TEXT, slug TEXT UNIQUE, desc TEXT, active INTEGER, featured INTEGER, returnable INTEGER, category_id INTEGER, brand_id INTEGER, created_by INTEGER, created_at TEXT, updated_at TEXT)');
        $connection->table('company_user')->insert(['user_id' => 7, 'company_id' => 1, 'status' => 'active']);
        $connection->table('branches')->insert(['id' => 10, 'company_id' => 1]);
        $connection->table('export_import_jobs')->insert([
            ['id' => 1, 'company_id' => 1, 'branch_id' => 10, 'type' => 'export', 'model_type' => 'products', 'status' => 'completed', 'file_path' => 'exports/1/fixture.csv', 'deleted_at' => null],
            ['id' => 2, 'company_id' => 2, 'branch_id' => 20, 'type' => 'export', 'model_type' => 'products', 'status' => 'completed', 'file_path' => 'exports/2/foreign.csv', 'deleted_at' => null],
        ]);
        mkdir($this->directory.'/public/exports/1', 0700, true);
        file_put_contents($this->directory.'/public/exports/1/fixture.csv', "ID,name\n1,fixture");
        $this->app->instance('filesystem', new FilesystemManager($this->app));
        $auth = new AuthManager($this->app);
        $auth->viaRequest('fixture', fn (Request $request) => $request->bearerToken() === 'fixture-user' ? $this->user : null);
        $this->app->instance('auth', $auth);
        $this->app->bind(\Illuminate\Contracts\Auth\Factory::class, fn () => $auth);
        $this->router = new Router($events, $this->app);
        $this->app->instance('router', $this->router);
        $this->router->aliasMiddleware('auth', \Illuminate\Auth\Middleware\Authenticate::class);
        $this->router->group(['prefix' => 'api', 'as' => 'api.'], dirname(__DIR__, 2).'/Modules/ExportImport/routes/api.php');
        $this->router->getRoutes()->refreshNameLookups();
        $request = Request::create('https://fixture.invalid');
        $this->app->instance('request', $request);
        $this->app->instance('url', new UrlGenerator($this->router->getRoutes(), $request));
        $this->user = \Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 7, 'active_company_id' => 1, 'branch_id' => 10]);
        $this->user->shouldReceive('hasPermissionTo', 'checkPermissionTo')->andReturnUsing(fn ($permission) => in_array($permission, $this->permissions, true));
        $this->user->shouldReceive('getAllowedBranchIds')->andReturn([10]);
        $this->user->shouldReceive('hasCapability')->andReturn(false);
        $this->user->shouldReceive('getBalanceAttribute')->andReturn(0);
    }

    protected function request(bool $authenticated = true, int $id = 1, array $headers = [], bool $show = false): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create($show ? '/api/v1/export-import/'.$id : '/api/v1/export-import/download/'.$id);
        $request->headers->set('Accept', 'application/json');
        if ($authenticated) $request->headers->set('Authorization', 'Bearer fixture-user');
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $this->app->instance('request', $request);
        $this->app['auth']->forgetGuards();
        try {
            return $this->router->dispatch($request);
        } catch (AuthenticationException $e) {
            return new \Illuminate\Http\JsonResponse(['message' => 'Unauthenticated'], 401);
        } catch (HttpExceptionInterface $e) {
            return new \Illuminate\Http\JsonResponse(['message' => $e->getMessage()], $e->getStatusCode());
        }
    }

    protected function update(array $attributes): void
    {
        $this->db->getConnection()->table('export_import_jobs')->where('id', 1)->update($attributes);
    }

    protected function schedule(array $headers = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/api/v1/export-import/export', 'POST', ['model_type' => 'products']);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer fixture-user');
        foreach ($headers as $name => $value) $request->headers->set($name, $value);
        $this->app->instance('request', $request);
        $this->app['auth']->forgetGuards();
        // Only model observers are suppressed: no audit DB, queue worker or unrelated app service runs.
        return ExportImportJob::withoutEvents(fn () => $this->router->dispatch($request));
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::unsetConnectionResolver();
        Model::unsetEventDispatcher();
        Model::clearBootedModels();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        \Mockery::close();
        Request::flushMacros();
        $resolved = realpath($this->directory);
        if ($resolved && str_starts_with($resolved, realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'hwnix-export-test-')) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($resolved);
        }
        parent::tearDown();
    }
}
