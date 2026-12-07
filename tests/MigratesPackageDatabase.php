<?php

namespace Tetranyble\Kinship\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use RuntimeException;
use Tetranyble\Kinship\Audit\ActivityOutbox;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Cache\DatabaseRevision;

/** Testbench's host fixture paths must be explicit for migrate:fresh, including on Laravel 13. */
trait MigratesPackageDatabase
{
    use DatabaseMigrations;

    protected function packageMigrationOptions(): array
    {
        $root = dirname(__DIR__);
        $paths = [__DIR__.'/migrations', $root.'/database/migrations'];
        if (config('kinship.organization.enabled', false)) {
            $paths[] = $root.'/database/organization-migrations';
        }
        if (AuditLog::persistenceEnabled()) {
            $paths[] = $root.'/database/audit-migrations';
        }
        if (ActivityOutbox::enabled()) {
            $paths[] = $root.'/database/outbox-migrations';
        }
        if (DatabaseRevision::enabled()) {
            $paths[] = $root.'/database/cache-migrations';
        }

        return ['--database' => 'testing', '--path' => $paths, '--realpath' => true, '--force' => true];
    }

    public function runDatabaseMigrations(): void
    {
        $options = $this->packageMigrationOptions();
        $connection = $this->app['db']->connection('testing');
        $database = $connection->getDatabaseName();
        if ($database !== ':memory:' && (getenv('KINSHIP_TEST_ALLOW_DESTRUCTIVE') !== '1' || ! preg_match('/^kinship_test_[a-zA-Z0-9_]+$/D', $database))) {
            throw new RuntimeException('Refusing to migrate a non-disposable test database.');
        }
        RefreshDatabaseState::$migrated = false;
        $this->artisan('migrate:fresh', $options)->assertExitCode(0);
        $this->app[Kernel::class]->setArtisan(null);
        if (! $connection->getSchemaBuilder()->hasTable('users')) {
            throw new RuntimeException('Kinship test fixture users migration did not run.');
        }
        $this->beforeApplicationDestroyed(function () use ($options): void {
            try {
                $this->artisan('migrate:rollback', $options)->assertExitCode(0);
            } finally {
                RefreshDatabaseState::$migrated = false;
            }
        });
    }
}
