<?php

namespace Tetranyble\Kinship\Models\Pivots;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\Pivots\PermissionRoleFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\RolePermissionGranted;
use Tetranyble\Kinship\Events\RolePermissionRevoked;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class PermissionRole extends Pivot
{
    /** @use HasFactory<PermissionRoleFactory> */
    use HasFactory;

    protected static function newFactory(): PermissionRoleFactory
    {
        return PermissionRoleFactory::new();
    }

    public function getTable(): string
    {
        return $this->table ?? (string) config('kinship.tables.permission_role', 'permission_role');
    }

    public function getConnectionName()
    {
        $role = KinshipModels::role();

        return parent::getConnectionName() ?? (new $role)->getConnectionName();
    }

    public $incrementing = false;

    protected static function booted(): void
    {
        self::creating(function (PermissionRole $pivot): void {
            $pivot->models();
        });

        $invalidate = function (PermissionRole $pivot, ?bool $assigned = null): void {
            $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
            $roleId = $pivot->getAttribute($roleKey);
            $permissionId = $pivot->getAttribute((string) config('kinship.columns.permission_foreign_key', 'permission_id'));
            if (! is_int($roleId) && ! is_string($roleId)) {
                return;
            }

            $roleClass = KinshipModels::role();
            $scopeKey = app(WorkspaceConfiguration::class)->roleForeignKey();
            $scope = app(RoleRepository::class)->query()->withTrashed()->whereKey($roleId)->value($scopeKey);
            if (is_int($scope) || is_string($scope)) {
                app(PermissionCacheInvalidator::class)->invalidateScope((string) $scope);
                if ($assigned !== null && (is_int($permissionId) || is_string($permissionId))) {
                    DispatchAfterCommit::event($pivot->getConnection(), $assigned
                        ? new RolePermissionGranted($roleId, $permissionId, (string) $scope)
                        : new RolePermissionRevoked($roleId, $permissionId, (string) $scope));
                }
            }
        };

        self::created(fn (PermissionRole $pivot) => $invalidate($pivot, true));
        self::updated(fn (PermissionRole $pivot) => $invalidate($pivot));
        self::deleted(fn (PermissionRole $pivot) => $invalidate($pivot, false));
    }

    /** @return array{0: Model, 1: Model} */
    private function models(): array
    {
        $roleKey = (string) config('kinship.columns.role_foreign_key', 'role_id');
        $permissionKey = (string) config('kinship.columns.permission_foreign_key', 'permission_id');
        $roleClass = KinshipModels::role();
        $permissionClass = KinshipModels::permission();
        $role = app(RoleRepository::class)->query()->find($this->getAttribute($roleKey));
        $permission = app(PermissionRepository::class)->query()->find($this->getAttribute($permissionKey));

        if (! $role instanceof Model || ! $permission instanceof Model) {
            throw new RuntimeException('Kinship role permission assignment references missing or deleted models.');
        }

        return [$role, $permission];
    }
}
