<?php

namespace Tetranyble\Kinship\Positions;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\PermissionRestriction;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRestrictionRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Trusted provisioning. Use ManagementService for untrusted administrative requests. */
final class PermissionRestrictions
{
    public function __construct(
        private readonly PermissionRestrictionRepository $restrictions,
        private readonly PermissionRepository $permissions,
        private readonly AuthorizationContextResolver $contexts,
        private readonly WorkspaceConfiguration $workspaces,
    ) {}

    public function restrict(Model $subject, string $permission, ?Unit $scope = null, ?DateTimeInterface $startsAt = null,
        ?DateTimeInterface $expiresAt = null, ?string $reason = null, ?Model $actor = null): PermissionRestriction
    {
        $db = $this->restrictions->query()->getModel()->getConnection();

        return $db->transaction(function () use ($db, $subject, $permission, $scope, $startsAt, $expiresAt, $reason, $actor): PermissionRestriction {
            PositionAuthority::lock($db);
            $user = $this->liveSubject($subject);
            $workspace = $this->contexts->resolve($user)->workspaceScope($this->workspaces);
            $definition = $this->permissions->query()->where('name', $permission)->lockForUpdate()->first();
            if ($definition === null || $definition->name !== $permission || $definition->getConnection() !== $db) {
                throw new RuntimeException('Restriction requires an existing canonical permission.');
            }
            if ($scope !== null && (! $scope->exists || $scope->getConnection() !== $db || (string) $scope->workspace_id !== $workspace)) {
                throw new RuntimeException('Restriction requires a valid unit in the subject workspace.');
            }
            $restriction = $this->restrictions->create([
                'workspace_id' => $workspace, PermissionRestriction::userColumn() => $user->getKey(), PermissionRestriction::permissionColumn() => $definition->getKey(),
                'unit_id' => $scope?->getKey(), 'starts_at' => $this->utc($startsAt ?? now()), 'expires_at' => $expiresAt === null ? null : $this->utc($expiresAt), 'reason' => $reason,
            ]);
            if (AuditLog::enabled()) {
                app(AuditLog::class)->record($user, $workspace, 'permission.restricted', $actor,
                    meta: ['restriction_uuid' => $restriction->uuid, 'permission' => $permission, 'reason' => $reason], unitId: $scope?->getKey());
            }

            return $restriction;
        });
    }

    public function lift(Model $subject, string $uuid, ?Model $actor = null): bool
    {
        $db = $this->restrictions->query()->getModel()->getConnection();

        return $db->transaction(function () use ($db, $subject, $uuid, $actor): bool {
            PositionAuthority::lock($db);
            $user = $this->liveSubject($subject);
            $workspace = $this->contexts->resolve($user)->workspaceScope($this->workspaces);
            $restriction = $this->restrictions->forWorkspace($workspace)->where(PermissionRestriction::userColumn(), $user->getKey())->where('uuid', $uuid)->lockForUpdate()->first();
            if ($restriction === null || $restriction->uuid !== $uuid) {
                return false;
            }
            if (! $this->restrictions->delete($restriction)) {
                return false;
            }
            if (AuditLog::enabled()) {
                app(AuditLog::class)->record($user, $workspace, 'permission.restriction.lifted', $actor,
                    meta: ['restriction_uuid' => $uuid, 'permission_id' => (string) $restriction->getAttribute(PermissionRestriction::permissionColumn())], unitId: $restriction->unit_id);
            }

            return true;
        });
    }

    private function liveSubject(Model $subject): Model
    {
        $class = KinshipModels::user();
        if (! PositionAuthority::enabled() || ! $subject instanceof $class || ! $subject->exists || $subject->getConnection() !== $this->restrictions->query()->getModel()->getConnection()) {
            throw new RuntimeException('Restriction requires enabled position authorization and a persisted configured user.');
        }
        $user = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->first();
        if (! $user instanceof $class || ($workspace = $this->contexts->resolve($user)->workspaceScope($this->workspaces)) === null || $workspace !== $this->contexts->resolve($subject)->workspaceScope($this->workspaces)) {
            throw new RuntimeException('Restriction requires a live user in the selected workspace.');
        }

        return $user;
    }

    private function utc(DateTimeInterface $time): string
    {
        return DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
