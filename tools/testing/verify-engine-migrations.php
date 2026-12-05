<?php

// Disposable loopback service only. Never accepts credentials, database names or remote hosts.
require __DIR__.'/../../vendor/autoload.php';
$port = $argv[1] ?? '';
if (!ctype_digit($port) || (int) $port < 1024 || (int) $port > 65535) {
    throw new InvalidArgumentException('An explicitly provisioned disposable loopback MariaDB port is required.');
}
$admin = new PDO('mysql:host=127.0.0.1;port='.$port.';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5,
]);
$version = (string) $admin->query('SELECT VERSION()')->fetchColumn();
if (!str_starts_with($version, '11.8.9-MariaDB')) {
    throw new RuntimeException('Fixture must match the verified MariaDB 11.8.9 server family.');
}
$database = 'hwnix_engine_verify_'.bin2hex(random_bytes(12));
$created = false;
$status = 1;
try {
    // No IF NOT EXISTS: never reuse a pre-existing database.
    $admin->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    $app = Tests\Support\ApplicationSandbox::create();
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    foreach (['DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port,
        'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_URL' => ''] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
    $app['db']->purge();
    $app['config']->set('database.default', 'mysql');
    $app['config']->set('database.connections', ['mysql' => [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) $port,
        'database' => $database, 'username' => 'root', 'password' => '', 'unix_socket' => '',
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
        'prefix_indexes' => true, 'strict' => true, 'engine' => null,
    ]]);
    $result = Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
    if ($result !== 0) throw new RuntimeException('Migration command returned failure.');
    $tables = Illuminate\Support\Facades\DB::select('SHOW TABLES');
    $migrations = Illuminate\Support\Facades\DB::table('migrations')->count();
    if (!$tables || !$migrations) throw new RuntimeException('No schema/migrations were verified.');
    echo 'Engine='.$version.'; migrations='.$migrations.'; tables='.count($tables)."; result=PASS\n";
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage()."\n");
} finally {
    if (isset($app)) $app['db']->disconnect();
    if ($created && preg_match('/^hwnix_engine_verify_[a-f0-9]{24}$/D', $database)) {
        $admin->exec('DROP DATABASE `'.$database.'`');
        echo "Owned disposable database removed.\n";
    }
}
exit($status);
