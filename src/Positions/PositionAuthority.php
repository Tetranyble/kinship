<?php

namespace Tetranyble\Kinship\Positions;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Administration\ManagementLock;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Delegations\DelegationService;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Shared transactional safeguards for appointment mutations. */
final class PositionAuthority
{
    public static function enabled(): bool
    {
        return (bool) config('kinship.organization.enabled', false) && (bool) config('kinship.organization.position_authorization', false);
    }

    public static function lock(Connection $connection): void
    {
        if (config('kinship.management.enabled', false)) {
            ManagementLock::acquire($connection);
        }
    }

    /**
     * @param  array<array-key, mixed>  $userIds
     */
    public static function assertCompatible(Connection $db, string $workspace, array $userIds): void
    {
        if (! DutyGuard::enabled() || $userIds === []) {
            return;
        }
        if (DelegationService::enabled()) {
            // A newly effective appointment can reactivate an issuer's previous delegation.
            $recipients = $db->table(config('kinship.tables.delegations', 'delegations'))
                ->where('workspace_id', $workspace)->whereIn('grantor_id', $userIds)
                ->whereNull('revoked_at')->where('expires_at', '>', now()->utc()->format('Y-m-d H:i:s'))->pluck('grantee_id')->all();
            $userIds = array_values(array_unique([...$userIds, ...$recipients]));
        }
        $class = KinshipModels::user();
        $users = $class::query()->whereKey($userIds)->orderBy((new $class)->getKeyName())->lockForUpdate()->get();
        foreach ($users as $user) {
            if (! $user instanceof Model || $user->getConnection() !== $db) {
                throw new RuntimeException('Appointment authority requires a shared connection.');
            }
            $context = app(AuthorizationContextResolver::class)->resolve($user);
            if ($context->workspaceScope(app(WorkspaceConfiguration::class)) === $workspace) {
                app(DutyGuard::class)->assertCompatible($user, $context);
            }
        }
    }
}
