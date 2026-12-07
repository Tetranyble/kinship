<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Models\Pivots\PermissionRole;

/** @extends PivotFactory<PermissionRole> */
class PermissionRoleFactory extends PivotFactory
{
    protected $model = PermissionRole::class;

    protected function endpoints(): array
    {
        return ['permission', 'role'];
    }
}
