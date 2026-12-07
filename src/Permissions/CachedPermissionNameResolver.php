<?php

namespace Tetranyble\Kinship\Permissions;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Cache\AuthorizationSnapshotResolver;
use Tetranyble\Kinship\Cache\DatabaseRevision;
use Tetranyble\Kinship\Cache\PermissionCacheKeys;
use Tetranyble\Kinship\Contracts\PermissionCacheStore;
use Tetranyble\Kinship\Contracts\PermissionNameResolver;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Throwable;

final class CachedPermissionNameResolver implements PermissionNameResolver
{
    public function __construct(
        private readonly PermissionGrantQuery $query,
        private readonly PermissionCacheStore $cache,
        private readonly PermissionCacheKeys $keys,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public function resolve(Model $subject, AuthorizationContext $context): array
    {
        $scope = $context->workspaceScope($this->workspaces);
        if ($scope === null) {
            return [];
        }

        if (RoleHierarchy::enabled()) {
            return app(AuthorizationSnapshotResolver::class)->resolve($subject, $context)->names();
        }
        if (! (bool) config('kinship.cache.enabled', true)
            || ! in_array(config('kinship.cache.consistency', 'strict'), ['eventual', 'revision'], true)
            || $subject->getConnection()->transactionLevel() > 0
            || (new (KinshipModels::role()))->getConnection()->transactionLevel() > 0) {
            return $this->query->names($subject, $context);
        }

        $ttl = config('kinship.cache.ttl', 3600);
        if (! is_int($ttl) || $ttl < 1) {
            throw new RuntimeException('Kinship cache.ttl must be a positive integer number of seconds.');
        }

        $versionKeys = [
            $this->keys->definitionsVersion(),
            $this->keys->scopeVersion($scope),
            $this->keys->subjectVersion($subject, $scope),
            $this->keys->subjectIdentityVersion($subject),
        ];

        try {
            $versions = $this->versionsFor($subject, $context, $versionKeys);
            $cacheKey = $this->keys->permissions($subject, $context, $versions);
            $permissions = $this->cache->permissions($cacheKey);
            if ($permissions !== null && $this->versionsFor($subject, $context, $versionKeys) === $versions) {
                return $permissions;
            }
        } catch (Throwable) {
            return $this->query->names($subject, $context);
        }

        $permissions = $this->query->names($subject, $context);

        try {
            if ($this->versionsFor($subject, $context, $versionKeys) !== $versions) {
                return $this->query->names($subject, $context);
            }
            $this->cache->putPermissions($cacheKey, $permissions, $ttl);
        } catch (Throwable) {
            // Authorization remains database-backed when the cache is unavailable.
        }

        return $permissions;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    private function versionsFor(Model $subject, AuthorizationContext $context, array $keys): array
    {
        if (DatabaseRevision::enabled()) {
            return app(DatabaseRevision::class)->versions($subject, $context, $this->workspaces);
        }

        return $this->cache->versions($keys);
    }
}
