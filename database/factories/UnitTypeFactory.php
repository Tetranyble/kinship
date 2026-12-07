<?php

namespace Tetranyble\Kinship\Database\Factories;

use Tetranyble\Kinship\Models\UnitType;

/** @extends StructureFactory<UnitType> */
class UnitTypeFactory extends StructureFactory
{
    protected $model = UnitType::class;

    public function definition(): array
    {
        return ['workspace_id' => fn () => $this->scope(null)] + $this->namedAttributes();
    }

    public function branch(): static
    {
        return $this->state(['name' => 'Branch', 'slug' => 'branch']);
    }

    public function department(): static
    {
        return $this->state(['name' => 'Department', 'slug' => 'department']);
    }

    public function division(): static
    {
        return $this->state(['name' => 'Division', 'slug' => 'division']);
    }
}
