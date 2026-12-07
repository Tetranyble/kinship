<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\Membership;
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

    public function primaryMembership(): ?Membership
    {
        return $this->activeMemberships()->where('is_primary', true)->first();
    }
}
