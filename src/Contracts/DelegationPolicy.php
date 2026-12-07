<?php

namespace Tetranyble\Kinship\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Models\Unit;

/** Optional host policy for issuance-time restrictions and segregation of duties. */
interface DelegationPolicy
{
    public function allows(
        Model $grantor,
        Model $grantee,
        string $permission,
        Unit $scope,
        DateTimeImmutable $startsAt,
        DateTimeImmutable $expiresAt,
    ): bool;
}
