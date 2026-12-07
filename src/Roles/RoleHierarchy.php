<?php

namespace Tetranyble\Kinship\Roles;

use Illuminate\Database\Query\Builder;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\RoleInheritanceAdded;
use Tetranyble\Kinship\Events\RoleInheritanceRemoved;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** The directed graph of role definitions, independent of assignment scope. */
final class RoleHierarchy
{
    public function __construct(private readonly WorkspaceConfiguration $workspaces) {}

    public static function enabled(): bool
    {
        return (bool) config('kinship.organization.enabled', false);
    }

    /**
     * @param  list<int|string>  $roots
     * @return list<int|string>
     */
    public function expand(array $roots, string $workspace): array
    {
        if ($roots === [] || ! self::enabled()) {
            return $roots;
        }

        return $this->reachable($roots, $this->edges($workspace));
    }

    /**
     * @param  list<int|string>  $roots
     * @param  array<int|string, list<int|string>>  $edges
     * @return list<int|string>
     */
    private function reachable(array $roots, array $edges): array
    {
        $seen = [];
        $active = [];
        $pending = array_map(fn ($id): array => [$id, false], $roots);
        while ($pending !== []) {
            [$id, $leaving] = array_pop($pending);
            $key = (string) $id;
            if ($leaving) {
                unset($active[$key]);
                $seen[$key] = $id;

                continue;
            }
            if (isset($active[$key])) {
                throw new RuntimeException('Kinship detected circular role inheritance during authorization.');
            }
            if (isset($seen[$key])) {
                continue;
            }
            $active[$key] = true;
            $pending[] = [$id, true];
            foreach ($edges[$key] ?? [] as $child) {
                $pending[] = [$child, false];
            }
        }

        return array_values($seen);
    }

    /** @return array<int|string, list<int|string>> */
    private function edges(string $workspace, bool $includeDeleted = false): array
    {
        $role = $this->roleModel();
        $pk = $role->getKeyName();
        $table = $role->getTable();
        $key = $this->workspaces->roleForeignKey();
        $query = $role->getConnection()->table($this->table().' as edge')
            ->join($table.' as parent_role', 'parent_role.'.$pk, '=', 'edge.role_id')
            ->join($table.' as child_role', 'child_role.'.$pk, '=', 'edge.inherited_role_id')
            ->where('edge.workspace_id', $workspace)
            ->where('parent_role.'.$key, $workspace)
            ->where('child_role.'.$key, $workspace);
        if (! $includeDeleted) {
            $query->whereNull('parent_role.deleted_at')->whereNull('child_role.deleted_at');
        } else {
            // Current locking read for graph edits, including nested transactions.
            $query->lockForUpdate();
        }
        $edges = [];
        foreach ($query->useWritePdo()->get(['edge.role_id', 'edge.inherited_role_id']) as $edge) {
            $edges[$edge->role_id][] = $edge->inherited_role_id;
        }

        return $edges;
    }

    public function add(Role $role, Role $inherited): void
    {
        $this->mutate($role, $inherited, true);
    }

    public function remove(Role $role, Role $inherited): void
    {
        $this->mutate($role, $inherited, false);
    }

    private function mutate(Role $role, Role $inherited, bool $add): void
    {
        if (! self::enabled()) {
            throw new RuntimeException('Kinship role inheritance requires organization support.');
        }
        $key = $this->workspaces->roleForeignKey();
        $workspace = $role->getAttribute($key);
        $id = $role->getKey();
        $childId = $inherited->getKey();
        if (! $role->exists || ! $inherited->exists || $id === null || $childId === null
            || ! is_scalar($workspace) || (string) $workspace !== (string) $inherited->getAttribute($key)
            || (string) $id === (string) $childId) {
            throw new RuntimeException('Kinship rejected invalid, self-referencing or cross-workspace role inheritance.');
        }
        $workspace = (string) $workspace;
        $model = $this->roleModel();
        $connection = $model->getConnection();
        $connection->transaction(function () use ($model, $connection, $key, $workspace, $id, $childId, $add, $role): void {
            // Lock the workspace's role definitions in deterministic order, serializing graph edits.
            $locked = app(RoleRepository::class)->query()->withTrashed()->where($key, $workspace)
                ->orderBy($model->getKeyName())->lockForUpdate()->get();
            $live = $locked->filter(fn (Role $candidate): bool => ! $candidate->trashed())
                ->map(fn (Role $candidate): string => (string) $candidate->getKey())->all();
            if (! in_array((string) $id, $live, true) || ! in_array((string) $childId, $live, true)) {
                throw new RuntimeException('Kinship inheritance requires two existing, active roles in the same workspace.');
            }
            $attributes = ['workspace_id' => $workspace, 'role_id' => $id, 'inherited_role_id' => $childId];
            if ($add) {
                // Include soft-deleted edges so restoring a role cannot introduce a cycle.
                $reachable = $this->reachable([$childId], $this->edges($workspace, true));
                if (in_array((string) $id, array_map('strval', $reachable), true)) {
                    throw new RuntimeException('Kinship rejected circular role inheritance.');
                }
                if ($connection->table($this->table())->where($attributes)->lockForUpdate()->first() === null) {
                    $connection->table($this->table())->insert($attributes + ['created_at' => now(), 'updated_at' => now()]);
                    app(PermissionCacheInvalidator::class)->invalidateScope($workspace);
                    if (AuditLog::enabled()) {
                        app(AuditLog::class)->record($role, $workspace, 'role.inheritance.added', meta: ['inherited_role_id' => (string) $childId]);
                    }
                    DispatchAfterCommit::event($connection, new RoleInheritanceAdded($id, $childId, $workspace));
                }
            } else {
                if ($connection->table($this->table())->where($attributes)->delete() > 0) {
                    app(PermissionCacheInvalidator::class)->invalidateScope($workspace);
                    if (AuditLog::enabled()) {
                        app(AuditLog::class)->record($role, $workspace, 'role.inheritance.removed', meta: ['inherited_role_id' => (string) $childId]);
                    }
                    DispatchAfterCommit::event($connection, new RoleInheritanceRemoved($id, $childId, $workspace));
                }
            }
        });
    }

    /** @param list<int|string> $ids */
    public function permissionQuery(array $ids, string $workspace): Builder
    {
        $role = $this->roleModel();
        $permissionClass = KinshipModels::permission();
        $permission = new $permissionClass;
        if ($role->getConnection() !== $permission->getConnection()) {
            throw new RuntimeException('Kinship role and permission models must share a connection.');
        }
        $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
        $permissionKey = (string) config('kinship.columns.permission_foreign_key', 'permission_id');
        $pivot = (string) config('kinship.tables.permission_role', 'permission_role');

        return $role->getConnection()->table($pivot.' as inherited_pr')
            ->join($role->getTable().' as inherited_r', 'inherited_r.'.$role->getKeyName(), '=', 'inherited_pr.'.$roleKey)
            ->join($permission->getTable().' as inherited_p', 'inherited_p.'.$permission->getKeyName(), '=', 'inherited_pr.'.$permissionKey)
            ->whereIn('inherited_r.'.$role->getKeyName(), $ids)
            ->where('inherited_r.'.$this->workspaces->roleForeignKey(), $workspace)
            ->whereNull('inherited_r.deleted_at')->whereNull('inherited_p.deleted_at')
            ->select('inherited_p.name as name');
    }

    private function roleModel(): Role
    {
        $class = KinshipModels::role();

        return new $class;
    }

    private function table(): string
    {
        return (string) config('kinship.tables.role_inheritance', 'role_inheritance');
    }
}
