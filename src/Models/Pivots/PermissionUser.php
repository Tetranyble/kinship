<?php

namespace Tetranyble\Kinship\Models\Pivots;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\Pivots\PermissionUserFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\UserPermissionGranted;
use Tetranyble\Kinship\Events\UserPermissionRevoked;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class PermissionUser extends Pivot
{
    /** @use HasFactory<PermissionUserFactory> */
    use HasFactory;

    protected static function newFactory(): PermissionUserFactory
    {
        return PermissionUserFactory::new();
    }

    public function getTable(): string
    {
        return $this->table ?? (string) config('kinship.tables.permission_user', 'permission_user');
    }

    public function getConnectionName()
    {
        $role = KinshipModels::role();

        return parent::getConnectionName() ?? (new $role)->getConnectionName();
    }

    public $incrementing = false;

    protected static function booted(): void
    {
        self::creating(function (PermissionUser $pivot): void {
            $permissionKey = (string) config('kinship.columns.permission_foreign_key', 'permission_id');
            $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');
            $scope = $pivot->getAttribute(app(WorkspaceConfiguration::class)->roleForeignKey());
            $permissionClass = KinshipModels::permission();
            $userClass = KinshipModels::user();

            if ((! is_int($scope) && ! is_string($scope))
                || ! app(PermissionRepository::class)->query()->whereKey($pivot->getAttribute($permissionKey))->exists()
                || ! $userClass::query()->whereKey($pivot->getAttribute($userKey))->exists()) {
                throw new \RuntimeException('Kinship direct permission assignment references an invalid subject, permission, or workspace scope.');
            }
        });

        $invalidate = function (PermissionUser $pivot, ?bool $assigned = null): void {
            $scope = $pivot->getAttribute(app(WorkspaceConfiguration::class)->roleForeignKey());
            $userKey = (string) config('kinship.columns.user_foreign_key', 'user_id');
            $userId = $pivot->getAttribute($userKey);
            $permissionId = $pivot->getAttribute((string) config('kinship.columns.permission_foreign_key', 'permission_id'));

            if ((! is_int($scope) && ! is_string($scope))
                || (! is_int($userId) && ! is_string($userId))) {
                return;
            }

            $userClass = KinshipModels::user();
            $user = $userClass::query()->find($userId);
            if ($user instanceof Model) {
                app(PermissionCacheInvalidator::class)->invalidateSubjectScope($user, (string) $scope);
                if ($assigned !== null && (is_int($permissionId) || is_string($permissionId))) {
                    DispatchAfterCommit::event($pivot->getConnection(), $assigned
                        ? new UserPermissionGranted($userId, $permissionId, (string) $scope)
                        : new UserPermissionRevoked($userId, $permissionId, (string) $scope));
                }
            }
        };

        self::created(fn (PermissionUser $pivot) => $invalidate($pivot, true));
        self::updated(fn (PermissionUser $pivot) => $invalidate($pivot));
        self::deleted(fn (PermissionUser $pivot) => $invalidate($pivot, false));
    }
}
