<?php

namespace Tetranyble\Kinship\Tests;

use RuntimeException;

/** Opt-in only for the focused hardening suite. Never point at a retained database. */
trait UsesHardeningDatabase
{
    protected function configureHardeningDatabase($app): void
    {
        $driver = getenv('KINSHIP_TEST_DB_DRIVER') ?: 'sqlite';
        if ($driver !== 'sqlite') {
            $database = getenv('KINSHIP_TEST_DB_DATABASE') ?: '';
            if (! in_array($driver, ['mysql', 'pgsql'], true) || getenv('KINSHIP_TEST_ALLOW_DESTRUCTIVE') !== '1'
                || ! preg_match('/^kinship_test_[a-zA-Z0-9_]+$/D', $database)) {
                throw new RuntimeException('Use a disposable kinship_test_* database and KINSHIP_TEST_ALLOW_DESTRUCTIVE=1.');
            }
            $app['config']->set('database.connections.testing', [
                'driver' => $driver,
                'host' => getenv('KINSHIP_TEST_DB_HOST') ?: '127.0.0.1',
                'port' => getenv('KINSHIP_TEST_DB_PORT') ?: ($driver === 'mysql' ? '3306' : '5432'),
                'database' => $database,
                'username' => getenv('KINSHIP_TEST_DB_USERNAME') ?: 'root',
                'password' => getenv('KINSHIP_TEST_DB_PASSWORD') ?: '',
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'strict' => true,
                'timezone' => $driver === 'mysql' ? '+00:00' : 'UTC',
                'search_path' => 'public',
            ]);
        }
        if (getenv('KINSHIP_TEST_CACHE_STORE') === 'redis') {
            if (getenv('KINSHIP_TEST_ALLOW_DESTRUCTIVE') !== '1') {
                throw new RuntimeException('Redis testing requires explicit disposable infrastructure approval.');
            }
            $app['config']->set('cache.default', 'redis');
            $app['config']->set('kinship.cache.store', 'redis');
            $app['config']->set('database.redis.default.host', getenv('KINSHIP_TEST_REDIS_HOST') ?: '127.0.0.1');
            $app['config']->set('database.redis.default.port', getenv('KINSHIP_TEST_REDIS_PORT') ?: '6379');
            $app['config']->set('database.redis.cache.host', getenv('KINSHIP_TEST_REDIS_HOST') ?: '127.0.0.1');
            $app['config']->set('database.redis.cache.port', getenv('KINSHIP_TEST_REDIS_PORT') ?: '6379');
            $app['config']->set('kinship.cache.prefix', 'kinship:hardening:'.bin2hex(random_bytes(8)));
        }
    }
}
