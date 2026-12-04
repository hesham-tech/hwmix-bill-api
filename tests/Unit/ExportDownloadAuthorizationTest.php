<?php

namespace Tests\Unit;

use Modules\ExportImport\Http\Resources\ExportImportJobResource;
use Modules\ExportImport\Models\ExportImportJob;

/** Real routes, middleware, Eloquent scopes and local storage; no app boot, .env or providers. */
class ExportDownloadAuthorizationTest extends \Tests\Support\ExportImportHarness
{
    public function test_guest_is_rejected_by_the_actual_route_before_storage(): void
    {
        $this->app->instance('filesystem', new \stdClass());
        $this->assertSame(401, $this->request(false)->getStatusCode());
    }

    public function test_foreign_company_is_not_found_even_with_a_spoofed_company_header(): void
    {
        $this->assertSame(404, $this->request(true, 2, ['X-HWNIX-COMPANY' => '2', 'X-Company-Id' => '2'])->getStatusCode());
    }

    public function test_permission_is_required_before_storage(): void
    {
        $this->permissions = ['admin.company'];
        $this->app->instance('filesystem', new \stdClass());
        $this->assertSame(403, $this->request()->getStatusCode());
    }

    public function test_authorized_user_receives_only_the_expected_file(): void
    {
        $response = $this->request();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $this->permissionCompany);
        $this->assertStringContainsString('products_export_1.csv', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        ob_start();
        $response->sendContent();
        $this->assertSame("ID,name\n1,fixture", ob_get_clean());
    }

    public function test_inactive_membership_and_missing_company_fail_closed(): void
    {
        $this->db->getConnection()->table('company_user')->update(['status' => 'inactive']);
        $this->assertSame(404, $this->request()->getStatusCode());
        $this->user->active_company_id = null;
        $this->assertSame(404, $this->request()->getStatusCode());
    }

    public function test_unfinished_missing_deleted_import_and_unsupported_jobs_are_denied(): void
    {
        foreach (['pending', 'processing', 'failed'] as $status) {
            $this->update(['status' => $status]);
            $this->assertSame(404, $this->request()->getStatusCode());
        }
        $this->update(['status' => 'completed', 'file_path' => 'missing.csv']);
        $response = $this->request();
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString($this->directory, $response->getContent());
        $this->update(['file_path' => null]);
        $this->assertSame(404, $this->request()->getStatusCode());
        $this->update(['file_path' => 'exports/1/fixture.csv', 'deleted_at' => '2026-01-01']);
        $this->assertSame(404, $this->request()->getStatusCode());
        $this->update(['deleted_at' => null, 'type' => 'import']);
        $this->assertSame(404, $this->request()->getStatusCode());
        $this->update(['type' => 'export', 'model_type' => 'invoices']);
        $this->assertSame(403, $this->request()->getStatusCode());
    }

    public function test_branch_scope_is_retained_and_super_admin_stays_in_selected_company(): void
    {
        $this->permissions = ['products.export'];
        $this->update(['branch_id' => 11]);
        $this->assertSame(404, $this->request()->getStatusCode());
        $this->permissions = ['admin.super'];
        $this->assertSame(404, $this->request(true, 2)->getStatusCode());
        $this->update(['branch_id' => 10]);
        $this->assertSame(200, $this->request()->getStatusCode());
    }

    public function test_resource_returns_the_actual_named_authenticated_route(): void
    {
        $job = new ExportImportJob(['id' => 1, 'branch_id' => 10, 'type' => 'export', 'model_type' => 'products', 'status' => 'completed', 'file_path' => 'exports/1/fixture.csv']);
        $resource = (new ExportImportJobResource($job))->toArray($this->app['request']);
        $this->assertSame('https://fixture.invalid/api/v1/export-import/download/1', $resource['download_url']);
        $route = $this->router->getRoutes()->getByName('api.export-import.download');
        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
    }

