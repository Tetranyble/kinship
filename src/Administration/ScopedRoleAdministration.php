<?php

namespace Tetranyble\Kinship\Administration;

use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\PermissionNameResolver;
use Tetranyble\Kinship\Contracts\ScopedAdministrationPolicy;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Duties\DutyRules;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Permissions\CachedPermissionNameResolver;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Permissions\OrganizationGrantQuery;
use Tetranyble\Kinship\Permissions\PermissionGrantQuery;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRestrictionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Scopes\ScopedRoleAssignments;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Actor-authorized mutations. The host must bind actor to the authenticated caller. */
final class ScopedRoleAdministration
{
    public function __construct(
        private readonly WorkspaceConfiguration $workspaces,
        private readonly AuthorizationContextResolver $contexts,
        private readonly ScopedRoleAssignments $assignments,
        private readonly OrganizationGrantQuery $grants,
        private readonly RoleHierarchy $hierarchy,
    ) {}

    public function assign(Model $actor, Model $subject, Role|string $role, Unit $scope,
        ?DateTimeInterface $startsAt = null, ?DateTimeInterface $expiresAt = null, bool $includeDescendants = false): void
    {
        $this->mutate($actor, $subject, $role, $scope, false, $startsAt, $expiresAt, $includeDescendants);
    }

    public function revoke(Model $actor, Model $subject, Role|string $role, Unit $scope): void
    {
        $this->mutate($actor, $subject, $role, $scope, true, null, null, false);
    }

