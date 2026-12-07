<?php

namespace Tetranyble\Kinship\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\PositionFactory;
use Tetranyble\Kinship\Models\Pivots\PositionRole;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Positions\PositionRoles;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;

/**
 * @property int|string $unit_id
 */
class Position extends StructureModel
{
    /** @use HasFactory<PositionFactory> */
    use HasFactory;

    protected static function newFactory(): PositionFactory
    {
        return PositionFactory::new();
    }

    protected static function booted(): void
    {
        parent::booted();
        static::deleted(function (self $position): void {
            if (PositionAuthority::enabled()) {
                app(PermissionCacheInvalidator::class)->invalidateScope($position->workspace_id);
            }
        });
    }

    protected $fillable = ['workspace_id', 'unit_id', 'name', 'slug', 'description'];

    public function getTable(): string
    {
        return (string) config('kinship.tables.positions', 'positions');
    }

    protected function validateStructure(): void
    {
        $this->relatedInScope(Unit::class, $this->getAttribute('unit_id'));
        if ($this->exists && $this->isDirty('unit_id')) {
            throw new RuntimeException('Kinship positions cannot move between units. Create a new position instead.');
        }
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return HasMany<Membership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'position_id');
    }

    /**
     * Read-only relationship for inspection. Use assignRole/removeRoles to mutate.
     *
     * @return BelongsToMany<Role, $this, PositionRole>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(KinshipModels::role(), config('kinship.tables.position_role', 'position_role'), 'position_id', PositionRole::roleColumn())
            ->using(PositionRole::class)->withPivot(['id', 'workspace_id', 'include_descendants'])->withTimestamps()->wherePivot('workspace_id', $this->workspace_id);
    }

    public function hasRole(string $role): bool
    {
        return $this->roles()->where('name', $role)->get()->contains(fn ($model) => $model->name === $role);
    }

    /**
     * Effective permission names of this position template, not a user's authorization.
     *
     * @return Collection<int, string>
     */
    public function getAllPermissions(): Collection
    {
        if (! PositionAuthority::enabled() || ! $this->exists) {
            return collect();
        }
        $roleIds = $this->roles()->useWritePdo()->get()->modelKeys();
        $hierarchy = app(RoleHierarchy::class);
        $reserved = array_map('strtolower', ControlPermissions::reserved());

        return $hierarchy->permissionQuery($hierarchy->expand($roleIds, $this->workspace_id), $this->workspace_id)
            ->useWritePdo()->distinct()->pluck('name')->reject(fn ($name) => in_array(strtolower($name), $reserved, true))->values();
    }

    public function assignRole(Model|string $role, bool $includeDescendants = false): static
    {
        app(PositionRoles::class)->mutate($this, $role, true, $includeDescendants);
        $this->unsetRelation('roles');

        return $this;
    }

    public function assignRoles(Model|string ...$roles): static
    {
        $this->getConnection()->transaction(function () use ($roles): void {
            foreach ($roles as $role) {
                $name = $role instanceof Model ? $role->getAttribute('name') : $role;
                $current = $this->roles()->where('name', $name)->first();
                $this->assignRole($role, (bool) ($current?->pivot->include_descendants ?? false));
            }
        });

        return $this;
    }

    public function removeRoles(Model|string ...$roles): static
    {
        $this->getConnection()->transaction(function () use ($roles): void {
            foreach ($roles as $role) {
                app(PositionRoles::class)->mutate($this, $role, false);
            }
        });
        $this->unsetRelation('roles');

        return $this;
    }

    /**
     * @param  list<Model|string>  $roles
     */
    public function syncRoles(array $roles): static
    {
        $this->getConnection()->transaction(function () use ($roles): void {
            PositionAuthority::lock($this->getConnection());
            $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $names = array_map(fn ($role) => $role instanceof Model ? $role->getAttribute('name') : $role, $roles);
            foreach ($this->roles()->get() as $current) {
                if (! in_array($current->name, $names, true)) {
                    $this->removeRoles($current);
                }
            }
            foreach ($roles as $role) {
                $name = $role instanceof Model ? $role->getAttribute('name') : $role;
                $current = $this->roles()->where('name', $name)->first();
                $this->assignRole($role, (bool) ($current?->pivot->include_descendants ?? false));
            }
        });

        return $this;
    }
}