    public function test_post_worker_follow_up_and_download_keep_the_selected_branch(): void
    {
        $this->permissions = ['products.export'];
        $db = $this->db->getConnection();
        $db->table('branches')->insert([['id' => 11, 'company_id' => 1], ['id' => 20, 'company_id' => 2]]);
        $db->table('products')->insert([
            ['id' => 1, 'company_id' => 1, 'name' => 'ALLOWED-PRODUCT', 'desc' => '', 'active' => 1],
            ['id' => 2, 'company_id' => 1, 'name' => 'SHARED-CATALOG', 'desc' => '', 'active' => 1],
            ['id' => 3, 'company_id' => 2, 'name' => 'OTHER-COMPANY', 'desc' => '', 'active' => 1],
        ]);
        $response = $this->schedule(['X-Branch-Id' => '10']);
        $this->assertSame(202, $response->getStatusCode());
        $id = json_decode($response->getContent(), true)['data']['id'];
        $this->assertSame(10, (int) $db->table('export_import_jobs')->where('id', $id)->value('branch_id'));
        $this->assertCount(1, $this->queued);
        // A later branch switch must not alter the already-captured worker scope.
        config(['app.active_branch_id' => 11]);
        ExportImportJob::withoutEvents(fn () => $this->queued[0]->handle());
        $job = $db->table('export_import_jobs')->where('id', $id)->first();
        $this->assertSame('completed', $job->status);
        $csv = file_get_contents($this->directory.'/private/'.$job->file_path);
        $this->assertStringContainsString('ALLOWED-PRODUCT', $csv);
        $this->assertStringContainsString('SHARED-CATALOG', $csv);
        $this->assertStringNotContainsString('OTHER-COMPANY', $csv);
        config(['app.active_branch_id' => 10]);
        $status = $this->request(true, $id, [], true);
        $this->assertSame(200, $status->getStatusCode());
        $this->assertSame(10, (int) json_decode($status->getContent(), true)['data']['branch_id']);
        $download = $this->request(true, $id);
        $this->assertSame(200, $download->getStatusCode());
        ob_start(); $download->sendContent(); $this->assertSame($csv, ob_get_clean());
        config(['app.active_branch_id' => 11]);
        $this->assertSame(404, $this->request(true, $id)->getStatusCode());
        $this->permissions = ['admin.company', 'products.export'];
        $second = $this->schedule(['X-Branch-Id' => '11']);
        $this->assertSame(202, $second->getStatusCode());
        $secondId = json_decode($second->getContent(), true)['data']['id'];
        ExportImportJob::withoutEvents(fn () => $this->queued[1]->handle());
        $secondPath = $db->table('export_import_jobs')->where('id', $secondId)->value('file_path');
        $this->assertNotSame($job->file_path, $secondPath);
        $this->assertStringContainsString('SHARED-CATALOG', file_get_contents($this->directory.'/private/'.$secondPath));
        $this->assertSame($csv, file_get_contents($this->directory.'/private/'.$job->file_path));
    }

    public function test_bad_branch_context_never_schedules_a_company_wide_job(): void
    {
        $db = $this->db->getConnection();
        $db->table('branches')->insert([['id' => 11, 'company_id' => 1], ['id' => 20, 'company_id' => 2]]);
        $this->permissions = ['products.export'];
        foreach (['all' => 422, 'not-an-id' => 422, '0' => 422, '11' => 403, '20' => 403] as $branch => $status) {
            $this->assertSame($status, $this->schedule(['X-Branch-Id' => (string) $branch])->getStatusCode());
        }
        $this->assertCount(0, $this->queued);
        $this->assertSame(2, $db->table('export_import_jobs')->count());
        $this->permissions = ['admin.company', 'products.export'];
        $this->user->branch_id = null;
        $this->assertSame(422, $this->schedule()->getStatusCode());
        $this->assertSame(202, $this->schedule(['X-Branch-Id' => '11'])->getStatusCode());
    }

    public function test_legacy_branchless_jobs_are_not_downloadable_or_generated(): void
    {
        $this->update(['branch_id' => null]);
        $this->assertSame(404, $this->request()->getStatusCode());
        $job = new ExportImportJob(['id' => 1, 'status' => 'completed', 'file_path' => 'exports/1/fixture.csv', 'branch_id' => null]);
        $this->assertNull((new ExportImportJobResource($job))->toArray($this->app['request'])['download_url']);
        $this->update(['status' => 'pending']);
        ExportImportJob::withoutEvents(fn () => (new \Modules\ExportImport\Jobs\QueuedExportJob(1))->handle());
        $this->assertSame('failed', $this->db->getConnection()->table('export_import_jobs')->where('id', 1)->value('status'));
    }

}
