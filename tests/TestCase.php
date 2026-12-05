<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = \Tests\Support\ApplicationSandbox::create();
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        // SQLite lacks MySQL's CONCAT; emulate only this scalar function for portable feature tests.
        $app['db']->connection()->getPdo()->sqliteCreateFunction('CONCAT', static function (...$values) {
            return in_array(null, $values, true) ? null : implode('', $values);
        }, -1);

        return $app;
    }
}
