<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class ApplicationSandboxTest extends TestCase
{
    public function createApplication()
    {
        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'mysql';
        putenv('DB_CONNECTION=mysql');
        $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = '/untrusted/config.php';
        putenv('APP_CONFIG_CACHE=/untrusted/config.php');
        return parent::createApplication();
    }

    public function test_application_boot_ignores_external_database_and_cached_config(): void
    {
        $app = $this->app;

        self::assertTrue($app->environment('testing'));
        self::assertSame(['sqlite'], array_keys(config('database.connections')));
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        self::assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        self::assertStringStartsWith(str_replace('\\', '/', sys_get_temp_dir()).'/hwnix-tests-', $app->storagePath());
        self::assertStringStartsWith($app->storagePath(), $app->getCachedConfigPath());
        self::assertTrue(Mail::isFake());
        self::assertTrue(Queue::isFake());
        $this->expectException(\Illuminate\Http\Client\StrayRequestException::class);
        Http::get('https://unreachable.invalid/sandbox-canary');
    }
}
