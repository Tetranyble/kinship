<?php

namespace Tetranyble\Kinship\Cache;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\PermissionCacheStore;
use Tetranyble\Kinship\Delegations\DelegationService;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class PermissionCacheInvalidator
{
    private int $batchDepth = 0;

    /** @var array<string, true> */
    private array $pending = [];

    public function __construct(
        private readonly PermissionCacheStore $cache,
        private readonly PermissionCacheKeys $keys,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public function invalidateDefinitions(): void
    {
        $this->rotate($this->keys->definitionsVersion());
    }

    public function invalidateScope(string $scope): void
    {
        $this->rotate($this->keys->scopeVersion($scope));
    }

    public function invalidateSubject(Model $subject, AuthorizationContext $context): void
    {
        $scope = $context->workspaceScope($this->workspaces);
        if ($scope !== null) {
            $this->invalidateSubjectScope($subject, $scope);
        }
    }

    public function invalidateSubjectScope(Model $subject, string $scope): void
    {
        $this->rotate($this->keys->subjectVersion($subject, $scope));
        if (DelegationService::enabled()) {
            // A grantor mutation can affect any recipient in this workspace.
            $this->invalidateScope($scope);
        }
    }

    public function invalidateSubjectIdentity(Model $subject): void
    {
        if ($subject->getKey() !== null) {
            $this->rotate($this->keys->subjectIdentityVersion($subject));
            if (DelegationService::enabled()) {
                // A deleted/moved issuer can affect recipients in an unknown workspace.
                $this->invalidateDefinitions();
            }
        }
    }

    public function batch(Closure $callback): mixed
    {
        $this->batchDepth++;

        try {
            return $callback();
        } finally {
            $this->batchDepth--;

            if ($this->batchDepth === 0) {
                $pending = array_keys($this->pending);
                $this->pending = [];

                foreach ($pending as $key) {
                    $this->rotateNow($key);
                }
            }
        }
    }

    private function rotate(string $key): void
    {
        if (! (bool) config('kinship.cache.enabled', true) || config('kinship.cache.consistency', 'strict') !== 'eventual') {
            return;
        }

        if ($this->batchDepth > 0) {
            $this->pending[$key] = true;

            return;
        }

        $this->rotateNow($key);
    }

    private function rotateNow(string $key): void
    {
        if (RoleHierarchy::enabled()) {
            // Clear request-local data even with request-consistent mode enabled.
            app(AuthorizationSnapshotResolver::class)->forget();
        }
        $this->cache->rotate($key);
        $class = KinshipModels::role();
        $connection = (new $class)->getConnection();
        if ($connection->transactionLevel() > 0) {
            // An outside reader could repopulate the pre-commit state after
            // the first rotation. Rotate again after the outermost commit.
            $connection->afterCommit(function () use ($key): void {
                if (RoleHierarchy::enabled()) {
                    app(AuthorizationSnapshotResolver::class)->forget();
                }
                $this->cache->rotate($key);
            });
        }
    }
}
