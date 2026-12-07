<?php

namespace Tetranyble\Kinship\Contracts;

use Tetranyble\Kinship\Cache\AuthorizationSnapshot;

/** Optional extension: legacy custom cache stores remain supported via live resolution. */
interface AuthorizationSnapshotStore extends PermissionCacheStore
{
    public function snapshot(string $key): ?AuthorizationSnapshot;

    public function putSnapshot(string $key, AuthorizationSnapshot $snapshot, int $seconds): void;
}
