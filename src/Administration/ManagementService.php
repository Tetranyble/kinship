<?php

namespace Tetranyble\Kinship\Administration;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\ManagementPolicy;
use Tetranyble\Kinship\Contracts\PermissionNameResolver;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Duties\DutyRules;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\PermissionRestriction;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Permissions\CachedPermissionNameResolver;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Permissions\OrganizationGrantQuery;
use Tetranyble\Kinship\Permissions\PermissionGrantQuery;
use Tetranyble\Kinship\Positions\PermissionRestrictions;
use Tetranyble\Kinship\Repositories\Eloquents\GroupRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRestrictionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Actor-authorized workspace mutations; raw repositories remain trusted provisioning APIs. */
final class ManagementService
{
    use ManagesOrganization;

    public function __construct(
        private readonly WorkspaceConfiguration $workspaces,
        private readonly AuthorizationContextResolver $contexts,
        private readonly RoleRepository $roles,
        private readonly GroupRepository $groups,
        private readonly PermissionRepository $permissions,
        private readonly RoleHierarchy $hierarchy,
        private readonly DatabasePermissionGrantSource $baseGrants,
        private readonly OrganizationGrantQuery $organizationGrants,
        private readonly DutyGuard $duties,
    ) {}

    public function assignRole(Model $actor, Model $subject, Role $role): void
    {
        $this->userGrant($actor, $subject, $role, 'users.assign_role', 'assignRoles', true);
    }

    public function revokeRole(Model $actor, Model $subject, Role $role): void
    {
        $this->userGrant($actor, $subject, $role, 'users.revoke_role', 'removeRoles', false);
    }

    public function grantPermission(Model $actor, Model $subject, Permission $permission): void
    {
        $this->userGrant($actor, $subject, $permission, 'users.grant_permission', 'assignPermissions', true);
    }

    public function revokePermission(Model $actor, Model $subject, Permission $permission): void
    {
        $this->userGrant($actor, $subject, $permission, 'users.revoke_permission', 'removePermissions', false);
    }

    public function assignPositionRole(Model $actor, Position $position, Role $role, bool $includeDescendants = false): void
    {
        $this->positionRole($actor, $position, $role, true, $includeDescendants);
    }

    public function revokePositionRole(Model $actor, Position $position, Role $role): void
    {
        $this->positionRole($actor, $position, $role, false, false);
    }

