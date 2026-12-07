<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Models\Pivots\GroupRole;

/** @extends PivotFactory<GroupRole> */
class GroupRoleFactory extends PivotFactory
{
    protected $model = GroupRole::class;

    protected function endpoints(): array
    {
        return ['group', 'role'];
    }
}
