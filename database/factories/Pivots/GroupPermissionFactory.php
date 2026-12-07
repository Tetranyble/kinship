<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Models\Pivots\GroupPermission;

/** @extends PivotFactory<GroupPermission> */
class GroupPermissionFactory extends PivotFactory
{
    protected $model = GroupPermission::class;

    protected function endpoints(): array
    {
        return ['group', 'permission'];
    }
}
