<?php

namespace Tetranyble\Kinship\Scopes;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\ScopedRoleAssigned;
use Tetranyble\Kinship\Events\ScopedRoleRevoked;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Unit-scoped grants are never exposed to the workspace-wide resolver. */
final class ScopedRoleAssignments
{
    public function __construct(
        private readonly WorkspaceConfiguration $workspaces,
        private readonly RoleHierarchy $hierarchy,
    ) {}

    public function assign(Model $user, AuthorizationContext $context, int|string $roleId, Unit $unit, ?DateTimeInterface $startsAt, ?DateTimeInterface $expiresAt, bool $includeDescendants, ?Model $actor = null): void
    {
        $workspace = $this->workspace($context, $unit);
        if ($workspace === null) {
            throw new RuntimeException('Kinship requires an existing scope in the current workspace.');
        }
        $this->assertSubject($user);
        $role = $this->roleModel();
        $start = $this->utc($startsAt);
        $end = $this->utc($expiresAt);
        if ($end !== null && $end <= ($start ?? $this->utc(now()))) {
            throw new RuntimeException('Kinship scoped role expiry must follow its effective start.');
        }
        $connection = $role->getConnection();
        $connection->transaction(function () use ($connection, $roleId, $workspace, $user, $unit, $start, $end, $includeDescendants, $context, $actor): void {
            if (DutyGuard::enabled()) {
                $live = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
                if ($live === null || app(AuthorizationContextResolver::class)->resolve($live)->workspaceScope($this->workspaces) !== $workspace) {
                    throw new RuntimeException('Kinship scoped assignment requires a live subject in the current workspace.');
                }
            }
            if (! app(RoleRepository::class)->query()->where($this->workspaces->roleForeignKey(), $workspace)->whereKey($roleId)->lockForUpdate()->first()) {
                throw new RuntimeException('Kinship scoped assignment requires an active role in the current workspace.');
            }
            $identity = $this->identity($user, $workspace, $roleId, $unit);
            $before = $connection->table($this->table())->where($identity)->lockForUpdate()->first();
            // One assignment per user/role/unit. Reassigning replaces the effective window.
            $connection->table($this->table())->upsert([
                $identity + [
                    'include_descendants' => $includeDescendants,
                    'starts_at' => $start,
                    'expires_at' => $end,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ], array_keys($identity), ['include_descendants', 'starts_at', 'expires_at', 'updated_at']);
            if (DutyGuard::enabled()) {
                app(DutyGuard::class)->assertCompatible($user, $context);
            }
            $after = ['include_descendants' => $includeDescendants, 'starts_at' => $start, 'expires_at' => $end];
            $previous = $before === null ? [] : ['include_descendants' => (bool) $before->include_descendants, 'starts_at' => $before->starts_at, 'expires_at' => $before->expires_at];
            app(PermissionCacheInvalidator::class)->invalidateSubjectScope($user, $workspace);
            if ($before === null || $previous !== $after) {
                if (AuditLog::enabled()) {
                    app(AuditLog::class)->record($user, $workspace, 'role.scoped.assigned', $actor,
                        changes: ['before' => $previous, 'after' => $after], meta: ['role_id' => (string) $roleId], unitId: $unit->getKey());
                }
                DispatchAfterCommit::event($connection, new ScopedRoleAssigned($user->getKey(), $roleId, $unit->getKey(), $workspace,
                    $includeDescendants, $start, $end, $actor?->getKey(), $actor?->getMorphClass()));
            }
        });
    }

    public function revoke(Model $user, AuthorizationContext $context, int|string $roleId, Unit $unit, ?Model $actor = null): void
    {
        $workspace = $this->workspace($context, $unit);
        if ($workspace === null) {
            throw new RuntimeException('Kinship requires an existing scope in the current workspace.');
        }
        $this->assertSubject($user);
        $connection = $this->roleModel()->getConnection();
        $connection->transaction(function () use ($connection, $user, $workspace, $roleId, $unit, $actor): void {
            $query = $connection->table($this->table())->where($this->identity($user, $workspace, $roleId, $unit));
            $before = (clone $query)->lockForUpdate()->first();
            if ($before !== null && $query->delete() > 0) {
                app(PermissionCacheInvalidator::class)->invalidateSubjectScope($user, $workspace);
                if (AuditLog::enabled()) {
                    app(AuditLog::class)->record($user, $workspace, 'role.scoped.revoked', $actor,
                        changes: ['before' => ['include_descendants' => (bool) $before->include_descendants, 'starts_at' => $before->starts_at, 'expires_at' => $before->expires_at], 'after' => []],
                        meta: ['role_id' => (string) $roleId], unitId: $unit->getKey());
                }
                DispatchAfterCommit::event($connection, new ScopedRoleRevoked($user->getKey(), $roleId, $unit->getKey(), $workspace,
                    (bool) $before->include_descendants, $before->starts_at, $before->expires_at, $actor?->getKey(), $actor?->getMorphClass()));
            }
        });
    }

    /** Resolve a live unit, rather than trusting a caller's stale or unsaved model. */
    public function workspace(AuthorizationContext $context, Unit $unit): ?string
    {
        if (! RoleHierarchy::enabled() || ! $unit->exists || $unit->getKey() === null) {
            return null;
        }
        $workspace = $context->workspaceScope($this->workspaces);
        if ($workspace === null || (string) $unit->getAttribute('workspace_id') !== $workspace) {
            return null;
        }
        if ($unit->getConnection() !== $this->roleModel()->getConnection()) {
            throw new RuntimeException('Kinship units and roles must share a database connection.');
        }

        return app(UnitRepository::class)->query()->where('workspace_id', $workspace)->whereKey($unit->getKey())->exists() ? $workspace : null;
    }

    /** @return Collection<int, string> */
    public function names(Model $user, string $workspace, Unit $unit): Collection
    {
        $role = $this->roleModel();
        $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
        $now = $this->utc(now());
        $userClass = KinshipModels::user();
        if (! $user->exists || $user->getKey() === null || ! $user instanceof $userClass
            || ! $userClass::query()->whereKey($user->getKey())->exists()) {
            return collect();
        }
        $grants = $role->getConnection()->table($this->table().' as assignment')
            ->join($role->getTable().' as scoped_role', 'scoped_role.'.$role->getKeyName(), '=', 'assignment.'.$roleKey)
            ->where('assignment.workspace_id', $workspace)
            ->where('assignment.'.config('kinship.columns.user_foreign_key', 'user_id'), $user->getKey())
            ->where('scoped_role.'.$this->workspaces->roleForeignKey(), $workspace)
            ->whereNull('scoped_role.deleted_at')
            ->where(fn ($q) => $q->whereNull('assignment.starts_at')->orWhere('assignment.starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('assignment.expires_at')->orWhere('assignment.expires_at', '>', $now))
            ->where(fn ($q) => $q->where('assignment.unit_id', $unit->getKey())->orWhere('assignment.include_descendants', true))
            ->get(['assignment.unit_id', 'assignment.include_descendants', 'assignment.'.$roleKey.' as role_id']);
        if ($grants->isEmpty()) {
            return collect();
        }
        $ancestors = [];
        if ($grants->contains(fn ($grant): bool => (bool) $grant->include_descendants && (string) $grant->unit_id !== (string) $unit->getKey())) {
            // One bulk lookup, no query per hierarchy level. A cycle fails closed.
            $parents = app(UnitRepository::class)->query()->where('workspace_id', $workspace)->pluck('parent_id', 'id')->all();
            $id = $unit->getKey();
            $seen = [(string) $id => true];
            while (($id = $parents[$id] ?? null) !== null) {
                if (isset($seen[(string) $id]) || ! array_key_exists($id, $parents)) {
                    throw new RuntimeException('Kinship rejected an invalid unit hierarchy during authorization.');
                }
                $seen[(string) $id] = true;
                $ancestors[(string) $id] = true;
            }
        }
        $roots = $grants->filter(fn ($grant): bool => (string) $grant->unit_id === (string) $unit->getKey()
            || ((bool) $grant->include_descendants && isset($ancestors[(string) $grant->unit_id])))
            ->pluck('role_id')->unique()->values()->all();
        if ($roots === []) {
            return collect();
        }

        return $this->hierarchy->permissionQuery($this->hierarchy->expand($roots, $workspace), $workspace)
            ->distinct()->pluck('name');
    }

    private function assertSubject(Model $user): void
    {
        $class = KinshipModels::user();
        if (! $user->exists || $user->getKey() === null || ! $user instanceof $class
            || ! $class::query()->whereKey($user->getKey())->exists()) {
            throw new RuntimeException('Kinship scoped assignment requires a persisted configured user.');
        }
    }

    /** @return array<string, mixed> */
    private function identity(Model $user, string $workspace, int|string $roleId, Unit $unit): array
    {
        return [
            'workspace_id' => $workspace,
            (string) config('kinship.columns.user_foreign_key', 'user_id') => $user->getKey(),
            'unit_id' => $unit->getKey(),
            (string) config('kinship.columns.role_foreign_key', 'role_id') => $roleId,
        ];
    }

    private function utc(?DateTimeInterface $time): ?string
    {
        return $time === null ? null : DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function roleModel(): Role
    {
        $class = KinshipModels::role();

        return new $class;
    }

    private function table(): string
    {
        return (string) config('kinship.tables.role_assignments', 'role_assignments');
    }
}
