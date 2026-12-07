<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\DelegationPolicy;
use Tetranyble\Kinship\Models\Unit;

final class DenyDelegationPolicy implements DelegationPolicy
{
    public function allows(Model $grantor, Model $grantee, string $permission, Unit $scope, DateTimeImmutable $startsAt, DateTimeImmutable $expiresAt): bool
    {
        return false;
    }
}
