<?php

namespace Tetranyble\Kinship\Repositories\Contracts;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;

/**
 * @template TModel of Model
 *
 * @extends Readable<TModel>
 */
interface Persistence extends Readable
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return TModel
     */
    public function create(array $attributes): Model;

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Model $model, array $attributes): Model;

    public function delete(Model $model): bool;

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $exists
     * @return TModel
     */
    public function findOrCreate(array $exists, array $attributes = []): Model;

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     * @return TModel
     */
    public function updateOrCreate(array $attributes, array $values = []): Model;

    public function fresh(Model $model): ?Model;

    public function refresh(Model $model): Model;

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     * @return TModel
     */
    public function firstOrNew(array $attributes, array $values = []): Model;

    /**
     * @template TResult
     *
     * @param  callable(Connection): TResult  $callback
     * @return TResult
     */
    public function transaction(callable $callback, int $attempts = 1): mixed;
}
