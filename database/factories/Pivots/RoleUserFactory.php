<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Models\Pivots\RoleUser;

/** @extends PivotFactory<RoleUser> */
class RoleUserFactory extends PivotFactory
{
    protected $model = RoleUser::class;

    protected function endpoints(): array
    {
        return ['role', 'user'];
    }
}
