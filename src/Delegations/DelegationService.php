<?php

namespace Tetranyble\Kinship\Delegations;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;
use Tetranyble\Kinship\Administration\ManagementLock;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\DelegationPolicy;
use Tetranyble\Kinship\Contracts\PermissionNameResolver;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Duties\DutyRules;
use Tetranyble\Kinship\Events\DelegationCreated;
use Tetranyble\Kinship\Events\DelegationRevoked;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Permissions\CachedPermissionNameResolver;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Permissions\OrganizationGrantQuery;
use Tetranyble\Kinship\Permissions\PermissionGrantQuery;
use Tetranyble\Kinship\Repositories\Eloquents\DelegationRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRestrictionRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Scopes\ScopedRoleAssignments;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Support\PublicUuid;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Trusted application mutation API. Host policies must authorize the caller. */
final class DelegationService
{
    /** @deprecated The configured identity is ControlPermissions::delegation(). */
    public const CONTROL_PERMISSION = 'kinship.delegate';

    public function __construct(
        private readonly WorkspaceConfiguration $workspaces,
        private readonly AuthorizationContextResolver $contexts,
        private readonly OrganizationGrantQuery $query,
        private readonly ScopedRoleAssignments $scopes,
        private readonly PermissionCacheInvalidator $invalidator,
    ) {}

    public static function enabled(): bool
    {
        return RoleHierarchy::enabled() && (bool) config('kinship.delegations.enabled', false);
    }

