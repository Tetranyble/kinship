<?php

namespace Tetranyble\Kinship\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Contracts\RouteResourceResolver;

/** Locate a resource without replacing the original route parameter. */
final class RouteResourceLocator
{
    public function resolve(Request $request, Model $actor, string $parameter, ?string $alias = null): ?Model
    {
        $value = $request->route($parameter);
        $entries = config('kinship.middleware.route_resources', []);
        $name = $alias ?? $parameter;

        // Unconfigured bound resources retain the original zero-query behavior.
        if (! is_array($entries)) {
            return null;
        }
        if (array_key_exists($name, $entries)) {
            $entry = $entries[$name];
        } elseif ($alias !== null && $this->modelClass($alias)) {
            // Explicit server-declared model class: no global mapping required.
            $entry = $alias;
        } else {
            return $alias === null && $value instanceof Model ? $this->persisted($value) : null;
        }

        if (is_string($entry) && is_a($entry, RouteResourceResolver::class, true)) {
            // Bound resources must pass the same custom lookup, not bypass its constraints.
            $identifier = $value instanceof Model
                ? $this->persisted($value)?->getAttribute($value->getRouteKeyName()) : $value;
            if (! $this->identifier($identifier)) {
                return null;
            }
            $resource = $this->persisted(app($entry)->resolve($request, $actor, $parameter, $identifier));

            return $value instanceof Model && ! $this->sameModel($value, $resource) ? null : $resource;
        }

        $modelClass = is_array($entry) ? ($entry['model'] ?? null) : $entry;
        $key = is_array($entry) ? ($entry['key'] ?? null) : null;
        if (! $this->modelClass($modelClass) || ! $this->validKey($key)) {
            return null;
        }

        if (is_array($entry) && array_key_exists('parent', $entry)) {
            return $this->nested($request, $parameter, $value, $modelClass, $key, $entry['parent']);
        }

        return $this->direct($value, $modelClass, $key);
    }

    private function direct(mixed $value, string $modelClass, ?string $key): ?Model
    {
        if ($value instanceof Model) {
            return $value instanceof $modelClass ? $this->persisted($value) : null;
        }
        $model = app($modelClass);
        $key ??= $model->getRouteKeyName();
        if (! $this->validIdentifier($model, $key, $value)) {
            return null;
        }
        $resource = $model->resolveRouteBinding($value, $key);

        return $this->matched($resource, $modelClass, $key, $value);
    }

    private function nested(Request $request, string $parameter, mixed $value, string $modelClass, ?string $key, mixed $parent): ?Model
    {
        if (! is_array($parent)) {
            return null;
        }
        $parentClass = $parent['model'] ?? null;
        $parentKey = $parent['key'] ?? null;
        $parentParameter = $parent['parameter'] ?? null;
        $relationship = $parent['relationship'] ?? null;
        if (! $this->modelClass($parentClass) || ! $this->validKey($parentKey)
            || ! is_string($parentParameter) || $parentParameter === '' || $parentParameter === $parameter
            || ! is_string($relationship) || ! $this->validKey($relationship)) {
            return null;
        }
        $owner = $this->direct($request->route($parentParameter), $parentClass, $parentKey);
        if ($owner === null || ! $owner->isRelation($relationship)) {
            return null;
        }
        $relation = $owner->{$relationship}();
        if (! $relation instanceof Relation || ! ($relation->getRelated() instanceof $modelClass)) {
            return null;
        }
        $model = $relation->getRelated();
        $key ??= $model->getRouteKeyName();
        if ($value instanceof Model && (! ($value instanceof $modelClass) || $this->persisted($value) === null)) {
            return null;
        }
        $identifier = $value instanceof Model ? $value->getAttribute($key) : $value;
        if (! $this->validIdentifier($model, $key, $identifier)) {
            return null;
        }
        // Revalidate even bound children against the actual parent relationship.
        $resource = $this->matched($relation->where($model->qualifyColumn($key), $identifier)->first(), $modelClass, $key, $identifier);

        return $value instanceof Model && ! $this->sameModel($value, $resource) ? null : $resource;
    }

    private function matched(mixed $resource, string $modelClass, string $key, int|string $value): ?Model
    {
        if (! ($resource instanceof $modelClass)) {
            return null;
        }
        $resolved = $resource->getAttribute($key);

        return $this->identifier($resolved) && (string) $resolved === (string) $value ? $this->persisted($resource) : null;
    }

    private function sameModel(Model $bound, ?Model $resolved): bool
    {
        return $resolved !== null && $resolved instanceof $bound && $bound->is($resolved);
    }

    private function modelClass(mixed $class): bool
    {
        return is_string($class) && is_a($class, Model::class, true);
    }

    private function validKey(mixed $key): bool
    {
        return $key === null || (is_string($key) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) === 1);
    }

    private function validIdentifier(Model $model, string $key, mixed $value): bool
    {
        return $this->validKey($key) && $this->identifier($value)
            && ! ($key === $model->getKeyName() && in_array($model->getKeyType(), ['int', 'integer'], true)
                && filter_var($value, FILTER_VALIDATE_INT) === false);
    }

    private function identifier(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && $value !== '' && trim($value) === $value);
    }

    private function persisted(?Model $model): ?Model
    {
        return $model !== null && $model->exists && $model->getKey() !== null ? $model : null;
    }
}
