<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Concerns\ResolvesRouteResource;
use Tetranyble\Kinship\Contracts\RouteResourceResolver;

class NestedRequisitionRouteResolver implements RouteResourceResolver
{
    use ResolvesRouteResource;

    public function resolve(Request $request, Model $actor, string $parameter, int|string $identifier): ?Model
    {
        return $this->resolveWithin($request, 'parentUnit', $identifier, static function ($unit, $child): ?Model {
            if (! ctype_digit((string) $unit) || ! ctype_digit((string) $child)) {
                return null;
            }

            return ProtectedRequisition::query()->where('unit_id', $unit)->find($child);
        }, parentKey: 'id');
    }
}
