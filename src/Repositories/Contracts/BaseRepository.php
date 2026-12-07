<?php

namespace Tetranyble\Kinship\Repositories\Contracts;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * @template TModel of Model
 *
 * @extends ReadRepository<TModel>
 *
 * @implements Persistence<TModel>
 */
abstract class BaseRepository extends ReadRepository implements Persistence
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function create(array $attributes): Model
    {
        return $this->query()->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $model, array $attributes): Model
    {
        $this->assertModel($model);
        if (! $model->update($attributes)) {
            throw new RuntimeException('Kinship repository update was rejected.');
        }

        return $model;
    }

    public function delete(Model $model): bool
    {
        $this->assertModel($model);

        return (bool) $model->delete();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $exists
     * @return TModel
     */
    public function findOrCreate(array $exists, array $attributes = []): Model
    {
        return $this->query()->firstOrCreate($exists, $attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     * @return TModel
     */
    public function updateOrCreate(array $attributes, array $values = []): Model
    {
        return $this->query()->updateOrCreate($attributes, $values);
    }

    public function fresh(Model $model): ?Model
    {
        $this->assertModel($model);

        return $model->fresh();
    }

    public function refresh(Model $model): Model
    {
        $this->assertModel($model);

        return $model->refresh();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     * @return TModel
     */
    public function firstOrNew(array $attributes, array $values = []): Model
    {
        return $this->query()->firstOrNew($attributes, $values);
    }

    /**
     * @template TResult
     *
     * @param  callable(Connection): TResult  $callback
     * @return TResult
     */
    public function transaction(callable $callback, int $attempts = 1): mixed
    {
        return $this->model->getConnection()->transaction(
            fn (Connection $connection) => $callback($connection),
            $attempts,
        );
    }
}
