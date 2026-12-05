<?php
namespace Tests\Unit;

use App\Models\{ActivityLog, User};
use Illuminate\Auth\{AuthManager, AuthenticationException};
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\{Model, Relations\Relation};
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Router/middleware/resource/export tests with actual migrations, in-memory SQLite and a test identity; no app boot or services. */
final class ActivityLogAuthorizationTest extends TestCase
{
    private Application $app;
    private Capsule $db;
    private Router $router;
    private User $user;
    private array $permissions = ['admin.company'];
    private array $allowed = [10];
    private array $exported = [];
    private $logger;

    protected function setUp(): void
    {
        $this->app = new Application(dirname(__DIR__, 2));
        $this->app->instance('config', new Repository([
            'app' => ['debug' => false, 'active_branch_id' => null],
            'auth' => ['defaults' => ['guard' => 'sanctum'], 'guards' => ['sanctum' => ['driver' => 'fixture']]],
            'permissions_keys' => require dirname(__DIR__, 2).'/config/permissions_keys.php',
        ]));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->app);
        $events = new Dispatcher($this->app); $this->app->instance('events', $events);
        $this->db = new Capsule($this->app); $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setEventDispatcher($events); $this->db->bootEloquent(); Model::clearBootedModels();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $db = $this->db->getConnection();
        $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, nickname TEXT, full_name TEXT, password TEXT, remember_token TEXT)');
        $db->statement('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT)');
        $db->statement('CREATE TABLE branches (id INTEGER PRIMARY KEY, company_id INTEGER, deleted_at TEXT)');
        $db->statement('CREATE TABLE company_user (company_id INTEGER, user_id INTEGER, status TEXT, created_by INTEGER)');
        $db->table('companies')->insert([['id' => 1, 'name' => 'Company-A'], ['id' => 2, 'name' => 'Company-B']]);
        $db->table('branches')->insert([['id' => 10, 'company_id' => 1], ['id' => 11, 'company_id' => 1], ['id' => 20, 'company_id' => 2]]);
        foreach ([7, 8, 9, 10, 99] as $id) {
            $db->table('users')->insert(['id' => $id, 'nickname' => 'Actor-'.$id, 'full_name' => 'User-'.$id, 'password' => 'fixture-user-password', 'remember_token' => 'fixture-user-token']);
            $db->table('company_user')->insert(['company_id' => $id === 99 ? 2 : 1, 'user_id' => $id, 'status' => 'active', 'created_by' => match ($id) {8 => 7, 9 => 8, 99 => 7, default => null}]);
        }
        // Build the real activity schema: no fabricated subject_type/subject_id/data_old columns.
        (require dirname(__DIR__, 2).'/database/migrations/2026_01_01_190315_create_activity_logs_table.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_05_09_045452_add_branch_id_to_activity_logs_table.php')->up();
        foreach ([[1, 1, 10, 7, 7], [2, 1, 11, 8, 8], [3, 1, 10, 9, 9], [4, 1, null, 7, 7], [5, 2, 20, 99, 99], [6, null, null, 7, 7], [7, 1, 10, 10, 10], [8, 1, 10, null, 7], [9, 1, 20, 99, 99]] as [$id, $company, $branch, $actor, $creator]) {
            $db->table('activity_logs')->insert(['id' => $id, 'company_id' => $company, 'branch_id' => $branch, 'user_id' => $actor, 'created_by' => $creator,
                'model' => $id === 2 ? 'Modules\\Sales\\Models\\Invoice' : 'App\\Models\\Invoice', 'row_id' => 77, 'action' => 'updated',
                'description' => $company === 2 ? 'FOREIGN-COMPANY-DATA' : 'ALLOWED-EVENT-'.$id,
                'old_values' => json_encode(['name' => 'before', 'password' => 'fixture-password', 'nested' => ['private_key' => 'fixture-private'], 'encoded' => json_encode(['access_token' => 'fixture-nested-token']), 'headers' => 'fixture-opaque-authorization']),
                'new_values' => json_encode(['name' => 'after', 'api_key_encrypted' => 'fixture-cipher', 'key' => 'fixture-key']),
                'metadata' => json_encode(['authorization' => 'fixture-bearer', 'safe_count' => 2]),
                'url' => '/api/v1/example?token=fixture-url-secret#fragment', 'created_at' => '2026-11-15 12:00:00', 'updated_at' => '2026-11-15 12:00:00']);
        }
        $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'en');
        $this->app->instance('validator', new \Illuminate\Validation\Factory($translator, $this->app));
        $responses = \Mockery::mock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $responses->shouldReceive('json')->andReturnUsing(fn ($data = [], $status = 200, $headers = [], $options = 0) => new JsonResponse($data, $status, $headers, $options));
        $responses->shouldReceive('stream')->andReturnUsing(fn ($callback, $status = 200, $headers = []) => new StreamedResponse($callback, $status, $headers));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class, $responses);
        $this->logger = new class extends \Psr\Log\AbstractLogger {
            public array $records = [];
            public function log($level, \Stringable|string $message, array $context = []): void { $this->records[] = [$message, $context]; }
        };
        $this->app->instance('log', $this->logger);
        $registrar = \Mockery::mock(\Spatie\Permission\PermissionRegistrar::class);
        $registrar->shouldReceive('setPermissionsTeamId'); $this->app->instance(\Spatie\Permission\PermissionRegistrar::class, $registrar);
        $limiter = new \Illuminate\Cache\RateLimiter(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        $limiter->for('api', fn () => \Illuminate\Cache\RateLimiting\Limit::none()); $this->app->instance(\Illuminate\Cache\RateLimiter::class, $limiter);
        $this->user = \Mockery::mock(User::class)->makePartial();
        $this->user->setRawAttributes(['id' => 7, 'active_company_id' => 1, 'branch_id' => 10]);
        $this->user->shouldReceive('checkPermissionTo', 'hasPermissionTo')->andReturnUsing(fn ($p) => in_array($p, $this->permissions, true));
        $this->user->shouldReceive('getAllowedBranchIds')->andReturnUsing(fn () => $this->allowed);
        $this->user->shouldReceive('hasCapability')->andReturn(false); $this->user->shouldReceive('getBalanceAttribute')->andReturn(0);
        $auth = new AuthManager($this->app); $auth->viaRequest('fixture', fn (Request $r) => $r->bearerToken() === 'fixture' ? $this->user : null);
        $this->app->instance('auth', $auth); $this->app->bind(\Illuminate\Contracts\Auth\Factory::class, fn () => $auth);
        $this->router = new Router($events, $this->app); $this->app->instance('router', $this->router);
        $this->router->aliasMiddleware('auth', \Illuminate\Auth\Middleware\Authenticate::class);
        $this->router->aliasMiddleware('scope_company', \App\Http\Middleware\ScopePermissionsByCompany::class);
        $this->router->aliasMiddleware('branch_context', \App\Http\Middleware\BranchContextMiddleware::class);
        $this->router->aliasMiddleware('throttle', \Illuminate\Routing\Middleware\ThrottleRequests::class);
        $this->router->group(['prefix' => 'api/v1'], dirname(__DIR__, 2).'/routes/api.php');
        $excel = \Mockery::mock(\Maatwebsite\Excel\Excel::class);
        $this->app->instance('excel', $excel);
        $excel->shouldReceive('download')->andReturnUsing(function ($export, $filename) {
            $this->exported = $export->query()->get()->map(fn ($row) => $export->map($row))->all();
            return new StreamedResponse(fn () => print('synthetic-xlsx'), 200);
        });
    }

    private function call(string $path = '', array $params = [], array $headers = [], bool $authenticated = true, string $method = 'GET')
    {
        $url = $path === 'legacy' ? '/api/v1/logs' : '/api/v1/activity-logs'.$path;
        $r = Request::create($url, $method, $params); $r->headers->set('Accept', 'application/json');
        if ($authenticated) $r->headers->set('Authorization', 'Bearer fixture');
        foreach ($headers as $key => $value) $r->headers->set($key, $value);
        $r->setUserResolver(fn () => $this->app['auth']->user());
        $this->app->instance('request', $r);
        \Illuminate\Pagination\Paginator::currentPageResolver(fn ($name = 'page') => (int) $r->input($name, 1));
        $this->app['auth']->forgetGuards(); config(['app.active_branch_id' => null]);
        try { return $this->router->dispatch($r); }
        catch (AuthenticationException) { return new JsonResponse(['message' => 'Unauthenticated'], 401); }
    }
    private function ids($r): array { $this->assertSame(200, $r->getStatusCode(), $r->getContent()); $ids = array_column(json_decode($r->getContent(), true)['data'], 'id'); sort($ids); return $ids; }
    private function csv($r): string { $this->assertSame(200, $r->getStatusCode()); ob_start(); $r->sendContent(); return ob_get_clean(); }
    private function range(): array { return ['date_from' => '2026-11-01', 'date_to' => '2026-12-01']; }

    public function test_all_seven_read_paths_deny_guests_and_staff_without_permission_before_log_data_access(): void
    {
        foreach ([[false, [], 401], [true, [], 403], [true, ['activity_logs.page', 'activity_logs.delete_all'], 403]] as [$auth, $permissions, $status]) {
            $this->permissions = $permissions;
            foreach (['', '/1', '/subject/logs', '/user/99', '/invoice/77', '/export', 'legacy'] as $path) {
                $db = $this->db->getConnection(); $db->enableQueryLog(); $db->flushQueryLog();
                $r = $this->call($path, ['company_id' => 2, 'subject_id' => 77], [], $auth, $path === '/export' ? 'POST' : 'GET');
                $this->assertSame($status, $r->getStatusCode(), $path); $this->assertSame([], $db->getQueryLog());
            }
        }
    }

    public function test_company_admin_all_and_legacy_index_never_include_foreign_or_unowned_company(): void
    {
        $expected = [1, 2, 3, 4, 7, 8];
        $this->assertSame($expected, $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame($expected, $this->ids($this->call('legacy', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame($expected, $this->ids($this->call('', [], ['X-Branch-Id' => 'all', 'X-HWNIX-COMPANY' => '2', 'X-Company-Id' => '2'])));
        $this->assertSame(404, $this->call('/9', [], ['X-Branch-Id' => 'all'])->getStatusCode());
        $this->assertSame([1, 3, 7, 8], $this->ids($this->call('', [], ['X-Branch-Id' => '10'])));
        $r = $this->call('', ['search' => 'FOREIGN-COMPANY-DATA'], ['X-Branch-Id' => 'all']);
        $this->assertSame([], $this->ids($r)); $this->assertSame(0, json_decode($r->getContent(), true)['total']);
    }

    public function test_foreign_id_subject_user_and_invoice_paths_share_the_same_tenant_boundary(): void
    {
        $this->assertSame(404, $this->call('/5', [], ['X-Branch-Id' => 'all'])->getStatusCode());
        $this->assertSame([], $this->ids($this->call('/user/99', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame([1, 3, 4, 7, 8], $this->ids($this->call('/subject/logs', ['subject_type' => 'App\\Models\\Invoice', 'subject_id' => 77], ['X-Branch-Id' => 'all'])));
        $this->assertSame([1, 2, 3, 4, 7, 8], $this->ids($this->call('/invoice/77', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame([], $this->ids($this->call('/invoice/999')));
    }

    public function test_staff_self_all_and_descendants_are_intersected_with_authorized_branches(): void
    {
        $this->permissions = ['activity_logs.view_self'];
        $this->assertSame([1, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame([], $this->ids($this->call('/user/8')));
        $this->assertSame([1, 8], $this->ids($this->call('/user/7')));
        $this->assertSame(404, $this->call('/3')->getStatusCode());
        $this->permissions = ['activity_logs.view_children'];
        $this->assertSame([1, 3, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        $this->allowed = [10, 11, 20];
        $this->assertSame([1, 2, 3, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        $this->permissions = ['activity_logs.view_all'];
        $this->assertSame([1, 2, 3, 7, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        // Cyclic hierarchy remains bounded and never crosses the company membership boundary.
        $this->db->getConnection()->table('company_user')->where('user_id', 7)->update(['created_by' => 9]);
        $this->permissions = ['activity_logs.view_children'];
        $this->assertSame([1, 2, 3, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
    }

    public function test_inactive_membership_company_or_unassigned_branch_cannot_read_data(): void
    {
        foreach (['20', 'invalid', '0'] as $branch) $this->assertSame(403, $this->call('', [], ['X-Branch-Id' => $branch])->getStatusCode());
        $this->permissions = ['activity_logs.view_all']; $this->assertSame(403, $this->call('', [], ['X-Branch-Id' => '11'])->getStatusCode());
        foreach ([2, [], null, 'bad'] as $company) $this->assertSame(403, $this->call('', ['company_id' => $company])->getStatusCode());
        $this->db->getConnection()->table('company_user')->where('user_id', 7)->update(['status' => 'inactive']);
        $this->assertSame(403, $this->call()->getStatusCode());
        $this->permissions = ['admin.super']; $this->user->active_company_id = null;
        $this->assertSame(422, $this->call()->getStatusCode());
        $this->user->active_company_id = 999; $this->assertSame(422, $this->call()->getStatusCode());
    }

    public function test_super_permission_exception_remains_tenant_scoped_and_is_audited(): void
    {
        $this->permissions = ['admin.super'];
        $this->db->getConnection()->table('company_user')->where('user_id', 7)->delete();
        $this->assertSame([1, 2, 3, 4, 7, 8], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
        $this->assertSame(404, $this->call('/5')->getStatusCode());
        $this->assertNotEmpty($this->logger->records);
        $this->assertSame(1, $this->logger->records[0][1]['company_id']);
        $this->assertArrayNotHasKey('payload', $this->logger->records[0][1]);
        $this->user->active_company_id = 2; $this->user->branch_id = 20;
        $this->assertSame([5], $this->ids($this->call('', [], ['X-Branch-Id' => 'all'])));
    }

    public function test_resources_redact_recursive_snapshots_and_do_not_serialize_subject_or_user_secrets(): void
    {
        $before = $this->db->getConnection()->table('activity_logs')->where('id', 1)->value('old_values');
        $r = $this->call('/1'); $this->assertSame(200, $r->getStatusCode()); $body = $r->getContent();
        foreach (['fixture-password', 'fixture-private', 'fixture-nested-token', 'fixture-cipher', 'fixture-key', 'fixture-user-password', 'fixture-user-token', 'fixture-url-secret', 'fixture-bearer', 'fixture-opaque-authorization'] as $secret) $this->assertStringNotContainsString($secret, $body);
        $data = json_decode($body, true)['data'];
        $this->assertSame('before', $data['old_values']['name']); $this->assertSame('after', $data['new_values']['name']);
        $this->assertSame('[REDACTED]', $data['old_values']['encoded']['access_token']);
        $this->assertSame('/api/v1/example', $data['url']); $this->assertArrayNotHasKey('subject', $data);
        $this->assertSame(['id', 'nickname', 'name', 'avatar_url'], array_keys($data['user']));
        $this->assertSame($before, $this->db->getConnection()->table('activity_logs')->where('id', 1)->value('old_values'));
    }

    public function test_legacy_json_aliases_and_opaque_snapshots_fail_closed(): void
    {
        $r = Request::create('/');
        $model = new ActivityLog(); $model->setRawAttributes(['id' => 88, 'data_old' => '{"password":"synthetic-old","name":"safe"}', 'data_new' => 'opaque-secret']);
        $data = (new \App\Http\Resources\ActivityLogResource($model))->resolve($r);
        $this->assertSame('[REDACTED]', $data['old_values']['password']); $this->assertSame('safe', $data['old_values']['name']);
        $this->assertSame('[REDACTED]', $data['new_values']);
    }

    public function test_subject_aliases_use_real_schema_columns_and_morph_maps_without_loading_subjects(): void
    {
        Relation::morphMap(['invoice' => 'App\\Models\\Invoice'], false);
        $r = $this->call('', ['subject_type' => 'invoice', 'subject_id' => 77], ['X-Branch-Id' => '10']);
        $this->assertSame([1, 3, 7, 8], $this->ids($r));
        $this->assertFalse($this->db->getConnection()->getSchemaBuilder()->hasColumn('activity_logs', 'subject_type'));
    }

    public function test_csv_and_excel_mapping_export_only_scoped_rows(): void
    {
        foreach (['admin.company', 'activity_logs.view_self'] as $permission) {
            $this->permissions = [$permission];
            $csv = $this->csv($this->call('/export', $this->range(), ['X-Branch-Id' => 'all'], true, 'POST'));
            $this->assertStringContainsString('ALLOWED-EVENT-1', $csv); $this->assertStringNotContainsString('FOREIGN-COMPANY-DATA', $csv);
            if ($permission === 'activity_logs.view_self') $this->assertStringNotContainsString('ALLOWED-EVENT-3', $csv);
            $r = $this->call('/export', array_merge($this->range(), ['format' => 'excel']), ['X-Branch-Id' => 'all'], true, 'POST');
            $this->assertSame(200, $r->getStatusCode());
            $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
            $flat = json_encode($this->exported); $this->assertStringNotContainsString('FOREIGN-COMPANY-DATA', $flat);
            $this->assertStringNotContainsString('fixture-', $flat);
        }
    }

    public function test_bad_filters_are_422_and_valid_pagination_keeps_existing_envelope(): void
    {
        foreach ([['per_page' => 101], ['page' => 0], ['date_from' => 'bad'], ['search' => []]] as $params) $this->assertSame(422, $this->call('', $params)->getStatusCode());
        $r = $this->call('', ['per_page' => 1], ['X-Branch-Id' => 'all']); $data = json_decode($r->getContent(), true);
        $this->assertCount(1, $data['data']); $this->assertSame(6, $data['total']); $this->assertSame(1, $data['meta']['per_page']);
        $this->assertSame(422, $this->call('/export', [], [], true, 'POST')->getStatusCode());
    }


    private function addEvents(int $count): void
    {
        $template = (array) $this->db->getConnection()->table('activity_logs')->where('id', 1)->first();
        unset($template['id']);
        for ($offset = 0; $offset < $count; $offset += 100) {
            $this->db->getConnection()->table('activity_logs')->insert(array_fill(0, min(100, $count - $offset), $template));
        }
    }

    public function test_invoice_legacy_boundary_and_opt_in_pagination_preserve_every_event(): void
    {
        foreach (['/user/7', '/invoice/77', '/subject/logs'] as $path) {
            foreach ([0, 101, 'invalid'] as $size) {
                $this->assertSame(422, $this->call($path, ['subject_type' => 'App\\Models\\Invoice', 'subject_id' => 77, 'per_page' => $size])->getStatusCode());
            }
        }
        $this->assertArrayNotHasKey('meta', json_decode($this->call('/invoice/77')->getContent(), true));
        $this->addEvents(101);
        $this->assertSame(422, $this->call('/invoice/77')->getStatusCode());
        $seen = [];
        for ($page = 1; $page <= 3; $page++) {
            $response = $this->call('/invoice/77', ['page' => $page, 'per_page' => 50], ['X-Branch-Id' => 'all']);
            $this->assertSame(200, $response->getStatusCode());
            $body = json_decode($response->getContent(), true);
            $this->assertSame(107, $body['total']);
            foreach ($body['data'] as $row) $seen[] = $row['id'];
        }
        $this->assertCount(107, array_unique($seen));
        $this->assertSame(array_values(array_reverse(array_unique(array_merge([1, 2, 3, 4, 7, 8], range(10, 110))))), $seen);
    }

    public function test_csv_reads_bounded_keyset_batches_and_excludes_later_inserts(): void
    {
        $this->addEvents(550);
        $response = $this->call('/export', $this->range(), ['X-Branch-Id' => 'all'], true, 'POST');
        $this->assertInstanceOf(StreamedResponse::class, $response);
        // This matching insert occurs after the preflight cutoff, before the body starts.
        $this->addEvents(1);
        $db = $this->db->getConnection(); $db->enableQueryLog(); $db->flushQueryLog();
        $csv = $this->csv($response);
        $lines = array_values(array_filter(explode("\n", trim($csv))));
        $this->assertCount(557, $lines); // Header + six pre-existing events + 550 added events.
        $this->assertStringNotContainsString('FOREIGN-COMPANY-DATA', $csv);
        $queries = array_filter($db->getQueryLog(), fn ($query) => str_contains($query['query'], 'from "activity_logs"'));
        $this->assertCount(3, $queries);
        foreach ($queries as $query) $this->assertStringContainsString('limit 250', $query['query']);
        $db->disableQueryLog();
    }

    public function test_interactive_export_limit_rejects_oversized_csv_and_excel_before_body(): void
    {
        $this->addEvents(5000);
        foreach (['csv', 'excel'] as $format) {
            $response = $this->call('/export', array_merge($this->range(), ['format' => $format]), [], true, 'POST');
            $this->assertSame(422, $response->getStatusCode());
            $this->assertArrayHasKey('date_to', json_decode($response->getContent(), true)['errors']);
        }
        $this->assertSame([], $this->exported);
    }

    protected function tearDown(): void
    {
        \Illuminate\Pagination\Paginator::currentPageResolver(fn () => 1);
        Relation::morphMap([], false); $this->db->getConnection()->disconnect(); Model::clearBootedModels();
        Facade::clearResolvedInstances(); Facade::setFacadeApplication(null); \Mockery::close(); parent::tearDown();
    }
}