    private function mutate(Model $actor, Model $subject, Role|string $role, Unit $scope, bool $revoke,
        ?DateTimeInterface $startsAt, ?DateTimeInterface $expiresAt, bool $includeDescendants): void
    {
        if (! RoleHierarchy::enabled() || ! config('kinship.administration.enabled', false)) {
            throw new RuntimeException('Kinship scoped administration is disabled.');
        }
        if (! in_array(DatabasePermissionGrantSource::class, (array) config('kinship.permission_sources', []), true)
            || ! app(PermissionNameResolver::class) instanceof CachedPermissionNameResolver) {
            throw new RuntimeException('Kinship scoped administration requires built-in compiled grant resolution.');
        }
        $userClass = KinshipModels::user();
        $roleClass = KinshipModels::role();
        $model = new $roleClass;
        $db = $model->getConnection();
        if (! $actor instanceof $userClass || ! $subject instanceof $userClass || ! $actor->exists || ! $subject->exists
            || $actor->getKey() === null || $subject->getKey() === null || (string) $actor->getKey() === (string) $subject->getKey()
            || $actor->getConnection() !== $db || $subject->getConnection() !== $db || $scope->getConnection() !== $db) {
            throw new AuthorizationException('Kinship scoped administration requires distinct, persisted users on the same connection.');
        }
        $db->transaction(function () use ($actor, $subject, $role, $scope, $revoke, $startsAt, $expiresAt, $includeDescendants, $db, $roleClass, $userClass): void {
            if (ManagementPermissions::enabled()) {
                ManagementLock::acquire($db);
            }
            // Deterministic user locks serialize managed mutations targeting the same subject.
            $users = (new $userClass)->newQuery()->whereKey([$actor->getKey(), $subject->getKey()])
                ->orderBy((new $userClass)->getKeyName())->lockForUpdate()->get();
            $liveActor = $users->first(fn ($u) => (string) $u->getKey() === (string) $actor->getKey());
            $liveSubject = $users->first(fn ($u) => (string) $u->getKey() === (string) $subject->getKey());
            if (! $liveActor instanceof $userClass || ! $liveSubject instanceof $userClass) {
                throw new AuthorizationException('Kinship scoped administration requires live users.');
            }
            $context = $this->contexts->resolve($liveActor);
            $target = $this->contexts->resolve($liveSubject);
            $workspace = $this->assignments->workspace($context, $scope);
            if ($workspace === null || $target->workspaceScope($this->workspaces) !== $workspace
                || $this->contexts->resolve($actor)->workspaceScope($this->workspaces) !== $workspace
                || $this->contexts->resolve($subject)->workspaceScope($this->workspaces) !== $workspace
                || ($context->workspaceEnabled && ((string) $liveActor->getAttribute($this->workspaces->subjectForeignKey()) !== $workspace
                    || (string) $liveSubject->getAttribute($this->workspaces->subjectForeignKey()) !== $workspace))) {
                throw new AuthorizationException('Kinship scoped administration requires a shared, valid workspace.');
            }
            $roleQuery = app(RoleRepository::class)->query()->where($this->workspaces->roleForeignKey(), $workspace);
            if ($role instanceof Role) {
                if (! $role instanceof $roleClass || ! $role->exists || $role->getKey() === null
                    || (string) $role->getAttribute($this->workspaces->roleForeignKey()) !== $workspace) {
                    throw new AuthorizationException('Kinship scoped administration requires a local active role.');
                }
                $roleQuery->whereKey($role->getKey());
            } else {
                $roleQuery->where('name', $role);
            }
            $definition = $roleQuery->lockForUpdate()->first();
            $allowed = config('kinship.administration.roles', []);
            if (! $definition instanceof $roleClass || (is_string($role) && $definition->name !== $role)
                || ! is_array($allowed) || ! in_array($definition->name, $allowed, true)) {
                throw new AuthorizationException('Kinship scoped administration requires an explicitly allowlisted active role.');
            }
            $id = $definition->getKey();
            $existing = $db->table((string) config('kinship.tables.role_assignments', 'role_assignments'))
                ->where('workspace_id', $workspace)->where('unit_id', $scope->getKey())
                ->where((string) config('kinship.columns.user_foreign_key', 'user_id'), $liveSubject->getKey())
                ->where((string) config('kinship.columns.role_foreign_key', 'role_id'), $id)->lockForUpdate()->first();
            // A local administrator cannot overwrite or revoke a broader assignment.
            $broad = $includeDescendants || (bool) ($existing->include_descendants ?? false);
            $required = $this->hierarchy->permissionQuery($this->hierarchy->expand([$id], $workspace), $workspace)
                ->useWritePdo()->distinct()->pluck('name')->all();
            $control = ControlPermissions::administration();
            if (array_intersect($required, ControlPermissions::reserved()) !== []) {
                throw new AuthorizationException('Kinship control-bearing roles cannot be assigned or revoked through scoped administration.');
            }
            $required[] = $control;
            // Require permanent independent authority for every inherited permission and the management control.
            // Descendant assignments additionally require workspace-wide coverage, including future descendants.
            $base = $this->grants->grants($liveActor, $context, includeDelegations: false);
            if ($base === null) {
                throw new AuthorizationException('Kinship scoped administration could not resolve actor authority.');
            }
            $rows = $base->get();
            $permanent = [];
            $now = now()->utc()->format('Y-m-d H:i:s');
            foreach ($rows as $row) {
                if ($row->unit_id !== null && (string) $row->unit_id !== (string) $scope->getKey()) {
                    continue;
                }
                if (($row->starts_at === null || $row->starts_at <= $now) && $row->expires_at === null && (! $broad || $row->unit_id === null)) {
                    $permanent[$row->name] = true;
                }
            }
            $permanent = array_diff_key($permanent, array_fill_keys(app(PermissionRestrictionRepository::class)->restrictedNames($liveActor, $workspace, $scope->getKey(), $broad), true));
            foreach ($required as $name) {
                if (! isset($permanent[$name])) {
                    throw new AuthorizationException('Kinship scoped administrator lacks permanent independent authority for the requested role and scope.');
                }
            }
            if (DutyGuard::enabled()) {
                $rules = DutyRules::configured();
                if ($rules->hasConflicts()) {
                    $snapshot = app(PermissionGrantQuery::class)->snapshot($liveActor, $context);
                    // Broad administration is deliberately conservative: a conflicting duty anywhere
                    // in the workspace prevents the corresponding broad administrative mutation.
                    $scopes = $broad ? [null, ...array_keys($snapshot->units)] : [$scope->getKey()];
                    foreach ($scopes as $unitId) {
                        $set = array_fill_keys($snapshot->names($unitId), true);
                        foreach ($required as $name) {
                            if (! $rules->compatible($name, $set)) {
                                throw new AuthorizationException('Kinship scoped administration conflicts with the actor’s duties.');
                            }
                        }
                    }
                }
            }
            // An active restricted role session cannot be used to perform privileged administration.
            if (! method_exists($actor, 'getActingRole') || $actor->getActingRole() !== null) {
                throw new AuthorizationException('Kinship scoped administration is unavailable in an acting-role session.');
            }
            $policyClass = config('kinship.administration.policy');
            if ($policyClass !== null && (! is_string($policyClass) || ! is_a($policyClass, ScopedAdministrationPolicy::class, true)
                || ! app($policyClass)->allows($liveActor, $liveSubject, $definition, $scope, $revoke ? 'revoke' : 'assign', $broad, $startsAt, $expiresAt))) {
                throw new AuthorizationException('Kinship scoped administration was rejected by the host policy.');
            }
            if ($revoke) {
                $this->assignments->revoke($liveSubject, $target, $id, $scope, $liveActor);

                return;
            }
            if ($expiresAt !== null && $expiresAt->getTimestamp() <= now()->getTimestamp()) {
                throw new AuthorizationException('Kinship managed assignment cannot already be expired.');
            }
            $this->assignments->assign($liveSubject, $target, $id, $scope, $startsAt, $expiresAt, $includeDescendants, $liveActor);
            // ScopedRoleAssignments checks prospective conflicts inside the same transaction.
        });
    }
}