    public function issue(Model $grantor, Model $grantee, string $permission, Unit $scope, DateTimeInterface $expiresAt, ?DateTimeInterface $startsAt = null, bool $returnUuid = false): int|string
    {
        $this->assertEnabled();
        if (in_array($permission, ControlPermissions::reserved(), true)) {
            throw new RuntimeException('Kinship delegation authority itself cannot be delegated.');
        }
        $grantor = $this->liveUser($grantor);
        $grantee = $this->liveUser($grantee);
        if ((string) $grantor->getKey() === (string) $grantee->getKey()) {
            throw new RuntimeException('Kinship does not allow self-delegation.');
        }
        $context = $this->contexts->resolve($grantor);
        $workspace = $this->scopes->workspace($context, $scope);
        if ($workspace === null || $this->contexts->resolve($grantee)->workspaceScope($this->workspaces) !== $workspace) {
            throw new RuntimeException('Kinship delegation requires a shared workspace and a valid unit.');
        }
        $this->assertWorkspaceColumn($grantor, $context, $workspace);
        $this->assertWorkspaceColumn($grantee, $context, $workspace);
        $now = $this->utc(now());
        $start = $this->utc($startsAt ?? now());
        $end = $this->utc($expiresAt);
        if ($end <= $start || $end <= $now) {
            throw new RuntimeException('Kinship delegation requires an expiry after both its start and the current time.');
        }
        $class = KinshipModels::permission();
        $model = new $class;
        $db = $model->getConnection();
        if ($grantor->getConnection() !== $db || $grantee->getConnection() !== $db || $scope->getConnection() !== $db) {
            throw new RuntimeException('Kinship delegation requires one database connection.');
        }
        $uuid = strtoupper((string) Str::ulid());
        $id = $db->transaction(function () use ($db, $grantor, $grantee, $context, $workspace, $scope, $permission, $start, $end, $uuid): int {
            if (ManagementPermissions::enabled()) {
                ManagementLock::acquire($db);
            }
            // Serialize managed recipient changes with scoped administration and other delegations.
            $userClass = KinshipModels::user();
            $locked = (new $userClass)->newQuery()->whereKey([$grantor->getKey(), $grantee->getKey()])
                ->orderBy((new $userClass)->getKeyName())->lockForUpdate()->get();
            $grantor = $locked->first(fn ($u) => (string) $u->getKey() === (string) $grantor->getKey());
            $grantee = $locked->first(fn ($u) => (string) $u->getKey() === (string) $grantee->getKey());
            if (! $grantor instanceof $userClass || ! $grantee instanceof $userClass
                || $this->contexts->resolve($grantor)->workspaceScope($this->workspaces) !== $workspace
                || $this->contexts->resolve($grantee)->workspaceScope($this->workspaces) !== $workspace) {
                throw new RuntimeException('Kinship delegation requires live users in the original workspace.');
            }
            $this->assertWorkspaceColumn($grantor, $context, $workspace);
            $this->assertWorkspaceColumn($grantee, $context, $workspace);
            if ($this->scopes->workspace($context, $scope) !== $workspace) {
                throw new RuntimeException('Kinship delegation requires a live scope.');
            }
            $definition = app(PermissionRepository::class)->query()->where('name', $permission)->lockForUpdate()->first();
            if ($definition === null || $definition->name !== $permission) {
                throw new RuntimeException('Kinship delegation requires an existing canonical permission.');
            }
            // Do not use hasPermissionAt(): it can include delegated or acting-role authority.
            // The same authoritative base query used at runtime is evaluated without delegation.
            $now = $this->utc(now());
            $base = $this->query->grants($grantor, $context, includeDelegations: false);
            if ($end <= $now || $base === null || $base->whereIn('name', [$permission, ControlPermissions::delegation()])
                ->where(fn ($q) => $q->whereNull('unit_id')->orWhere('unit_id', $scope->getKey()))
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->distinct()->pluck('name')->filter(fn ($name): bool => $name === $permission || $name === ControlPermissions::delegation())->uniqueStrict()->count() !== 2) {
                throw new RuntimeException('Kinship delegation requires both the requested permission and the configured delegation control independently held at this scope.');
            }
            if (array_intersect([$permission, ControlPermissions::delegation()], app(PermissionRestrictionRepository::class)->restrictedNames($grantor, $workspace, $scope->getKey(), false, true)) !== []) {
                throw new RuntimeException('Kinship delegation cannot use restricted authority.');
            }
            $policyClass = config('kinship.delegations.policy');
            if ($policyClass !== null) {
                if (! is_string($policyClass) || ! is_a($policyClass, DelegationPolicy::class, true)) {
                    throw new RuntimeException('Kinship delegations.policy must implement '.DelegationPolicy::class.'.');
                }
                $policy = app($policyClass);
                if (! $policy instanceof DelegationPolicy || ! $policy->allows(
                    $grantor, $grantee, $permission, $scope,
                    new DateTimeImmutable($start, new DateTimeZone('UTC')),
                    new DateTimeImmutable($end, new DateTimeZone('UTC')),
                )) {
                    throw new RuntimeException('Kinship delegation was rejected by the host policy.');
                }
            }

            if (DutyGuard::enabled()) {
                $rules = DutyRules::configured();
                if ($rules->hasConflicts()) {
                    $snapshot = app(PermissionGrantQuery::class)->snapshot($grantor, $context);
                    $set = array_fill_keys($snapshot->names($scope->getKey()), true);
                    if (! $rules->compatible($permission, $set) || ! $rules->compatible(ControlPermissions::delegation(), $set)) {
                        throw new RuntimeException('Kinship delegation conflicts with the grantor’s duties.');
                    }
                }
            }
            $id = app(DelegationRepository::class)->query($db)->insertGetId([
                'uuid' => $uuid,
                'workspace_id' => $workspace,
                'grantor_id' => $grantor->getKey(),
                'grantee_id' => $grantee->getKey(),
                'permission_id' => $definition->getKey(),
                'unit_id' => $scope->getKey(),
                'starts_at' => $start,
                'expires_at' => $end,
                'revoked_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (DutyGuard::enabled()) {
                app(DutyGuard::class)->assertCompatible($grantee, $this->contexts->resolve($grantee));
            }

            $this->invalidator->invalidateSubjectScope($grantee, $workspace);
            if (AuditLog::enabled()) {
                app(AuditLog::class)->record($grantee, $workspace, 'delegation.created', $grantor,
                    changes: ['before' => [], 'after' => ['permission' => $permission, 'starts_at' => $start, 'expires_at' => $end]],
                    meta: ['delegation_id' => (string) $id], unitId: $scope->getKey());
            }

            DispatchAfterCommit::event($db, new DelegationCreated($id, $uuid, $grantor->getKey(), $grantee->getKey(),
                $definition->getKey(), $scope->getKey(), $workspace, $start, $end));

            return $id;
        });

        return $returnUuid ? $uuid : $id;
    }

    /** Issuer-only revocation, idempotent. Caller identity is enforced by the host. */
    public function revoke(Model $grantor, int|string $delegationId): bool
    {
        $this->assertEnabled();
        $grantor = $this->liveUser($grantor);
        $context = $this->contexts->resolve($grantor);
        $workspace = $context->workspaceScope($this->workspaces);
        if ($workspace === null) {
            return false;
        }
        $this->assertWorkspaceColumn($grantor, $context, $workspace);
        $now = $this->utc(now());
        $db = $grantor->getConnection();
        $changed = $db->transaction(function () use ($db, $grantor, $workspace, $delegationId, $now): int {
            if (ManagementPermissions::enabled()) {
                ManagementLock::acquire($db);
            }
            $key = PublicUuid::valid($delegationId) ? 'uuid' : 'id';
            if ($key === 'id' && ! ctype_digit((string) $delegationId)) {
                return 0;
            }
            $query = app(DelegationRepository::class)->query($db)->where($key, $delegationId)
                ->where('workspace_id', $workspace)->where('grantor_id', $grantor->getKey())->whereNull('revoked_at');
            $before = (clone $query)->lockForUpdate()->first();
            if ($before === null) {
                return 0;
            }
            $changed = $query->update(['revoked_at' => $now, 'updated_at' => $now]);
            if ($changed > 0) {
                $this->invalidator->invalidateScope($workspace);
            }
            if ($changed > 0 && AuditLog::enabled()) {
                // Preserve recipient identity even if their row was deleted or moved.
                $recipient = $grantor->newInstance([], true);
                $recipient->setAttribute($recipient->getKeyName(), $before->grantee_id);
                app(AuditLog::class)->record($recipient, $workspace, 'delegation.revoked', $grantor,
                    changes: ['before' => ['revoked_at' => null], 'after' => ['revoked_at' => $now]],
                    meta: ['delegation_id' => (string) $delegationId, 'permission_id' => (string) $before->permission_id], unitId: $before->unit_id);
            }
            if ($changed > 0) {
                DispatchAfterCommit::event($db, new DelegationRevoked($before->id, $before->uuid, $before->grantor_id,
                    $before->grantee_id, $before->permission_id, $before->unit_id, $workspace, $before->starts_at, $before->expires_at, $now));
            }

            return $changed;
        });

        return $changed > 0;
    }

    /** Permanently revoke incoming/outgoing delegations on package-managed user deletion. */
    public function revokeForDeletedUser(Model $user): void
    {
        $class = KinshipModels::user();
        if (! self::enabled() || ! $user instanceof $class || $user->getKey() === null) {
            return;
        }
        $now = $this->utc(now());
        app(DelegationRepository::class)->query($user->getConnection())->whereNull('revoked_at')
            ->where(fn ($q) => $q->where('grantor_id', $user->getKey())->orWhere('grantee_id', $user->getKey()))
            ->update(['revoked_at' => $now, 'updated_at' => $now]);
        $this->invalidator->invalidateDefinitions();
    }

    private function assertEnabled(): void
    {
        if (! self::enabled() || ! app(PermissionNameResolver::class) instanceof CachedPermissionNameResolver
            || ! in_array(DatabasePermissionGrantSource::class, (array) config('kinship.permission_sources', []), true)) {
            throw new RuntimeException('Kinship delegation requires enabled organization, delegation and built-in compiled grant resolution.');
        }
    }

    private function liveUser(Model $user): Model
    {
        $class = KinshipModels::user();
        if (! $user instanceof $class || ! $user->exists || $user->getKey() === null) {
            throw new RuntimeException('Kinship delegation requires a persisted configured user.');
        }
        $live = $user->newQuery()->useWritePdo()->find($user->getKey());
        if (! $live instanceof $class) {
            throw new RuntimeException('Kinship delegation requires a live configured user.');
        }

        return $live;
    }

    private function assertWorkspaceColumn(Model $user, AuthorizationContext $context, string $workspace): void
    {
        if ($context->workspaceEnabled && (string) $user->getAttribute($this->workspaces->subjectForeignKey()) !== $workspace) {
            throw new RuntimeException('Kinship delegation requires SQL-verifiable workspace membership on the configured user column.');
        }
    }

    private function utc(DateTimeInterface $date): string
    {
        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
