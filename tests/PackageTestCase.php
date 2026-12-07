<?php

namespace Tetranyble\Kinship\Tests;

use Orchestra\Testbench\TestCase;
use Tetranyble\Kinship\KinshipServiceProvider;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\Fixtures\Workspace;

abstract class PackageTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [KinshipServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('kinship.models.user', User::class);
        $app['config']->set('kinship.models.workspace', Workspace::class);
        $app['config']->set('session.driver', 'array');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('kinship.cache.consistency', 'eventual'); // Existing cache behavior tests; strict tests override.
    }

    protected function defineDatabaseMigrations(): void
    {
        // The explicit migration trait owns the complete lifecycle. Testbench's
        // fixture loader would register a second, partial rollback callback.
        if (in_array(MigratesPackageDatabase::class, class_uses_recursive(static::class), true)) {
            return;
        }

        $this->loadMigrationsFrom(__DIR__.'/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
