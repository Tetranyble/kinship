<?php

namespace Tetranyble\Kinship\Database\Factories;

use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;

/** @extends StructureFactory<Position> */
class PositionFactory extends StructureFactory
{
    protected $model = Position::class;

    public function definition(): array
    {
        return [
            'workspace_id' => fn () => $this->scope(null),
            'unit_id' => fn (array $attributes) => Unit::factory()->forWorkspace($attributes['workspace_id'])->create()->getKey(),
        ] + $this->namedAttributes();
    }

    public function forUnit(Unit $unit): static
    {
        return $this->state(['workspace_id' => $unit->workspace_id, 'unit_id' => $unit->getKey()]);
    }
}
