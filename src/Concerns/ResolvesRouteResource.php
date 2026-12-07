<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Optional helpers for application-owned RouteResourceResolver implementations. */
trait ResolvesRouteResource
{
    protected function routeIdentifier(Request $request, string $parameter, ?string $key = null): int|string|null
    {
        $value = $request->route($parameter);
        if ($value instanceof Model) {
            if (! $value->exists || $value->getKey() === null) {
                return null;
            }
            $value = $value->getAttribute($key ?? $value->getRouteKeyName());
        }

        return is_int($value) || (is_string($value) && $value !== '' && trim($value) === $value)
            ? $value : null;
    }

    /** The callback must enforce the parent/child and tenant constraints. */
    protected function resolveWithin(Request $request, string $parent, int|string $identifier, callable $resolver, ?string $parentKey = null): ?Model
    {
        $parentIdentifier = $this->routeIdentifier($request, $parent, $parentKey);
        if ($parentIdentifier === null) {
            return null;
        }

        $resource = $resolver($parentIdentifier, $identifier);

        return $resource instanceof Model && $resource->exists && $resource->getKey() !== null ? $resource : null;
    }
}
