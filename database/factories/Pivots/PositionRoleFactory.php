<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Models\Pivots\PositionRole;
use Tetranyble\Kinship\Models\Position;

/** @extends Factory<PositionRole> */
class PositionRoleFactory extends Factory
{
    protected $model = PositionRole::class;

    public function definition(): array
    {
        return ['position_id' => null, PositionRole::roleColumn() => null, 'include_descendants' => false];
    }

    public function forPosition(Position $position): static
    {
        return $this->state(['position_id' => $position->getKey(), 'workspace_id' => $position->workspace_id]);
    }

    public function forRole(Model $role): static
    {
        return $this->state([PositionRole::roleColumn() => $role->getKey()]);
    }

    public function includeDescendants(bool $value = true): static
    {
        return $this->state(['include_descendants' => $value]);
    }
}
