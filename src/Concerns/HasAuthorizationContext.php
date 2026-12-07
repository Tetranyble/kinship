<?php

namespace Tetranyble\Kinship\Concerns;

use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

/** Default resource adapter for Eloquent models implementing AuthorizableResource. */
trait HasAuthorizationContext
{
    public function authorizationContext(): ?ResourceAuthorizationContext
    {
        $scope = $this->authorizationScope();

        return $scope === null ? null : new ResourceAuthorizationContext($scope, $this->authorizationActors());
    }

    public function authorizationScope(): ?Unit
    {
        if (! $this->relationLoaded('unit') && ! $this->isRelation('unit')) {
            return null;
        }
        $unit = $this->getRelationValue('unit');

        return $unit instanceof Unit ? $unit : null;
    }

    /** @return array<string, int|string|list<int|string>|null> */
    public function authorizationActors(): array
    {
        return [];
    }
}
