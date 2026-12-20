<?php

declare(strict_types=1);

namespace Prolaxu\IntentQL\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use Prolaxu\IntentQL\IntentQLServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [IntentQLServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->connectionConfig());

        $app['config']->set('intentql.cache.enabled', false);
        $app['config']->set('intentql.providers.gemini.api_key', 'test-key');
    }

    /**
     * In-memory SQLite by default. Set INTENTQL_TEST_DRIVER to mysql or pgsql to run the
     * same suite against a real server.
     *
     * @return array<string, mixed>
     */
    private function connectionConfig(): array
    {
        $driver = getenv('INTENTQL_TEST_DRIVER') ?: 'sqlite';

        if ($driver === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
        }

        return [
            'driver' => $driver,
            'host' => getenv('INTENTQL_TEST_HOST') ?: '127.0.0.1',
            'port' => getenv('INTENTQL_TEST_PORT') ?: ($driver === 'pgsql' ? '5432' : '3306'),
            'database' => 'intentql',
            'username' => 'intentql',
            'password' => 'intentql',
            'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4',
            'prefix' => '',
            'strict' => true,
        ];
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/Migrations');
    }

    protected function resolveApplication(): Application
    {
        return parent::resolveApplication();
    }
}
