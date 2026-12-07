<?php

namespace Tetranyble\Kinship\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tetranyble\Kinship\Database\Factories\UnitTypeFactory;

class UnitType extends StructureModel
{
    /** @use HasFactory<UnitTypeFactory> */
    use HasFactory;

    protected static function newFactory(): UnitTypeFactory
    {
        return UnitTypeFactory::new();
    }

    protected $fillable = ['workspace_id', 'name', 'slug', 'description'];

    public function getTable(): string
    {
        return (string) config('kinship.tables.unit_types', 'unit_types');
    }

    /** @return HasMany<Unit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(Unit::class, 'unit_type_id');
    }
}
