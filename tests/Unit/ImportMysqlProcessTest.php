<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImportProcessHarness;

/** Local opt-in only: a fresh disposable mysqld, empty root password, loopback port >=1024. */
class ImportMysqlProcessTest extends TestCase
{
    private ImportProcessHarness $h;
    private string $directory;
    private string $database;
    private \PDO $admin;
    private int $port;
    private array $processes = [];

    protected function setUp(): void
    {
        $port = getenv('HWNIX_IMPORT_DISPOSABLE_MYSQL_PORT');
        if (!$port || !ctype_digit($port)) $this->markTestSkipped('No explicitly provisioned disposable loopback MySQL fixture.');
        $this->port = (int) $port;
        $this->directory = sys_get_temp_dir().'/hwnix-import-process-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->database = 'hwnix_import_test_'.bin2hex(random_bytes(8));
        $this->admin = new \PDO('mysql:host=127.0.0.1;port='.$this->port, 'root', '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        // No IF NOT EXISTS: never reuse or delete a pre-existing database.
        $this->admin->exec('CREATE DATABASE `'.$this->database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->h = new ImportProcessHarness($this->directory, $this->database, $this->port);
        $schema = $this->h->db->getConnection()->getSchemaBuilder();
        foreach (['companies', 'users', 'branches'] as $table) $schema->create($table, function (Blueprint $t) use ($table) {
            $t->id(); if ($table === 'branches') { $t->unsignedBigInteger('company_id'); $t->softDeletes(); }
        });
        DB::table('companies')->insert(['id' => 1]); DB::table('users')->insert(['id' => 7]);
        DB::table('branches')->insert(['id' => 10, 'company_id' => 1]);
        $schema->create('products', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('slug')->unique(); $t->text('desc')->nullable();
            foreach (['company_id', 'created_by'] as $column) $t->unsignedBigInteger($column);
            foreach (['category_id', 'brand_id'] as $column) $t->unsignedBigInteger($column)->nullable();
            foreach (['active', 'featured', 'returnable'] as $column) $t->boolean($column);
            $t->timestamps();
        });
        (require dirname(__DIR__, 2).'/Modules/ExportImport/database/migrations/2026_05_29_000005_create_export_import_jobs_table.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_04_000001_add_private_import_execution_ledger.php')->up();
        $csv = "ID,name,description,active\n1,Same,,yes\n2,Same,,yes\n3,Same,,yes\n";
        Storage::disk('local')->put('imports/1/fixture.csv', $csv);
        DB::table('export_import_jobs')->insert(['id' => 1, 'type' => 'import', 'model_type' => 'products',
            'company_id' => 1, 'branch_id' => 10, 'created_by' => 7, 'status' => 'pending',
            'file_path' => 'imports/1/fixture.csv', 'file_disk' => 'local', 'input_sha256' => hash('sha256', $csv),
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function start(string $mode): int
    {
        $process = proc_open([PHP_BINARY, '-d', 'log_errors=0', dirname(__DIR__).'/Support/import-process-worker.php',
            $this->directory, $this->database, (string) $this->port, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
        $this->assertIsResource($process); fclose($pipes[0]);
        $this->processes[] = [$process, $pipes]; return array_key_last($this->processes);
    }

    private function finish(int $index): array
    {
        [$process, $pipes] = $this->processes[$index];
        $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); $exit = proc_close($process); unset($this->processes[$index]);
        $this->assertSame('', $err); return [$exit, $out ? json_decode($out, true) : null];
    }

    private function waitForHold(): void
    {
        $deadline = microtime(true) + 15;
        while (!is_file($this->directory.'/held')) {
            if (microtime(true) > $deadline) $this->fail('Worker did not reach the owned fixture barrier.');
            usleep(10000);
        }
    }

    public function test_two_workers_with_live_lease_create_each_product_once(): void
    {
        $one = $this->start('hold'); $this->waitForHold();
        $two = $this->finish($this->start('normal'));
        $this->assertTrue($two[1]['ok']); $this->assertSame(1, DB::table('products')->count());
        file_put_contents($this->directory.'/release', 'go');
        $this->assertTrue($this->finish($one)[1]['ok']);
        $this->assertSame(3, DB::table('products')->count());
        $this->assertSame(3, DB::table('import_row_results')->count());
    }

    public function test_lease_takeover_fences_a_still_running_old_worker(): void
    {
        $one = $this->start('hold'); $this->waitForHold();
        DB::table('export_import_jobs')->update(['lease_expires_at' => now()->subSecond()]);
        $this->assertTrue($this->finish($this->start('normal'))[1]['ok']);
        file_put_contents($this->directory.'/release', 'go');
        $this->assertFalse($this->finish($one)[1]['ok']);
        $this->assertSame(3, DB::table('products')->count());
        $this->assertSame('completed', DB::table('export_import_jobs')->value('status'));
    }

    public function test_hard_process_exit_after_commit_replays_only_unfinished_rows(): void
    {
        $this->assertSame(23, $this->finish($this->start('after_commit'))[0]);
        $this->assertSame(1, DB::table('products')->count());
        DB::table('export_import_jobs')->update(['lease_expires_at' => now()->subSecond()]);
        $this->assertTrue($this->finish($this->start('normal'))[1]['ok']);
        $this->assertSame(3, DB::table('products')->count());
        $this->assertSame(3, DB::table('import_row_results')->count());
    }

    public function test_hard_process_exit_inside_transaction_rolls_back_product_and_ledger(): void
    {
        $this->assertSame(24, $this->finish($this->start('before_commit'))[0]);
        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame(0, DB::table('import_row_results')->count());
        DB::table('export_import_jobs')->update(['lease_expires_at' => now()->subSecond()]);
        $this->assertTrue($this->finish($this->start('normal'))[1]['ok']);
        $this->assertSame(3, DB::table('products')->count());
    }


    public function test_mysql_unique_slug_collision_uses_bounded_fallback(): void
    {
        DB::table('products')->insert(['name' => 'Existing', 'slug' => 'same-i1-r1', 'desc' => '',
            'company_id' => 1, 'created_by' => 7, 'active' => 1, 'featured' => 0, 'returnable' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        $this->assertTrue($this->finish($this->start('normal'))[1]['ok']);
        $this->assertSame(4, DB::table('products')->count());
        $this->assertSame(3, DB::table('import_row_results')->count());
        $this->assertSame('completed', DB::table('export_import_jobs')->value('status'));
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) { parent::tearDown(); return; }
        file_put_contents($this->directory.'/release', 'go');
        foreach (array_keys($this->processes) as $id) $this->finish($id);
        if (isset($this->h)) $this->h->db->getDatabaseManager()->disconnect();
        if (isset($this->admin, $this->h)) $this->admin->exec('DROP DATABASE `'.$this->database.'`');
        \Illuminate\Support\Facades\Facade::clearResolvedInstances();
        \Illuminate\Support\Facades\Facade::setFacadeApplication(null);
        $path = realpath($this->directory);
        if ($path && str_starts_with($path, realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'hwnix-import-process-')) {
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($path);
        }
        parent::tearDown();
    }
}
