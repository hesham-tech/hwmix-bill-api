<?php

namespace Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;

/** Opt-in loopback-only MySQL fixture. Never loads .env, application providers or remote services. */
final class ImportProcessHarness
{
    public Application $app;
    public Capsule $db;

    public function __construct(string $directory, string $database, int $port)
    {
        if (!preg_match('/^hwnix_import_test_[a-f0-9]{16}$/D', $database) || $port < 1024 || $port > 65535
            || !str_starts_with(realpath($directory) ?: '', realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'hwnix-import-process-')) {
            throw new \RuntimeException('Invalid isolated fixture');
        }
        $this->app = new Application($directory);
        $this->app->instance('config', new Repository(['filesystems' => ['disks' => [
            'local' => ['driver' => 'local', 'root' => $directory.'/private', 'throw' => true],
            'public' => ['driver' => 'local', 'root' => $directory.'/public', 'throw' => true],
        ]]]));
        Facade::clearResolvedInstances(); Facade::setFacadeApplication($this->app);
        $this->db = new Capsule($this->app);
        $this->db->addConnection(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port,
            'database' => $database, 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'strict' => true]);
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->app->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        $this->app->instance('filesystem', new FilesystemManager($this->app));
    }
}
