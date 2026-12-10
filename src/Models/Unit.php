<?php

namespace Tetranyble\Kinship\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\UnitFactory;
use Tetranyble\Kinship\Leadership\UnitLeadership;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;

/**
 * @property string $slug
 * @property-read Position|null $headPosition
 */
class Unit extends StructureModel
{
    /** @use HasFactory<UnitFactory> */
    use HasFactory;

    protected static function newFactory(): UnitFactory
    {
        return UnitFactory::new();
    }

    protected static function booted(): void
    {
        parent::booted();
        $invalidate = static function (Unit $unit): void {
            app(PermissionCacheInvalidator::class)->invalidateScope((string) $unit->getAttribute('workspace_id'));
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    protected $fillable = ['workspace_id', 'unit_type_id', 'parent_id', 'name', 'slug', 'description'];

    public function getTable(): string
    {
        return (string) config('kinship.tables.units', 'units');
    }

    protected function validateStructure(): void
    {
        $this->relatedInScope(UnitType::class, $this->getAttribute('unit_type_id'));
        $this->walkHierarchy('parent_id');
        if ($this->exists && $this->isDirty('parent_id') && PositionAuthority::enabled()
            && $this->getConnection()->table(config('kinship.tables.position_role', 'position_role'))->where('workspace_id', $this->workspace_id)->where('include_descendants', true)->exists()) {
            throw new \RuntimeException('Remove descendant position role mappings before moving units; reapply after validating the hierarchy.');
        }
    }

    /** @return BelongsTo<UnitType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(UnitType::class, 'unit_type_id');
    }

    /** @return BelongsTo<Unit, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Unit, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<Position, $this> */
    public function positions(): HasMany
    {
        return $this->hasMany(Position::class, 'unit_id');
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'unit_id');
    }

    public function setHeadPosition(?Position $position): void
    {
        app(UnitLeadership::class)->setHeadPosition($this, $position);
    }

    public function headPosition(): ?Position
    {
        return app(UnitLeadership::class)->headPosition($this);
    }

    public function getHeadPositionAttribute(): ?Position
    {
        return $this->headPosition();
    }

    public function headMembership(): ?Membership
    {
        return app(UnitLeadership::class)->headMembership($this);
    }

    public function head(): ?Model
    {
        return app(UnitLeadership::class)->user($this->headMembership());
    }

    public function hasHead(): bool
    {
        return $this->head() !== null;
    }

    public function appointActingHead(Model $user, DateTimeInterface $startsAt, DateTimeInterface $expiresAt): void
    {
        app(UnitLeadership::class)->appointActingHead($this, $user, $startsAt, $expiresAt);
    }

    public function clearActingHead(): void
    {
        app(UnitLeadership::class)->clearActingHead($this);
    }

    public function actingHeadMembership(): ?Membership
    {
        return app(UnitLeadership::class)->actingHeadMembership($this);
    }

    public function actingHead(): ?Model
    {
        return app(UnitLeadership::class)->user($this->actingHeadMembership());
    }

    public function effectiveHead(): ?Model
    {
        return $this->actingHead() ?? $this->head();
    }

    /** @return Collection<int, Unit> */
    public function ancestors(): Collection
    {
        return collect($this->walkHierarchy('parent_id'));
    }

    /** @return Collection<int, Unit> Breadth-first, excluding this unit. */
    public function descendants(): Collection
    {
        $result = collect();
        if (! $this->exists) {
            return $result;
        }
        $seen = [(string) $this->getKey() => true];
        $frontier = [$this->getKey()];
        while ($frontier !== []) {
            $children = app(UnitRepository::class)->query()->where('workspace_id', $this->getAttribute('workspace_id'))
                ->whereIn('parent_id', $frontier)->orderBy('id')->get();
            $frontier = [];
            foreach ($children as $child) {
                $id = $child->getKey();
                if (isset($seen[(string) $id])) {
                    throw new \RuntimeException('Kinship detected a circular organizational hierarchy.');
                }
                $seen[(string) $id] = true;
                $frontier[] = $id;
                $result->push($child);
            }
        }

        return $result;
    }
}
