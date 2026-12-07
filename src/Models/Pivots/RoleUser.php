<?php

namespace Tetranyble\Kinship\Models\Pivots;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\Pivots\RoleUserFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\UserRoleAssigned;
use Tetranyble\Kinship\Events\UserRoleRevoked;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class RoleUser extends Pivot
{
    /** @use HasFactory<RoleUserFactory> */
    use HasFactory;

    protected static function newFactory(): RoleUserFactory
    {
        return RoleUserFactory::new();
    }

    public function getTable(): string
    {
        return $this->table ?? (string) config('kinship.tables.role_user', 'role_user');
    }

    public function getConnectionName()
    {
        $role = KinshipModels::role();

        return parent::getConnectionName() ?? (new $role)->getConnectionName();
    }

    public $incrementing = false;

    protected static function booted(): void
    {
        self::creating(function (RoleUser $pivot): void {
            $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
            $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');
            $roleClass = KinshipModels::role();
            $userClass = KinshipModels::user();

            if (! app(RoleRepository::class)->query()->whereKey($pivot->getAttribute($roleKey))->exists()
                || ! $userClass::query()->whereKey($pivot->getAttribute($userKey))->exists()) {
                throw new \RuntimeException('Kinship user role assignment references missing or deleted models.');
            }
        });

        $invalidate = function (RoleUser $pivot, ?bool $assigned = null): void {
            $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
            $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');
            $roleId = $pivot->getAttribute($roleKey);
            $userId = $pivot->getAttribute($userKey);

            if ((! is_int($roleId) && ! is_string($roleId))
                || (! is_int($userId) && ! is_string($userId))) {
                return;
            }

            $roleClass = KinshipModels::role();
            $scopeKey = app(WorkspaceConfiguration::class)->roleForeignKey();
            $scope = app(RoleRepository::class)->query()->withTrashed()->whereKey($roleId)->value($scopeKey);
            $userClass = KinshipModels::user();
            $user = $userClass::query()->find($userId);

            if ((is_int($scope) || is_string($scope)) && $user instanceof Model) {
                app(PermissionCacheInvalidator::class)->invalidateSubjectScope($user, (string) $scope);
                if ($assigned !== null) {
                    DispatchAfterCommit::event($pivot->getConnection(), $assigned
                        ? new UserRoleAssigned($userId, $roleId, (string) $scope)
                        : new UserRoleRevoked($userId, $roleId, (string) $scope));
                }
            }
        };

        self::created(fn (RoleUser $pivot) => $invalidate($pivot, true));
        self::updated(fn (RoleUser $pivot) => $invalidate($pivot));
        self::deleted(fn (RoleUser $pivot) => $invalidate($pivot, false));
    }
}
