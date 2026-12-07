<?php

namespace Tetranyble\Kinship\Roles;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Cache\DatabaseRevision;
use Tetranyble\Kinship\Cache\PermissionCacheKeys;
use Tetranyble\Kinship\Contracts\EffectiveRoleResolver;
use Tetranyble\Kinship\Contracts\PermissionCacheStore;
use Tetranyble\Kinship\Contracts\RoleCacheStore;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Throwable;

final class CachedEffectiveRoleResolver implements EffectiveRoleResolver
{
    public function __construct(
        private readonly RoleGrantQuery $query,
        private readonly PermissionCacheStore $versions,
        private readonly RoleCacheStore $cache,
        private readonly PermissionCacheKeys $keys,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public function resolve(Model $subject, AuthorizationContext $context): array
    {
        $scope = $context->workspaceScope($this->workspaces);
        if ($scope === null) {
            return [];
        }

        // Organization-aware grants are evaluated live until a transaction-safe graph cache is available.
        if (RoleHierarchy::enabled() || ! (bool) config('kinship.cache.enabled', true)
            || ! in_array(config('kinship.cache.consistency', 'strict'), ['eventual', 'revision'], true)
            || $subject->getConnection()->transactionLevel() > 0
            || (new (KinshipModels::role()))->getConnection()->transactionLevel() > 0) {
            return $this->query->tokens($subject, $context);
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
            $cacheKey = $this->keys->roles($subject, $context, $versions);
            $roles = $this->cache->roles($cacheKey);
            if ($roles !== null && $this->versionsFor($subject, $context, $versionKeys) === $versions) {
                return $roles;
            }
        } catch (Throwable) {
            return $this->query->tokens($subject, $context);
        }

        $roles = $this->query->tokens($subject, $context);

        try {
            if ($this->versionsFor($subject, $context, $versionKeys) !== $versions) {
                return $this->query->tokens($subject, $context);
            }
            $this->cache->putRoles($cacheKey, $roles, $ttl);
        } catch (Throwable) {
            // Role authorization remains database-backed when the cache is unavailable.
        }

        return $roles;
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

        return $this->versions->versions($keys);
    }
}
