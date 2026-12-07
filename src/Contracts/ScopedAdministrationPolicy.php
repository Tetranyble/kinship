<?php

namespace Tetranyble\Kinship\Contracts;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;

interface ScopedAdministrationPolicy
{
    public function allows(Model $actor, Model $subject, Role $role, Unit $scope, string $action,
        bool $includeDescendants, ?DateTimeInterface $startsAt, ?DateTimeInterface $expiresAt): bool;
}
