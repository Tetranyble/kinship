<?php

namespace Tetranyble\Kinship\Administration;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Support\ManagementPermissions;

/** All new managed mutations acquire the same catalog row before reading authority. */
final class ManagementLock
{
    public static function acquire(Connection $connection): void
    {
        $query = app(PermissionRepository::class)->query();
        if ($connection->transactionLevel() < 1 || $query->getModel()->getConnection() !== $connection
            || $query->where('name', ManagementPermissions::name('roles.create'))->lockForUpdate()->first() === null) {
            throw new AuthorizationException('Kinship management requires a seeded catalog and a shared transaction.');
        }
    }
}
