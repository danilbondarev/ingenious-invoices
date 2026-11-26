<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * RefreshDatabase drops every table. Refuse unless the default connection, as actually
     * resolved (after DB_URL and any cached config), is in-memory SQLite.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app->make('db')->connection();

        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            self::fail(sprintf(
                'Refusing to refresh database "%s" (%s): tests must run on in-memory SQLite. '
                .'Run "php artisan config:clear" and check the DB_* variables.',
                $connection->getDatabaseName(),
                $connection->getDriverName(),
            ));
        }
    }
}
