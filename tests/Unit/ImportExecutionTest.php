<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\ExportImport\Jobs\{QueuedImportJob, QueuedExportJob};
use Modules\ExportImport\Models\ExportImportJob;
use Modules\ExportImport\Services\{ImportSummary, JobFiles, JobLease, JobFileMaintenance};

class ImportExecutionTest extends \Tests\Support\ExportImportHarness
{
    private function fixture(array $rows, array $attributes = []): int
    {
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['ID', 'name', 'description', 'active'], ',', '"', '');
        foreach ($rows as $row) fputcsv($stream, $row, ',', '"', '');
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
        $path = 'imports/1/'.bin2hex(random_bytes(8)).'.csv';
        Storage::disk('local')->put($path, $csv);
        return DB::table('export_import_jobs')->insertGetId($attributes + [
            'type' => 'import', 'model_type' => 'products', 'status' => 'pending', 'progress' => 0,
            'file_path' => $path, 'file_disk' => 'local', 'input_sha256' => hash('sha256', $csv),
            'company_id' => 1, 'branch_id' => 10, 'created_by' => 7, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function job(int $id): object { return DB::table('export_import_jobs')->find($id); }

    public function test_real_migrations_enforce_unique_logical_row_and_non_destructive_rollback(): void
    {
        $id = $this->fixture([[1, 'منتج', 'وصف', 'نعم']]);
        (new QueuedImportJob($id))->handle();
        $record = (array) DB::table('import_row_results')->first(); unset($record['id']);
        try { DB::table('import_row_results')->insert($record); $this->fail('Unique ledger key was not enforced.'); }
        catch (\Illuminate\Database\QueryException) { $this->assertSame(1, DB::table('import_row_results')->count()); }
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_04_000001_add_private_import_execution_ledger.php';
        try { $migration->down(); $this->fail('Destructive rollback must be refused.'); }
        catch (\RuntimeException) { $this->assertSame(1, DB::table('products')->count()); }
    }

    public function test_crash_after_committed_row_retries_without_duplicate_effects(): void
    {
        $id = $this->fixture([[1, 'Same', '', 'yes'], [2, 'Same', '', 'yes'], [3, 'Same', '', 'yes']]);
        $crash = new class($id) extends QueuedImportJob {
            protected function processRow(object $job, string $owner, int $number, array $row): void
            {
                parent::processRow($job, $owner, $number, $row);
                if ($number === 2) throw new \RuntimeException('synthetic private CSV secret');
            }
        };
        try { $crash->handle(); $this->fail('Expected interruption.'); }
        catch (\RuntimeException $e) { $this->assertNull($e->getPrevious()); $this->assertStringNotContainsString('secret', $e->getMessage()); }
        $this->assertSame(2, DB::table('products')->count());
        $first = DB::table('products')->orderBy('id')->pluck('slug')->all();
        (new QueuedImportJob($id))->handle();
        (new QueuedImportJob($id))->handle();
        $this->assertSame('completed', $this->job($id)->status);
        $this->assertSame(3, DB::table('products')->count());
        $this->assertSame(3, DB::table('import_row_results')->count());
        $this->assertSame($first, DB::table('products')->orderBy('id')->limit(2)->pluck('slug')->all());
        $this->assertSame(3, ImportSummary::forJob($id)['success_count']);
    }

    public function test_product_and_ledger_are_one_transaction(): void
    {
        $id = $this->fixture([[1, 'Rollback', '', 'yes']]);
        DB::statement("CREATE TRIGGER reject_row BEFORE INSERT ON import_row_results BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try { (new QueuedImportJob($id))->handle(); } catch (\RuntimeException) {}
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame(0, DB::table('import_row_results')->count());
        DB::statement('DROP TRIGGER reject_row');
        (new QueuedImportJob($id))->handle();
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_live_claim_excludes_second_worker_and_expired_owner_cannot_finish(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        $this->assertNotNull(JobLease::claim($id, 'import', 'first'));
        $this->assertNull(JobLease::claim($id, 'import', 'second'));
        (new QueuedImportJob($id))->handle();
        $this->assertSame(0, DB::table('products')->count());
        DB::table('export_import_jobs')->where('id', $id)->update(['lease_expires_at' => now()->subSeconds(1)]);
        $this->assertNotNull(JobLease::claim($id, 'import', 'second'));
        JobLease::finish($id, 'first', ['status' => 'completed']);
        $this->assertSame('second', $this->job($id)->lease_owner);
        $this->assertSame('processing', $this->job($id)->status);
        JobLease::finish($id, 'second', ['status' => 'failed']);
        (new QueuedImportJob($id))->handle();
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_changed_file_is_rejected_before_creating_more_products(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        Storage::disk('local')->put($this->job($id)->file_path, "ID,name\n1,Changed");
        try { (new QueuedImportJob($id))->handle(); } catch (\RuntimeException) {}
        $this->assertSame('file_changed', json_decode($this->job($id)->errors, true)['error_code']);
        $this->assertSame(0, DB::table('products')->count());
    }

    public function test_historical_import_cannot_replay_untracked_effects(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']], ['input_sha256' => null]);
        (new QueuedImportJob($id))->handle();
        $this->assertSame('legacy_import_requires_review', json_decode($this->job($id)->errors, true)['error_code']);
        $this->assertSame(0, DB::table('products')->count());
    }

    public function test_unsupported_jobs_fail_without_generating_a_file(): void
    {
        foreach (['invoices', 'customers'] as $type) {
            $id = $this->fixture([], ['type' => 'export', 'model_type' => $type]);
            (new QueuedExportJob($id))->handle();
            $this->assertSame('failed', $this->job($id)->status);
            $this->assertSame('unsupported_type', json_decode($this->job($id)->errors, true)['error_code']);
        }
        $this->assertSame([], Storage::disk('local')->allFiles('exports'));
    }

    public function test_csv_records_with_multiline_fields_and_arabic_names_are_counted_once(): void
    {
        $id = $this->fixture([[1, 'منتج عربي', "سطر أول\nسطر ثان", 'نعم'], [2, '', 'invalid', 'no']]);
        (new QueuedImportJob($id))->handle();
        $summary = ImportSummary::forJob($id);
        $this->assertSame(1, $summary['success_count']); $this->assertSame(1, $summary['failed_count']);
        $this->assertSame(2, $summary['failed_details'][0]['row']);
        $this->assertSame(100, $this->job($id)->progress);
        $this->assertSame("سطر أول\nسطر ثان", DB::table('products')->value('desc'));
        $this->assertSame([], Storage::disk('public')->allFiles('imports'));
    }

    public function test_1000_identical_names_have_unique_slugs_without_existing_slug_probes(): void
    {
        $id = $this->fixture(array_fill(0, 1000, [1, str_repeat('ع', 250), '', 'yes']));
        $probes = 0; $writes = 0;
        DB::listen(function ($query) use (&$probes, &$writes) {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'slug')) ++$probes;
            if (str_starts_with(strtolower($query->sql), 'update "export_import_jobs"')) ++$writes;
        });
        (new QueuedImportJob($id))->handle();
        $measuredProbes = $probes;
        $this->assertSame(1000, DB::table('products')->count());
        $this->assertSame(1000, DB::table('products')->distinct()->count('slug'));
        $this->assertSame(0, $measuredProbes);
        $this->assertLessThan(40, $writes);
        $this->assertLessThanOrEqual(255, strlen(DB::table('products')->value('slug')));
    }

    public function test_all_invalid_rows_have_bounded_summary_and_no_raw_data(): void
    {
        $id = $this->fixture(array_fill(0, 1000, [1, '', 'RAW-PRIVATE-FIXTURE', 'no']));
        (new QueuedImportJob($id))->handle();
        $summary = json_decode($this->job($id)->errors, true);
        $this->assertSame(1000, $summary['failed_count']);
        $this->assertCount(20, $summary['failed_details']);
        $this->assertTrue($summary['details_truncated']);
        $this->assertLessThan(8000, strlen($this->job($id)->errors));
        $this->assertStringNotContainsString('RAW-PRIVATE', $this->job($id)->errors);
        $this->assertStringNotContainsString('RAW-PRIVATE', json_encode(DB::table('import_row_results')->get()));
        $this->assertSame('failed', $this->job($id)->status);
    }

    public function test_history_raw_errors_are_not_serialized(): void
    {
        $safe = ImportSummary::safe(['message' => 'SQL password=fixture', 'trace' => 'private',
            'failed_details' => [['row' => 1, 'data' => ['secret'], 'reason' => 'SQL private']]]);
        $this->assertStringNotContainsString('private', json_encode($safe));
        $this->assertArrayNotHasKey('data', $safe['failed_details'][0]);
    }

    public function test_failed_callback_preserves_active_owner_and_completed_effects(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        JobLease::claim($id, 'import', 'live');
        (new QueuedImportJob($id))->failed(new \RuntimeException('secret'));
        $this->assertSame('live', $this->job($id)->lease_owner);
        DB::table('export_import_jobs')->where('id', $id)->update(['lease_expires_at' => now()->subSecond()]);
        (new QueuedImportJob($id))->failed(null);
        $this->assertSame('failed', $this->job($id)->status);
        (new QueuedImportJob($id))->handle();
        (new QueuedImportJob($id))->failed(null);
        $this->assertSame('completed', $this->job($id)->status);
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_migration_dry_run_copy_checksum_reference_and_public_cleanup_are_resumable(): void
    {
        $service = new JobFileMaintenance();
        $this->assertSame('would_migrate', $service->migrate(1));
        $this->assertSame('migrated', $service->migrate(1, true));
        $job = $this->job(1);
        $this->assertSame('local', $job->file_disk);
        $this->assertSame("ID,name\n1,fixture", Storage::disk('local')->get($job->file_path));
        $this->assertFalse(Storage::disk('public')->exists('exports/1/fixture.csv'));
        $this->assertSame('private', $service->migrate(1, true));
        $this->assertSame(200, $this->request()->getStatusCode());
    }

    public function test_migration_recovers_after_reference_commit_before_delete(): void
    {
        $service = new JobFileMaintenance();
        $source = 'exports/1/fixture.csv'; $target = 'exports/1/recovered.csv';
        Storage::disk('local')->put($target, Storage::disk('public')->get($source));
        $this->update(['file_disk' => 'local', 'file_path' => $target, 'legacy_public_path' => $source]);
        $this->assertSame('migrated', $service->migrate(1, true));
        $this->assertFalse(Storage::disk('public')->exists($source));
        $this->assertNull($this->job(1)->legacy_public_path);
    }

    public function test_migration_never_deletes_a_mismatched_or_shared_source(): void
    {
        $source = 'exports/1/fixture.csv';
        Storage::disk('local')->put('exports/1/bad.csv', 'different');
        $this->update(['file_disk' => 'local', 'file_path' => 'exports/1/bad.csv', 'legacy_public_path' => $source]);
        try { (new JobFileMaintenance())->migrate(1, true); $this->fail('Mismatch must stop cleanup.'); }
        catch (\RuntimeException) { $this->assertTrue(Storage::disk('public')->exists($source)); }
        $this->update(['file_disk' => null, 'file_path' => $source, 'legacy_public_path' => null]);
        DB::table('export_import_jobs')->insert(['id' => 3, 'type' => 'export', 'model_type' => 'products', 'status' => 'completed', 'company_id' => 1, 'file_path' => $source]);
        $this->assertSame('shared_source', (new JobFileMaintenance())->migrate(1, true));
        $this->assertTrue(Storage::disk('public')->exists($source));
        $this->assertSame('migrated', (new JobFileMaintenance())->migrate(3, true));
        $this->assertSame('migrated', (new JobFileMaintenance())->migrate(1, true));
    }

    public function test_retention_does_not_delete_live_or_retryable_imports_or_public_sources(): void
    {
        $service = new JobFileMaintenance();
        $this->update(['updated_at' => now()->subDays(60)]);
        $this->assertSame('migrate_first', $service->prune(1, 30, true));
        $service->migrate(1, true);
        $this->update(['updated_at' => now()->subDays(60)]);
        $this->assertSame('would_prune', $service->prune(1, 30));
        $this->assertSame('pruned', $service->prune(1, 30, true));
        $this->assertNull($this->job(1)->file_path);
        $id = $this->fixture([[1, '', '', 'no']]);
        (new QueuedImportJob($id))->handle();
        DB::table('export_import_jobs')->where('id', $id)->update(['progress' => 10, 'updated_at' => now()->subDays(60)]);
        $this->assertSame('retry_source_retained', $service->prune($id, 30, true));
        $this->assertTrue(Storage::disk('local')->exists($this->job($id)->file_path));
        $this->assertSame(1, DB::table('import_row_results')->where('job_id', $id)->count());
    }

    public function test_traversal_and_foreign_prefix_are_rejected(): void
    {
        foreach (['../secret', 'exports/2/foreign.csv', 'https://foreign.invalid/x', 'exports/1/../secret'] as $path) {
            $this->update(['file_path' => $path]);
            $this->assertSame(404, $this->request()->getStatusCode());
        }
    }

    public function test_status_and_streamed_error_details_require_company_branch_and_import_permission(): void
    {
        $id = $this->fixture([[1, '', 'secret', 'no']]);
        (new QueuedImportJob($id))->handle();
        $this->permissions = ['products.export'];
        $this->assertSame(403, $this->request(true, $id, [], true)->getStatusCode());
        $this->permissions = ['products.import'];
        $this->assertSame(200, $this->request(true, $id, [], true)->getStatusCode());
        $request = Request::create('/api/v1/export-import/'.$id.'/errors');
        $request->headers->set('Authorization', 'Bearer fixture-user');
        $this->app->instance('request', $request); $this->app['auth']->forgetGuards();
        $response = $this->router->dispatch($request);
        $this->assertSame(200, $response->getStatusCode());
        ob_start(); $response->sendContent(); $csv = ob_get_clean();
        $this->assertStringContainsString('1,', $csv); $this->assertStringNotContainsString('secret', $csv);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->user->active_company_id = 2;
        $this->assertSame(404, $this->request(true, $id, ['X-Company-Id' => '1'], true)->getStatusCode());
    }

    public function test_unsupported_export_validation_does_not_schedule(): void
    {
        $request = Request::create('/api/v1/export-import/export', 'POST', ['model_type' => 'invoices']);
        $request->headers->set('Authorization', 'Bearer fixture-user');
        $this->app->instance('request', $request); $this->app['auth']->forgetGuards();
        try { $this->router->dispatch($request); $this->fail('Unsupported type must be 422.'); }
        catch (ValidationException $e) { $this->assertSame(422, $e->status); }
        $this->assertCount(0, $this->queued);
    }
    public function test_slug_collision_has_bounded_deterministic_fallback_and_separate_jobs_are_legitimate(): void
    {
        $id = $this->fixture([[1, 'Same', '', 'yes']]);
        DB::table('products')->insert(['name' => 'Existing', 'slug' => 'same-i'.$id.'-r1', 'company_id' => 2]);
        (new QueuedImportJob($id))->handle();
        $product = DB::table('products')->where('company_id', 1)->first();
        $this->assertNotSame('same-i'.$id.'-r1', $product->slug);
        (new QueuedImportJob($id))->handle();
        $another = $this->fixture([[1, 'Same', '', 'yes']]);
        (new QueuedImportJob($another))->handle();
        $this->assertSame(3, DB::table('products')->count());
        DB::table('products')->where('id', $product->id)->delete();
        DB::table('export_import_jobs')->where('id', $id)->update(['status' => 'failed']);
        (new QueuedImportJob($id))->handle();
        $this->assertSame(2, DB::table('products')->count(), 'Deleting a product must not reopen an executed import row.');
    }

    public function test_private_orphans_are_pruned_only_after_retention_and_without_live_jobs(): void
    {
        $disk = Storage::disk('local');
        $disk->put('imports/1/orphan.csv', 'fixture');
        $disk->put('imports/1/recent.csv', 'fixture');
        touch($disk->path('imports/1/orphan.csv'), now()->subDays(60)->getTimestamp());
        $service = new JobFileMaintenance();
        $this->assertSame(1, $service->pruneOrphans(30)['orphans']);
        $this->assertTrue($disk->exists('imports/1/orphan.csv'));
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        $this->assertSame(0, $service->pruneOrphans(30, true)['orphans']);
        DB::table('export_import_jobs')->where('id', $id)->update(['status' => 'failed']);
        $this->assertSame(1, $service->pruneOrphans(30, true)['orphans']);
        $this->assertFalse($disk->exists('imports/1/orphan.csv'));
        $this->assertTrue($disk->exists('imports/1/recent.csv'));
        $this->assertTrue($disk->exists($this->job($id)->file_path));
    }

    public function test_import_upload_uses_trusted_company_and_branch_and_stores_only_private(): void
    {
        $this->permissions = ['products.import'];
        $file = UploadedFile::fake()->createWithContent('products.csv', "ID,name,desc,active\n1,Fixture,,yes\n");
        $request = Request::create('/api/v1/export-import/import', 'POST', ['model_type' => 'products', 'company_id' => 2, 'branch_id' => 20], [], ['file' => $file]);
        $request->headers->set('Authorization', 'Bearer fixture-user');
        $request->headers->set('X-Branch-Id', '10');
        $request->headers->set('X-Company-Id', '2');
        $this->app->instance('request', $request); $this->app['auth']->forgetGuards();
        $response = ExportImportJob::withoutEvents(fn () => $this->router->dispatch($request));
        $this->assertSame(202, $response->getStatusCode());
        $id = json_decode($response->getContent(), true)['data']['id'];
        $job = $this->job($id);
        $this->assertSame(1, $job->company_id); $this->assertSame(10, $job->branch_id);
        $this->assertSame('local', $job->file_disk);
        $this->assertTrue(Storage::disk('local')->exists($job->file_path));
        $this->assertSame([], Storage::disk('public')->allFiles('imports'));
        $this->assertSame(JobFiles::hash('local', $job->file_path), $job->input_sha256);
        $this->assertCount(1, $this->queued);
        $this->queued[0]->handle();
        $this->assertSame(1, DB::table('products')->value('company_id'));
    }

    public function test_database_insert_failure_removes_unreferenced_private_upload(): void
    {
        $this->permissions = ['products.import'];
        DB::statement("CREATE TRIGGER reject_job BEFORE INSERT ON export_import_jobs BEGIN SELECT RAISE(ABORT, 'synthetic failure'); END");
        $request = Request::create('/api/v1/export-import/import', 'POST', ['model_type' => 'products'], [], [
            'file' => UploadedFile::fake()->createWithContent('products.csv', "ID,name\n1,Fixture")]);
        $request->headers->set('Authorization', 'Bearer fixture-user');
        $this->app->instance('request', $request); $this->app['auth']->forgetGuards();
        $response = ExportImportJob::withoutEvents(fn () => $this->router->dispatch($request));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertCount(0, $this->queued);
        $this->assertSame([], Storage::disk('local')->allFiles('imports'));
    }

    public function test_maintenance_command_defaults_to_dry_run_and_rejects_unsafe_arguments(): void
    {
        $command = new \Modules\ExportImport\Console\Commands\MaintainJobFiles();
        $command->setLaravel($this->app);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $this->assertSame(0, $tester->execute(['operation' => 'migrate', '--id' => '1']));
        $this->assertStringContainsString('would_migrate', $tester->getDisplay());
        $this->assertTrue(Storage::disk('public')->exists('exports/1/fixture.csv'));
        $this->assertSame(1, $tester->execute(['operation' => 'prune', '--days' => '1', '--apply' => true]));
    }

    public function test_live_jobs_are_never_migrated_or_pruned(): void
    {
        $this->update(['status' => 'processing']);
        try { (new JobFileMaintenance())->migrate(1, true); $this->fail('Live jobs must stop maintenance.'); }
        catch (\RuntimeException) { $this->assertTrue(Storage::disk('public')->exists('exports/1/fixture.csv')); }
        $this->assertSame('skipped', (new JobFileMaintenance())->prune(1, 30, true));
    }

    public function test_terminal_failure_notification_is_recorded_without_clearing_live_owner(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        JobLease::claim($id, 'import', 'live');
        (new QueuedImportJob($id))->failed(null);
        $this->assertNotNull($this->job($id)->worker_failure_at);
        $resource = new \Modules\ExportImport\Http\Resources\ExportImportJobResource(ExportImportJob::withoutGlobalScopes()->find($id));
        $this->assertSame('processing', $resource->toArray($this->app['request'])['status']);
        DB::table('export_import_jobs')->where('id', $id)->update(['lease_expires_at' => now()->subSecond()]);
        $resource = new \Modules\ExportImport\Http\Resources\ExportImportJobResource(ExportImportJob::withoutGlobalScopes()->find($id));
        $this->assertSame('failed', $resource->toArray($this->app['request'])['status']);
        $this->assertSame('worker_failed', $resource->toArray($this->app['request'])['errors']['error_code']);
        $this->assertSame('live', $this->job($id)->lease_owner);
        (new QueuedImportJob($id))->handle();
        $this->assertNull($this->job($id)->worker_failure_at);
        $this->assertSame(1, DB::table('products')->count());
    }

    public function test_index_rejects_spoofed_company_and_filters_type_permissions(): void
    {
        $id = $this->fixture([[1, '', '', 'no']]);
        $this->permissions = ['products.import'];
        $request = Request::create('/api/v1/export-import');
        $request->headers->set('Authorization', 'Bearer fixture-user');
        $request->headers->set('X-Company-Id', '2');
        $this->app->instance('request', $request); $this->app['auth']->forgetGuards();
        $response = $this->router->dispatch($request);
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertStringNotContainsString('foreign.csv', $response->getContent());
        $this->assertStringNotContainsString('"company_id":2', $response->getContent());
        $this->assertStringContainsString('"type":"import"', $response->getContent());
        $this->assertStringNotContainsString('"type":"export"', $response->getContent());
    }

    public function test_partial_copy_failure_keeps_public_reference_and_cleans_partial_private_file(): void
    {
        $public = Storage::disk('public');
        $local = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        $local->shouldReceive('exists')->once()->andReturn(false);
        $local->shouldReceive('put')->once()->andReturn(false);
        $local->shouldReceive('delete')->once()->andReturn(true);
        Storage::shouldReceive('disk')->with('public')->andReturn($public);
        Storage::shouldReceive('disk')->with('local')->andReturn($local);
        try { (new JobFileMaintenance())->migrate(1, true); $this->fail('Partial copy must not publish a reference.'); }
        catch (\RuntimeException) {
            $this->assertNull($this->job(1)->file_disk);
            $this->assertTrue($public->exists('exports/1/fixture.csv'));
        }
    }

    public function test_missing_ledger_or_database_error_does_not_escape_as_raw_query_exception(): void
    {
        $id = $this->fixture([[1, 'One', '', 'yes']]);
        DB::statement('DROP TABLE import_row_results');
        try { (new QueuedImportJob($id))->handle(); $this->fail('Missing ledger must stop import.'); }
        catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(\Illuminate\Database\QueryException::class, $e);
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('SQL', $e->getMessage());
        }
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame('failed', $this->job($id)->status);
    }

}
