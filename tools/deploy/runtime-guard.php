<?php

// No environment values, command output or database credentials are printed.
$environment = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if (!in_array($environment, ['production', 'staging'], true) || !in_array($mode, ['assert', 'prepare'], true)) {
    throw new InvalidArgumentException('Unknown deployment environment/mode.');
}
$base = '/home/u715355537/apps/hwnix-bill-'.$environment;
$root = realpath(__DIR__.'/../..');
if (!$root || !preg_match('~^'.preg_quote($base, '~').'/releases/[a-f0-9]{40}-[a-f0-9]{12}$~D', $root)
    || realpath($root.'/.env') !== $base.'/shared/.env'
    || realpath($root.'/storage') !== $base.'/shared/storage') {
    throw new RuntimeException('Unexpected deployment paths.');
}
$phase = 'environment';
ob_start();
try {
    require $root.'/vendor/autoload.php';
    $env = Dotenv\Dotenv::parse(file_get_contents($root.'/.env'));
    $host = $environment === 'production' ? 'bill-api.hwnix.com' : 'staging-api.hwnix.com';
    if (($env['APP_ENV'] ?? null) !== $environment || parse_url($env['APP_URL'] ?? '', PHP_URL_HOST) !== $host
        || !in_array(strtolower($env['APP_DEBUG'] ?? ''), ['false', '0', '(false)'], true) || !empty($env['DB_URL'])) {
        throw new RuntimeException('Environment identity rejected.');
    }
    if ($environment === 'staging' && ($env['MAIL_MAILER'] ?? '') !== 'array') {
        throw new RuntimeException('Staging mail isolation rejected.');
    }
    $app = require $root.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $phase = 'database identity';
    $connection = Illuminate\Support\Facades\DB::connection();
    $identity = [config('database.default'), (string) $connection->getConfig('host'),
        (string) $connection->getConfig('port'), (string) $connection->getConfig('database'), (string) $connection->getConfig('username')];
    $expected = trim(file_get_contents($base.'/shared/database-identity.sha256'));
    if (!hash_equals($expected, hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES)))
        || $connection->selectOne('SELECT DATABASE() AS db')->db !== $identity[3]) {
        throw new RuntimeException('Database identity rejected.');
    }
    if ($mode === 'prepare') {
        foreach ([
            ['migrate', ['--force' => true]],
            ['db:seed', ['--class' => 'PermissionsSeeder', '--force' => true]],
            ['db:seed', ['--class' => 'SystemUnitsSeeder', '--force' => true]],
            ['db:seed', ['--class' => 'CashBoxTypeSeeder', '--force' => true]],
        ] as [$command, $arguments]) {
            $phase = $command;
            if (Illuminate\Support\Facades\Artisan::call($command, $arguments) !== 0) throw new RuntimeException('Preparation command failed.');
        }
        if ($environment === 'staging') {
            $phase = 'staging bootstrap protection';
            $owner = App\Models\User::withoutGlobalScopes()->where('username', 'system_owner')->first();
            if ($owner && Illuminate\Support\Facades\Hash::check('12345678', $owner->password)) {
                $password = $env['STAGING_BOOTSTRAP_PASSWORD'] ?? '';
                if (strlen($password) < 32) throw new RuntimeException('Private staging bootstrap password required.');
                $owner->forceFill(['password' => Illuminate\Support\Facades\Hash::make($password)])->saveQuietly();
            }
        }
        $phase = 'conditional legal seed';
        if (Illuminate\Support\Facades\DB::table('legal_documents')->count() === 0
            && Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => 'Modules\\Legal\\database\\seeders\\LegalDatabaseSeeder', '--force' => true]) !== 0) {
            throw new RuntimeException('Legal seed failed.');
        }
        foreach (['permission:cache-reset', 'config:cache', 'route:cache'] as $command) {
            $phase = $command;
            if (Illuminate\Support\Facades\Artisan::call($command) !== 0) throw new RuntimeException('Cache preparation failed.');
        }
    }
    ob_end_clean();
    echo "Private environment/database identity and release preparation verified.\n";
} catch (Throwable $error) {
    ob_end_clean();
    fwrite(STDERR, 'Release rejected during '.$phase.' ('.get_class($error).").\n");
    exit(1);
}