    private function positionRole(Model $actor, Position $position, Role $role, bool $assign, bool $descendants): void
    {
        $action = $assign ? 'positions.assign_role' : 'positions.revoke_role';
        $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($position, $role, $assign, $descendants, $action): void {
            $target = app(PositionRepository::class)->forWorkspace($workspace)->whereKey($position->getKey())->lockForUpdate()->first();
            if ($target === null || ! $position->is($target) || $target->getConnection() !== $live->getConnection()) {
                $this->deny('Invalid position target.');
            }
            $definition = $this->liveDefinition('roles', $role, $workspace);
            $this->assertGrantable($this->names($definition, $workspace), $authority);
            if ($target->memberships()->where(config('kinship.columns.user_foreign_key', 'user_id'), $live->getKey())->where('status', 'active')->exists()) {
                $this->deny('Cannot change authority of your own position.');
            }
            $this->policy($live, $action, [$target, $definition], ['include_descendants' => $descendants]);
            if ($assign) {
                $target->assignRole($definition, $descendants);
            } else {
                $target->removeRoles($definition);
            }
            $this->record($target, $workspace, $action, $live, [$definition]);
        });
    }

    public function restrictPermission(Model $actor, Model $subject, Permission $permission, ?Unit $scope = null,
        ?\DateTimeInterface $startsAt = null, ?\DateTimeInterface $expiresAt = null, ?string $reason = null): PermissionRestriction
    {
        return $this->run($actor, 'permission_restrictions.create', function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($subject, $permission, $scope, $startsAt, $expiresAt, $reason) {
            $target = $this->targetUser($live, $subject, $workspace);
            $definition = $this->liveDefinition('permissions', $permission, $workspace);
            $this->assertGrantable($this->names($definition, $workspace), $authority);
            $this->policy($live, 'permission_restrictions.create', array_values(array_filter([$target, $definition, $scope])), ['starts_at' => $startsAt, 'expires_at' => $expiresAt, 'reason' => $reason]);

            return app(PermissionRestrictions::class)->restrict($target, (string) $definition->getAttribute('name'), $scope, $startsAt, $expiresAt, $reason, $live);
        });
    }

    public function liftPermissionRestriction(Model $actor, Model $subject, string $uuid): bool
    {
        return $this->run($actor, 'permission_restrictions.lift', function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($subject, $uuid): bool {
            $target = $this->targetUser($live, $subject, $workspace);
            $restriction = app(PermissionRestrictionRepository::class)->forWorkspace($workspace)
                ->where('uuid', $uuid)->where(PermissionRestriction::userColumn(), $target->getKey())->lockForUpdate()->first();
            if ($restriction === null || $restriction->uuid !== $uuid) {
                return false;
            }
            $definition = $this->permissions->query()->whereKey($restriction->getAttribute(PermissionRestriction::permissionColumn()))->firstOrFail();
            $this->assertGrantable($this->names($definition, $workspace), $authority);
            $this->policy($live, 'permission_restrictions.lift', [$target, $definition, $restriction]);

            return app(PermissionRestrictions::class)->lift($target, $uuid, $live);
        });
    }

    public function addGroupMember(Model $actor, Model $group, Model $subject): void
    {
        $this->membership($actor, $group, $subject, true);
    }

    public function removeGroupMember(Model $actor, Model $group, Model $subject): void
    {
        $this->membership($actor, $group, $subject, false);
    }

    public function grantRolePermission(Model $actor, Role $role, Permission $permission): void
    {
        $this->definitionGrant($actor, $role, $permission, 'roles.grant_permission', 'givePermissionTo');
    }

    public function revokeRolePermission(Model $actor, Role $role, Permission $permission): void
    {
        $this->definitionGrant($actor, $role, $permission, 'roles.revoke_permission', 'revokePermissionTo');
    }

    public function inheritRole(Model $actor, Role $role, Role $inherited): void
    {
        $this->definitionGrant($actor, $role, $inherited, 'roles.inherit', 'inherits');
    }

    public function removeRoleInheritance(Model $actor, Role $role, Role $inherited): void
    {
        $this->definitionGrant($actor, $role, $inherited, 'roles.remove_inheritance', 'stopsInheriting');
    }

    public function assignGroupRole(Model $actor, Model $group, Role $role): void
    {
        $this->definitionGrant($actor, $group, $role, 'groups.assign_role', 'assignRoles');
    }

    public function revokeGroupRole(Model $actor, Model $group, Role $role): void
    {
        $this->definitionGrant($actor, $group, $role, 'groups.revoke_role', 'removeRoles');
    }

    public function grantGroupPermission(Model $actor, Model $group, Permission $permission): void
    {
        $this->definitionGrant($actor, $group, $permission, 'groups.grant_permission', 'givePermissionTo');
    }

    public function revokeGroupPermission(Model $actor, Model $group, Permission $permission): void
    {
        $this->definitionGrant($actor, $group, $permission, 'groups.revoke_permission', 'revokePermissionTo');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createRole(Model $actor, array $attributes): Role
    {
        /** @var Role $role */
        $role = $this->createDefinition($actor, 'roles', $attributes);

        return $role;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createGroup(Model $actor, array $attributes): Model
    {
        return $this->createDefinition($actor, 'groups', $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPermission(Model $actor, array $attributes): Permission
    {
        /** @var Permission $permission */
        $permission = $this->createDefinition($actor, 'permissions', $attributes);

        return $permission;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateRole(Model $actor, Role $role, array $attributes): Role
    {
        /** @var Role $result */
        $result = $this->changeDefinition($actor, 'roles', $role, 'update', $attributes);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateGroup(Model $actor, Model $group, array $attributes): Model
    {
        return $this->changeDefinition($actor, 'groups', $group, 'update', $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updatePermission(Model $actor, Permission $permission, array $attributes): Permission
    {
        /** @var Permission $result */
        $result = $this->changeDefinition($actor, 'permissions', $permission, 'update', $attributes);

        return $result;
    }

    public function deleteRole(Model $actor, Role $role): void
    {
        $this->changeDefinition($actor, 'roles', $role, 'delete');
    }

    public function restoreRole(Model $actor, Role $role): void
    {
        $this->changeDefinition($actor, 'roles', $role, 'restore');
    }

    public function forceDeleteRole(Model $actor, Role $role): void
    {
        $this->changeDefinition($actor, 'roles', $role, 'force_delete');
    }

    public function deleteGroup(Model $actor, Model $group): void
    {
        $this->changeDefinition($actor, 'groups', $group, 'delete');
    }

    public function restoreGroup(Model $actor, Model $group): void
    {
        $this->changeDefinition($actor, 'groups', $group, 'restore');
    }

    public function forceDeleteGroup(Model $actor, Model $group): void
    {
        $this->changeDefinition($actor, 'groups', $group, 'force_delete');
    }

    public function deletePermission(Model $actor, Permission $permission): void
    {
        $this->changeDefinition($actor, 'permissions', $permission, 'delete');
    }

    public function restorePermission(Model $actor, Permission $permission): void
    {
        $this->changeDefinition($actor, 'permissions', $permission, 'restore');
    }

    public function forceDeletePermission(Model $actor, Permission $permission): void
    {
        $this->changeDefinition($actor, 'permissions', $permission, 'force_delete');
    }

    private function userGrant(Model $actor, Model $subject, Model $grant, string $action, string $method, bool $adding): void
    {
        $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($subject, $grant, $action, $method, $adding): void {
            $target = $this->targetUser($live, $subject, $workspace);
            $definition = $this->liveDefinition($grant instanceof Role ? 'roles' : 'permissions', $grant, $workspace);
            $this->assertGrantable($this->names($definition, $workspace), $authority);
            $this->policy($live, $action, [$target, $definition]);
            $this->invoke($target, $method, $definition);
            if ($adding) {
                $this->duties->assertCompatible($target, $this->contexts->resolve($target));
            }
            $this->record($target, $workspace, $action, $live, [$definition]);
        });
    }

    private function membership(Model $actor, Model $group, Model $subject, bool $adding): void
    {
        $action = $adding ? 'groups.add_member' : 'groups.remove_member';
        $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($group, $subject, $adding, $action): void {
            $target = $this->targetUser($live, $subject, $workspace);
            $definition = $this->liveDefinition('groups', $group, $workspace);
            $this->assertGrantable($this->names($definition, $workspace), $authority);
            $this->policy($live, $action, [$definition, $target]);
            // Use the subject's unscoped pivot mutation, not a scoped relation detach.
            $this->invoke($target, $adding ? 'assignGroups' : 'removeGroups', $definition);
            if ($adding) {
                $this->duties->assertCompatible($target, $this->contexts->resolve($target));
            }
            $this->record($definition, $workspace, $action, $live, [$target]);
        });
    }

    private function definitionGrant(Model $actor, Model $definition, Model $grant, string $action, string $method): void
    {
        $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($definition, $grant, $action, $method): void {
            $resource = str_starts_with($action, 'roles.') ? 'roles' : 'groups';
            $target = $this->liveDefinition($resource, $definition, $workspace);
            $other = $this->liveDefinition($grant instanceof Permission ? 'permissions' : 'roles', $grant, $workspace);
            $this->assertDetached($resource, $target);
            $this->assertGrantable([...$this->names($target, $workspace), ...$this->names($other, $workspace)], $authority);
            $this->policy($live, $action, [$target, $other]);
            $this->invoke($target, $method, $other);
            $this->record($target, $workspace, $action, $live, [$other]);
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createDefinition(Model $actor, string $resource, array $attributes): Model
    {
        $action = $resource.'.create';

        return $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($resource, $attributes, $action): Model {
            $this->assertCatalogScope($resource, $context);
            $attributes = $this->attributes($resource, $attributes, true);
            $this->policy($live, $action, [], $attributes);
            $column = $this->scopeColumn($resource);
            if ($column !== null) {
                $attributes[$column] = $workspace;
            }
            $model = $this->repository($resource)->create($attributes);
            if ($column !== null && (string) $model->getAttribute($column) !== $workspace) {
                $this->deny('Definition workspace was not persisted.');
            }
            $this->record($model, $workspace, $action, $live, [], ['after' => $attributes]);

            return $model;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeDefinition(Model $actor, string $resource, Model $model, string $operation, array $attributes = []): Model
    {
        $action = $resource.'.'.$operation;

        return $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($resource, $model, $operation, $attributes, $action): Model {
            $this->assertCatalogScope($resource, $context);
            $target = $this->liveDefinition($resource, $model, $workspace, in_array($operation, ['restore', 'force_delete'], true));
            $this->assertDetached($resource, $target);
            // A deleted permission may have no active entitlement. Unreferenced catalog entries
            // are managed by catalog authority, never by possession of the deleted capability.
            if ($resource === 'permissions') {
                $this->assertNotReserved([(string) $target->getAttribute('name')]);
            } else {
                $this->assertGrantable($this->names($target, $workspace, $operation === 'restore' || (method_exists($target, 'trashed') && $target->trashed())), $authority);
            }
            $attributes = $this->attributes($resource, $attributes, false);
            $this->policy($live, $action, [$target], $attributes);
            $repository = $this->repository($resource);
            $before = array_intersect_key($target->getAttributes(), $attributes);
            if ($operation === 'update') {
                $repository->update($target, $attributes);
            } elseif ($operation === 'delete') {
                if (! $repository->delete($target)) {
                    $this->deny('Deletion rejected.');
                }
            } elseif ($operation === 'restore') {
                if (! $repository->restore($target)) {
                    $this->deny('Restoration rejected.');
                }
            } elseif ($operation === 'force_delete') {
                if (! $repository->forceDelete($target)) {
                    $this->deny('Permanent deletion rejected.');
                }
            }
            $this->record($target, $workspace, $action, $live, [], ['before' => $before, 'after' => $attributes]);

            return $target;
        });
    }

    /**
     * No public arbitrary callback API: only fixed operations reach this boundary.
     *
     * @template TResult
     *
     * @param  Closure(Model, AuthorizationContext, string, array<string, true>): TResult  $operation
     * @return TResult
     */
    private function run(Model $actor, string $action, Closure $operation): mixed
    {
        if (! ManagementPermissions::enabled() || config('kinship.permission_sources') !== [DatabasePermissionGrantSource::class]
            || ! app(PermissionNameResolver::class) instanceof CachedPermissionNameResolver) {
            $this->deny('Management requires the enabled built-in grant resolver without custom sources.');
        }
        ControlPermissions::reserved();
        $class = KinshipModels::user();
        $db = $this->roles->query()->getModel()->getConnection();
        if (! $actor instanceof $class || ! $actor->exists || $actor->getKey() === null || $actor->getConnection() !== $db
            || $this->groups->query()->getModel()->getConnection() !== $db || $this->permissions->query()->getModel()->getConnection() !== $db) {
            $this->deny('Management requires persisted actors and a shared connection.');
        }
        // A pre-existing repeatable-read snapshot can hide concurrent revocations.
        if ($db->transactionLevel() !== 0) {
            $this->deny('Management must own the outer transaction.');
        }
        $this->assertSession($actor);

        return $db->transaction(function () use ($actor, $action, $operation, $db, $class) {
            ManagementLock::acquire($db);
            $live = (new $class)->newQuery()->whereKey($actor->getKey())->lockForUpdate()->first();
            if (! $live instanceof $class) {
                $this->deny('Actor is no longer active.');
            }
            $context = $this->contexts->resolve($live);
            $workspace = $context->workspaceScope($this->workspaces);
            if ($workspace === null || $this->contexts->resolve($actor)->workspaceScope($this->workspaces) !== $workspace
                || ($context->workspaceEnabled && (string) $live->getAttribute($this->workspaces->subjectForeignKey()) !== $workspace)) {
                $this->deny('Management requires a live SQL-verifiable workspace.');
            }
            $authority = $this->authority($live, $context);
            $permission = ManagementPermissions::name($action);
            if (! isset($authority[$permission])) {
                $this->deny('Missing independent workspace management permission.');
            }

            return $operation($live, $context, $workspace, $authority);
        });
    }

    /** @return array<string, true> Permanent, non-delegated workspace grants only. */
    private function authority(Model $actor, AuthorizationContext $context): array
    {
        $query = RoleHierarchy::enabled()
            ? $this->organizationGrants->grants($actor, $context, includeDelegations: false)
            : $this->baseGrants->grants($actor, $context);
        if ($query === null) {
            $this->deny('Unresolved actor grants.');
        }
        $now = now()->utc()->format('Y-m-d H:i:s');
        $authority = ManagementAuthority::permanentWorkspaceGrants($query->useWritePdo()->get(), $now);
        $workspace = $context->workspaceScope($this->workspaces);
        $authority = array_diff_key($authority, array_fill_keys(app(PermissionRestrictionRepository::class)->restrictedNames($actor, $workspace), true));
        if (DutyGuard::enabled()) {
            if (! RoleHierarchy::enabled()) {
                $this->deny('Segregation requires organization support.');
            }
            $rules = DutyRules::configured();
            $snapshot = app(PermissionGrantQuery::class)->snapshot($actor, $context);
            foreach ([null, ...array_keys($snapshot->units)] as $unit) {
                $set = array_fill_keys($snapshot->names($unit), true);
                foreach (array_keys($authority) as $name) {
                    if (! $rules->compatible((string) $name, $set) || ! $rules->distinct((string) $name, $actor->getKey(), [])) {
                        unset($authority[$name]);
                    }
                }
            }
        }

        return $authority;
    }

    private function assertSession(Model $actor): void
    {
        if (! method_exists($actor, 'getActingRole') || $actor->getActingRole() !== null) {
            $this->deny('Acting-role management is not allowed.');
        }
        if (app()->bound('request')) {
            $request = app('request');
            if ($request instanceof Request && $request->user() !== null
                && (! $request->user() instanceof Model || ! $request->user()->is($actor))) {
                $this->deny('The HTTP actor does not match the authenticated principal.');
            }
            if ($request instanceof Request && ($request->attributes->has('kinship.impersonation')
                || ($request->hasSession() && $request->session()->has((string) config('kinship.impersonation.session_key', 'kinship.impersonation'))))) {
                $this->deny('Impersonated management is not allowed.');
            }
        }
        if (app()->bound('session') && app('session')->has((string) config('kinship.impersonation.session_key', 'kinship.impersonation'))) {
            $this->deny('Impersonated management is not allowed.');
        }
    }

    private function targetUser(Model $actor, Model $subject, string $workspace): Model
    {
        $class = KinshipModels::user();
        if (! $subject instanceof $class || ! $subject->exists || $subject->getKey() === null || $actor->getConnection() !== $subject->getConnection()
            || (string) $actor->getKey() === (string) $subject->getKey()) {
            $this->deny('Self-management and invalid recipients are prohibited.');
        }
        $live = (new $class)->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first();
        if (! $live instanceof $class) {
            $this->deny('Recipient is not active.');
        }
        $context = $this->contexts->resolve($live);
        if ($context->workspaceScope($this->workspaces) !== $workspace || $this->contexts->resolve($subject)->workspaceScope($this->workspaces) !== $workspace
            || ($context->workspaceEnabled && (string) $live->getAttribute($this->workspaces->subjectForeignKey()) !== $workspace)) {
            $this->deny('Recipient is outside the workspace.');
        }

        return $live;
    }

    private function repository(string $resource): RoleRepository|GroupRepository|PermissionRepository
    {
        return match ($resource) {
            'roles' => $this->roles, 'groups' => $this->groups, 'permissions' => $this->permissions, default => $this->deny('Unknown definition resource.')
        };
    }

    private function scopeColumn(string $resource): ?string
    {
        return match ($resource) {
            'roles' => $this->workspaces->roleForeignKey(), 'groups' => $this->workspaces->groupForeignKey(), 'permissions' => null, default => $this->deny('Unknown definition resource.')
        };
    }

    private function liveDefinition(string $resource, Model $model, string $workspace, bool $withTrashed = false): Model
    {
        $query = $this->repository($resource)->query();
        $class = get_class($query->getModel());
        if (! $model instanceof $class || ! $model->exists || $model->getKey() === null || $model->getConnection() !== $query->getModel()->getConnection()) {
            $this->deny('Invalid definition.');
        }
        $column = $this->scopeColumn($resource);
        if ($column !== null) {
            $query->where($column, $workspace);
        }
        if ($withTrashed && in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }
        $live = $query->whereKey($model->getKey())->lockForUpdate()->first();
        if (! $live instanceof $class || (bool) $live->getAttribute('is_system')) {
            $this->deny('Unknown, foreign or system definition.');
        }

        return $live;
    }

    /**
     * Includes inherited permissions. Restoration of definitions with outbound links is denied below.
     *
     * @return list<string>
     */
    private function names(Model $model, string $workspace, bool $restoring = false): array
    {
        if ($model instanceof Permission) {
            return [(string) $model->getAttribute('name')];
        }
        if ($model instanceof Role) {
            if ($restoring) {
                $this->assertNoOutbound('roles', $model);

                return [];
            }

            return $this->hierarchy->permissionQuery($this->hierarchy->expand([$model->getKey()], $workspace), $workspace)->useWritePdo()->pluck('name')->all();
        }
        if ($restoring) {
            $this->assertNoOutbound('groups', $model);

            return [];
        }

        return $this->groups->effectivePermissionNames($model, $workspace);
    }

    /**
     * @param  array<string, true>  $authority
     * @param  list<string>  $names
     */
    private function assertGrantable(array $names, array $authority): void
    {
        ManagementAuthority::assertGrantable($names, $authority, ControlPermissions::reserved());
    }

    /**
     * @param  list<string>  $names
     */
    private function assertNotReserved(array $names): void
    {
        ManagementAuthority::assertNotReserved($names, ControlPermissions::reserved());
    }

    private function assertDetached(string $resource, Model $model): void
    {
        $key = fn (string $type): string => (string) config('kinship.columns.'.$type.'_foreign_key', $type.'_id');
        $links = match ($resource) {
            'roles' => [['role_user', $key('role')], ['group_role', $key('role')]],
            'groups' => [['group_user', $key('group')]],
            'permissions' => [['permission_user', $key('permission')], ['permission_role', $key('permission')], ['group_permission', $key('permission')]],
            default => $this->deny('Unknown definition resource.'),
        };
        if (RoleHierarchy::enabled()) {
            if ($resource === 'roles' && config('kinship.organization.position_authorization', false)) {
                $links[] = ['position_role', $key('role')];
            }
            if ($resource === 'permissions' && config('kinship.organization.position_authorization', false)) {
                $links[] = ['permission_restrictions', $key('permission')];
            }
            if ($resource === 'roles') {
                $links = [...$links, ['role_assignments', $key('role')], ['role_inheritance', 'inherited_role_id']];
            }
            if ($resource === 'permissions' && config('kinship.delegations.enabled', false)) {
                $links[] = ['delegations', 'permission_id'];
            }
        }
        $this->assertNoLinks($model, $links);
    }

    private function assertNoOutbound(string $resource, Model $model): void
    {
        $key = fn (string $type): string => (string) config('kinship.columns.'.$type.'_foreign_key', $type.'_id');
        $links = $resource === 'roles' ? [['permission_role', $key('role')]] : [['group_permission', $key('group')], ['group_role', $key('group')]];
        if ($resource === 'roles' && RoleHierarchy::enabled()) {
            $links[] = ['role_inheritance', 'role_id'];
        }
        $this->assertNoLinks($model, $links);
    }

    /**
     * @param  list<array{string, string}>  $links
     */
    private function assertNoLinks(Model $model, array $links): void
    {
        foreach ($links as [$table, $column]) {
            if ($model->getConnection()->table((string) config('kinship.tables.'.$table, $table))->where($column, $model->getKey())->useWritePdo()->exists()) {
                $this->deny('Referenced definitions cannot be changed through managed administration.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function attributes(string $resource, array $attributes, bool $creating): array
    {
        $allowed = match ($resource) {
            'roles' => ['name', 'label', 'description', 'order'], 'groups' => ['name', 'label', 'description'], 'permissions' => ['name', 'label', 'group'], default => $this->deny('Unknown definition resource.')
        };
        if (array_diff(array_keys($attributes), $allowed) !== [] || ($creating && ! array_key_exists('name', $attributes))) {
            $this->deny('Invalid definition attributes.');
        }
        if (array_key_exists('name', $attributes)) {
            $name = $attributes['name'];
            if (! is_string($name) || $name === '' || strlen($name) > 191 || str_contains($name, '*') || preg_match('/[\x00-\x20\x7f]/', $name)) {
                $this->deny('Invalid definition name.');
            }
            if ($resource === 'permissions') {
                $this->assertNotReserved([$name]);
            }
        }

        return $attributes;
    }

    private function assertCatalogScope(string $resource, AuthorizationContext $context): void
    {
        if ($resource === 'permissions' && $context->workspaceEnabled) {
            $this->deny('The shared permission catalog requires trusted global administration.');
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<Model>  $targets
     */
    private function policy(Model $actor, string $action, array $targets, array $attributes = []): void
    {
        $class = config('kinship.management.policy');
        if ($class !== null && (! is_string($class) || ! is_a($class, ManagementPolicy::class, true) || ! app($class)->allows($actor, $action, $targets, $attributes))) {
            $this->deny('Host management policy denied the operation.');
        }
    }

    private function invoke(Model $target, string $method, Model $argument): void
    {
        if (! method_exists($target, $method)) {
            $this->deny('Configured model lacks the managed mutation API.');
        }
        $target->{$method}($argument);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  list<Model>  $related
     */
    private function record(Model $subject, string $workspace, string $action, Model $actor, array $related = [], array $changes = []): void
    {
        if (AuditLog::enabled()) {
            app(AuditLog::class)->record($subject, $workspace, 'management.'.$action, $actor, changes: $changes,
                meta: ['related' => array_map(fn (Model $model): array => ['type' => $model->getMorphClass(), 'id' => (string) $model->getKey()], $related)]);
        }
    }

    private function deny(string $reason): never
    {
        throw new AuthorizationException('Kinship: '.$reason);
    }
}
