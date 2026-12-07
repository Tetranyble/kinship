<?php

namespace Tetranyble\Kinship\Duties;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\PermissionNameResolver;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Permissions\CachedPermissionNameResolver;
use Tetranyble\Kinship\Permissions\PermissionGrantQuery;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Explicit domain-operation guard: ordinary entitlement checks remain unchanged. */
final class DutyGuard
{
    public function __construct(
        private readonly PermissionGrantQuery $query,
        private readonly AuthorizationContextResolver $contexts,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('kinship.segregation.enabled', false);
    }

    /** @param array<string, int|string|list<int|string>|null> $performedBy */
    public function allows(Model $actor, string $permission, ?Unit $scope = null, array $performedBy = []): bool
    {
        if (! self::enabled() || ! RoleHierarchy::enabled()) {
            throw new RuntimeException('Kinship duty authorization requires enabled organization and segregation support.');
        }
        $this->assertCompiledResolver();
        $rules = DutyRules::configured();
        $class = KinshipModels::user();
        if (! $actor instanceof $class || ! $actor->exists || $actor->getKey() === null) {
            return false;
        }
        $live = $actor->newQuery()->useWritePdo()->find($actor->getKey());
        if (! $live instanceof $class) {
            return false;
        }
        $context = $this->contexts->resolve($live);
        $workspace = $context->workspaceScope($this->workspaces);
        if ($workspace === null || $workspace !== $this->contexts->resolve($actor)->workspaceScope($this->workspaces)
            || ($scope !== null && (! $scope->exists || (string) $scope->getAttribute('workspace_id') !== $workspace
                || $scope->getConnection() !== $live->getConnection()))) {
            return false;
        }
        // Explicit duty checks use authoritative, full grants; an acting role cannot hide a conflict.
        $snapshot = $this->query->snapshot($live, $context);
        $id = $scope?->getKey();
        if (($scope !== null && $id === null) || ! $snapshot->fresh(now()->getTimestamp()) || ! $snapshot->has($permission, $id)
            || ! $rules->compatible($permission, array_fill_keys($snapshot->names($id), true))
            || ! $rules->distinct($permission, $live->getKey(), $performedBy)) {
            return false;
        }
        // A restricted acting-role session may not use the full entitlement set to bypass its restriction.
        if (! method_exists($actor, 'getActingRole') || ! method_exists($actor, 'hasPermissionAt') || ! method_exists($actor, 'hasPermission')) {
            return false;
        }
        if ($actor->getActingRole() !== null) {
            return $scope === null ? $actor->hasPermission($permission) : $actor->hasPermissionAt($permission, $scope);
        }

        return true;
    }

    /** @param array<string, int|string|list<int|string>|null> $performedBy */
    public function authorize(Model $actor, string $permission, ?Unit $scope = null, array $performedBy = []): void
    {
        if (! $this->allows($actor, $permission, $scope, $performedBy)) {
            throw new AuthorizationException('Kinship duty authorization denied.');
        }
    }

    private function assertCompiledResolver(): void
    {
        if (! app(PermissionNameResolver::class) instanceof CachedPermissionNameResolver) {
            throw new RuntimeException('Kinship segregation requires the built-in compiled permission resolver.');
        }
    }

    /** Called inside the managed mutation's transaction, so a conflict rolls back the change. */
    public function assertCompatible(Model $subject, AuthorizationContext $context): void
    {
        if (self::enabled()) {
            $this->assertCompiledResolver();
            $rules = DutyRules::configured();
            if ($rules->hasConflicts()) {
                $rules->assertCompatible($this->query->rows($subject, $context, potential: true), now()->getTimestamp());
            }
        }
    }
}
