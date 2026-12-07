<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;
use Tetranyble\Kinship\Support\WorkspaceIsolation;

/** @template TModel of Pivot @extends Factory<TModel> */
abstract class PivotFactory extends Factory
{
    /** @return list<string> */
    abstract protected function endpoints(): array;

    public function definition(): array
    {
        $attributes = ['created_at' => now(), 'updated_at' => now()];
        foreach ($this->endpoints() as $endpoint) {
            $attributes[$this->column($endpoint)] = null;
        }

        return $attributes;
    }

    protected function column(string $endpoint): string
    {
        return (string) config("kinship.columns.{$endpoint}_foreign_key", "{$endpoint}_id");
    }

    protected function endpoint(string $name, Model $model): static
    {
        if (! in_array($name, $this->endpoints(), true)) {
            throw new RuntimeException("This Kinship pivot does not have a {$name} endpoint.");
        }
        $class = $this->endpointClass($name);
        if (! $model instanceof $class || ! $model->exists || $model->getKey() === null) {
            throw new RuntimeException("Provide a persisted configured Kinship {$name} model.");
        }

        return $this->state([$this->column($name) => $model->getKey()]);
    }

    public function forUser(Model $user): static
    {
        return $this->endpoint('user', $user);
    }

    public function forGroup(Model $group): static
    {
        return $this->endpoint('group', $group);
    }

    public function forRole(Model $role): static
    {
        return $this->endpoint('role', $role);
    }

    public function forPermission(Model $permission): static
    {
        return $this->endpoint('permission', $permission);
    }

    private function endpointClass(string $name): string
    {
        return match ($name) {
            'user' => KinshipModels::user(),
            'role' => KinshipModels::role(),
            'permission' => KinshipModels::permission(),
            'group' => KinshipModels::group(),
            default => throw new RuntimeException('Unknown Kinship pivot endpoint.'),
        };
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Pivot $pivot): void {
            $models = [];
            foreach ($this->endpoints() as $endpoint) {
                $class = $this->endpointClass($endpoint);
                $id = $pivot->getAttribute($this->column($endpoint));
                $model = $id === null ? null : $class::query()->find($id);
                if (! $model instanceof Model || $model->getConnection() !== $pivot->getConnection()) {
                    throw new RuntimeException("Provide a live {$endpoint} on the Kinship pivot connection.");
                }
                $models[$endpoint] = $model;
            }
            $workspaces = app(WorkspaceConfiguration::class);
            $isolation = app(WorkspaceIsolation::class);
            if (isset($models['role'], $models['group'])) {
                $isolation->assertModelsShareScope($models['role'], $models['group'], 'fixture group role assignment');
            }
            if (isset($models['user'])) {
                $scope = app(AuthorizationContextResolver::class)->resolve($models['user'])->workspaceScope($workspaces);
                if ($scope === null) {
                    throw new RuntimeException('Cannot resolve the fixture user workspace.');
                }
                foreach (['role', 'group'] as $name) {
                    if (isset($models[$name]) && $isolation->scopeOf($models[$name]) !== $scope) {
                        throw new RuntimeException('Kinship rejected a cross-workspace fixture assignment.');
                    }
                }
                if (isset($models['permission'])) {
                    $key = $workspaces->roleForeignKey();
                    $provided = $pivot->getAttribute($key);
                    if ($provided !== null && (string) $provided !== $scope) {
                        throw new RuntimeException('Kinship rejected a cross-workspace direct permission fixture.');
                    }
                    $pivot->setAttribute($key, $scope);
                }
            }
        });
    }
}
