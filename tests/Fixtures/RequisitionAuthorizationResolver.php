<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\ResourceAuthorizationResolver;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

class RequisitionAuthorizationResolver implements ResourceAuthorizationResolver
{
    public function resolve(Model $resource): ?ResourceAuthorizationContext
    {
        if (! $resource instanceof ProtectedRequisition) {
            return null;
        }

        $unit = Unit::query()->find($resource->getAttribute('unit_id'));
        if (! $unit instanceof Unit) {
            return null;
        }

        $requester = $resource->getAttribute('requested_by');

        return new ResourceAuthorizationContext($unit, is_int($requester) || is_string($requester)
            ? ['requested' => $requester]
            : []);
    }
}
