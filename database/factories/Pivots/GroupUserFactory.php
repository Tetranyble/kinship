<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Models\Pivots\GroupUser;

/** @extends PivotFactory<GroupUser> */
class GroupUserFactory extends PivotFactory
{
    protected $model = GroupUser::class;

    protected function endpoints(): array
    {
        return ['group', 'user'];
    }
}
