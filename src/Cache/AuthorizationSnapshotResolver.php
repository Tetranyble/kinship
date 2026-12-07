<?php

namespace Tetranyble\Kinship\Cache;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationSnapshotStore;
use Tetranyble\Kinship\Contracts\PermissionCacheStore;
use Tetranyble\Kinship\Permissions\PermissionGrantQuery;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Throwable;

/** Container-scoped memoization, never static or process-global (Octane safe). */
final class AuthorizationSnapshotResolver
{
    /** @var array<string, AuthorizationSnapshot> */
    private array $memo = [];

    public function __construct(
        private readonly PermissionGrantQuery $query,
        private readonly PermissionCacheStore $cache,
        private readonly PermissionCacheKeys $keys,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public function forget(): void
    {
        $this->memo = [];
    }

    public function resolve(Model $subject, AuthorizationContext $context): AuthorizationSnapshot
    {
        $scope = $context->workspaceScope($this->workspaces);
        $userClass = KinshipModels::user();
        // Never publish uncommitted grants or reuse committed grants inside a transaction.
        if ($scope === null || ! $subject instanceof $userClass || ! $subject->exists || $subject->getKey() === null
            || ! (bool) config('kinship.cache.enabled', true)
            || ! in_array(config('kinship.cache.consistency', 'strict'), ['eventual', 'revision'], true)
            || ! (bool) config('kinship.organization.snapshot_cache', false)
            || ! $this->cache instanceof AuthorizationSnapshotStore
            || $subject->getConnection()->transactionLevel() > 0) {
            return $this->live($subject, $context);
        }
        $ttl = config('kinship.cache.ttl', 3600);
        if (! is_int($ttl) || $ttl < 1) {
            throw new RuntimeException('Kinship cache.ttl must be a positive integer.');
        }
        $versionKeys = [$this->keys->definitionsVersion(), $this->keys->scopeVersion($scope), $this->keys->subjectVersion($subject, $scope), $this->keys->subjectIdentityVersion($subject)];
        $requestStable = ! DatabaseRevision::enabled() && (bool) config('kinship.organization.request_snapshot', false);
        $localKey = 'local:'.$this->keys->snapshot($subject, $context, []);
        $now = now()->getTimestamp();
        if ($requestStable && isset($this->memo[$localKey]) && $this->memo[$localKey]->fresh($now)) {
            return $this->memo[$localKey];
        }
        // Default: recheck shared generations on each decision (one batch cache read).
        // This costs a cache round trip but detects cross-request invalidations sooner.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $versions = $this->versionsFor($subject, $context, $versionKeys);
                $key = $this->keys->snapshot($subject, $context, $versions);
                $snapshot = $this->memo[$key] ?? $this->cache->snapshot($key);
                if ($snapshot !== null && $snapshot->fresh(now()->getTimestamp()) && $this->versionsFor($subject, $context, $versionKeys) === $versions) {
                    $this->remember($key, $localKey, $snapshot, $requestStable);

                    return $snapshot;
                }
            } catch (Throwable) {
                $this->forget();

                return $this->live($subject, $context);
            }
            $snapshot = $this->query->snapshot($subject, $context);
            $now = now()->getTimestamp();
            // A clock boundary may have passed during a slow query. Do not serve that snapshot.
            if (! $snapshot->fresh($now)) {
                continue;
            }
            // Cap BOTH persistent and request-local lifetime at the normal TTL.
            $end = min($snapshot->validUntil ?? PHP_INT_MAX, $snapshot->compiledAt + $ttl);
            if ($end <= $now) {
                continue;
            }
            $snapshot = new AuthorizationSnapshot($snapshot->permissions, $snapshot->scopes, $snapshot->units, $snapshot->compiledAt, $end, $snapshot->denied, $snapshot->deniedScopes);
            try {
                if ($this->versionsFor($subject, $context, $versionKeys) !== $versions) {
                    continue;
                }
                $now = now()->getTimestamp();
                if (! $snapshot->fresh($now)) {
                    continue;
                }
                $this->cache->putSnapshot($key, $snapshot, $end - $now);
                if (! $snapshot->fresh(now()->getTimestamp())) {
                    continue;
                }
                $this->remember($key, $localKey, $snapshot, $requestStable);
            } catch (Throwable) {
                // SQL result remains authoritative for this decision. Do not memoize a failed write.
                $this->forget();
            }
            if ($snapshot->fresh(now()->getTimestamp())) {
                return $snapshot;
            }
        }

        return $this->live($subject, $context);
    }

    private function live(Model $subject, AuthorizationContext $context): AuthorizationSnapshot
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $snapshot = $this->query->snapshot($subject, $context);
            if ($snapshot->fresh(now()->getTimestamp())) {
                return $snapshot;
            }
        }

        // An unusually slow build spanning repeated time transitions fails closed.
        if (config('kinship.organization.position_authorization', false)) {
            throw new RuntimeException('Kinship could not compile a fresh restricted authorization snapshot.');
        }

        return new AuthorizationSnapshot([], [], [], now()->getTimestamp(), null);
    }

    private function remember(string $key, string $localKey, AuthorizationSnapshot $snapshot, bool $requestStable): void
    {
        // Bound memory in jobs that authorize many subjects.
        if (count($this->memo) >= 64) {
            $this->forget();
        }
        $this->memo[$key] = $snapshot;
        if ($requestStable) {
            $this->memo[$localKey] = $snapshot;
        }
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
