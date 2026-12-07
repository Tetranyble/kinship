<?php

namespace Tetranyble\Kinship\Database\Factories;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Delegations\DelegationService;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Scopes\ScopedRoleAssignments;

/** Test/seeder helpers for service-owned tables. Never bypass authorization mutation rules. */
final class AuthorizationFixtures
{
    public static function scopedRole(Model $user, Role $role, Unit $unit,
        ?DateTimeInterface $startsAt = null, ?DateTimeInterface $expiresAt = null,
        bool $includeDescendants = false): void
    {
        app(ScopedRoleAssignments::class)->assign(
            $user, app(AuthorizationContextResolver::class)->resolve($user),
            $role->getKey(), $unit, $startsAt, $expiresAt, $includeDescendants,
        );
    }

    public static function inheritance(Role $role, Role $inherited): void
    {
        app(RoleHierarchy::class)->add($role, $inherited);
    }

    public static function delegation(Model $grantor, Model $grantee, string $permission,
        Unit $unit, DateTimeInterface $expiresAt, ?DateTimeInterface $startsAt = null): int|string
    {
        return app(DelegationService::class)->issue($grantor, $grantee, $permission, $unit, $expiresAt, $startsAt);
    }
}
