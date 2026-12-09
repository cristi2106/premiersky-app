<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Safety net: RefreshDatabase drops every table before the tests run, so
     * stop right after the app boots (before any trait touches the database)
     * unless the tests are pointed at a database whose name ends in _testing.
     * Catches a cached config (php artisan config:cache) or a changed
     * phpunit.xml that would otherwise send the tests to the real data.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        $connection = $app['config']->get('database.default');
        $database = (string) $app['config']->get("database.connections.{$connection}.database");

        if (! str_ends_with($database, '_testing')) {
            throw new RuntimeException(
                "Refusing to run tests against database '{$database}' (connection '{$connection}'): "
                ."the test database's name must end in _testing. Check phpunit.xml, and run "
                .'php artisan config:clear if the config is cached.'
            );
        }

        return $app;
    }
}
