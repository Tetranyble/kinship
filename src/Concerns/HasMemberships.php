<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Optional organisational relationship helpers for host-owned user models. */
trait HasMemberships
{
    /**
     * Unscoped persistence relation; do not use it for authorization.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, (string) config('kinship.columns.user_foreign_key', 'user_id'));
    }

    /** @return Builder<Membership> */
    public function membershipsInContext(): Builder
    {
        $configuration = app(WorkspaceConfiguration::class);
        $scope = app(AuthorizationContextResolver::class)->resolve($this)->workspaceScope($configuration);
        /** @var Builder<Membership> $query */
        $query = $this->memberships()->getQuery();

        return $scope === null || ! $this->exists
            ? $query->whereRaw('1 = 0')
            : $query->where('workspace_id', $scope);
    }

    /** @return Builder<Membership> */
    public function activeMemberships(): Builder
    {
        $query = $this->membershipsInContext();

        return $query->getModel()->scopeActive($query);
    }

    public function isHeadOf(Unit $unit): bool
    {
        $head = $unit->head();

        return $this->exists && $head !== null && $head->is($this) && $head->getConnection() === $this->getConnection()
            && app(AuthorizationContextResolver::class)->resolve($this)->workspaceScope(app(WorkspaceConfiguration::class)) === $unit->workspace_id;
    }

    /** @return Collection<int, Unit> Substantive leadership only, in the current workspace. */
    public function headedUnits(): Collection
    {
        $ids = $this->activeMemberships()->useWritePdo()->pluck('unit_id')->unique()->all();
        $scope = app(AuthorizationContextResolver::class)->resolve($this)->workspaceScope(app(WorkspaceConfiguration::class));
        if ($scope === null || $ids === []) {
            return collect();
        }

        return Unit::query()->useWritePdo()->where('workspace_id', $scope)->whereKey($ids)->get()
            ->filter(fn (Unit $unit): bool => $this->isHeadOf($unit))->values();
    }

    public function isUnitHead(): bool
    {
        return $this->headedUnits()->isNotEmpty();
    }

    public function primaryMembership(): ?Membership
    {
        return $this->activeMemberships()->where('is_primary', true)->first();
    }
}
