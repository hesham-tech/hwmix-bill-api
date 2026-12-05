<?php

namespace Tests\Support;

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/** Full application tests must never load a developer/server environment. */
final class ApplicationSandbox
{
    public static function create(): Application
    {
        $runtime = str_replace('\\', '/', sys_get_temp_dir()).'/hwnix-tests-'.bin2hex(random_bytes(12));
        foreach (['', '/bootstrap', '/framework/cache/data', '/framework/sessions', '/framework/views', '/logs', '/files'] as $path) {
            if (!mkdir($runtime.$path, 0700, true) && !is_dir($runtime.$path)) {
                throw new \RuntimeException('Unable to create isolated test runtime.');
            }
        }
        $owned = realpath($runtime);
        register_shutdown_function(static function () use ($runtime, $owned): void {
            if (!$owned || is_link($runtime) || realpath($runtime) !== $owned
                || dirname($owned) !== realpath(sys_get_temp_dir())
                || !preg_match('/^hwnix-tests-[a-f0-9]{24}$/D', basename($owned))) {
                return;
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($owned, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
                else unlink($file->getPathname());
            }
            rmdir($owned);
        });
        $values = [
            'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_CONFIG_CACHE' => $runtime.'/bootstrap/config.php',
            'APP_SERVICES_CACHE' => $runtime.'/bootstrap/services.php',
            'APP_PACKAGES_CACHE' => $runtime.'/bootstrap/packages.php',
            'APP_EVENTS_CACHE' => $runtime.'/bootstrap/events.php',
            'APP_ROUTES_CACHE' => $runtime.'/bootstrap/routes.php',
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'DB_URL' => '',
            'DB_FOREIGN_KEYS' => 'true', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'null',
        ];
        foreach ($values as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        if (preg_match('/^[A-Za-z]:\//', $runtime)) {
            $app->addAbsoluteCachePathPrefix(substr($runtime, 0, 3));
        }
        $app->useEnvironmentPath($runtime)->loadEnvironmentFrom('.env.testing');
        $app->useStoragePath($runtime);
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($runtime): void {
            $app['config']->set([
                'database.default' => 'sqlite',
                'database.connections' => ['sqlite' => [
                    'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
                ]],
                'cache.default' => 'array', 'session.driver' => 'array', 'queue.default' => 'sync',
                'mail.default' => 'array', 'logging.default' => 'null',
                'filesystems.default' => 'local',
                'filesystems.disks' => [
                    'local' => ['driver' => 'local', 'root' => $runtime.'/files/local', 'throw' => true],
                    'public' => ['driver' => 'local', 'root' => $runtime.'/files/public', 'throw' => true],
                    'private' => ['driver' => 'local', 'root' => $runtime.'/files/private', 'throw' => true],
                ],
                'view.compiled' => $runtime.'/framework/views',
            ]);
        });
        // Installed before providers boot, rather than after parent::setUp().
        $app->afterBootstrapping(RegisterFacades::class, static function (Application $app): void {
            $app->register(\Illuminate\Mail\MailServiceProvider::class);
            $app->register(\Illuminate\Queue\QueueServiceProvider::class);
            Http::preventStrayRequests();
            Mail::fake();
            Queue::fake();
        });
        return $app;
    }
}
