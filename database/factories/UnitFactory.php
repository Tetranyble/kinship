<?php

namespace Tetranyble\Kinship\Database\Factories;

use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;

/** @extends StructureFactory<Unit> */
class UnitFactory extends StructureFactory
{
    protected $model = Unit::class;

    public function definition(): array
    {
        return [
            'workspace_id' => fn () => $this->scope(null),
            'unit_type_id' => fn (array $attributes) => UnitType::factory()->forWorkspace($attributes['workspace_id'])->create()->getKey(),
            'parent_id' => null,
        ] + $this->namedAttributes();
    }

    public function root(): static
    {
        return $this->state(['parent_id' => null]);
    }

    public function childOf(Unit $parent): static
    {
        return $this->state(['workspace_id' => $parent->workspace_id, 'parent_id' => $parent->getKey(), 'unit_type_id' => $parent->unit_type_id]);
    }

    public function ofType(UnitType $type): static
    {
        return $this->state(['workspace_id' => $type->workspace_id, 'unit_type_id' => $type->getKey()]);
    }
}
