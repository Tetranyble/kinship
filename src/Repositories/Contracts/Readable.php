<?php

namespace Tetranyble\Kinship\Repositories\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** @template TModel of Model */
interface Readable
{
    /**
     * @return TModel|null
     */
    public function find(int|string $id): ?Model;

    /**
     * @return TModel
     */
    public function findOrFail(int|string $id): Model;

    /**
     * @return TModel|null
     */
    public function findByUuid(string $uuid): ?Model;

    /**
     * @return TModel
     */
    public function findByUuidOrFail(string $uuid): Model;

    /**
     * @param  list<string>  $columns
     * @return TModel|null
     */
    public function findBy(string $column, mixed $value, array $columns = ['*']): ?Model;

    /**
     * @param  list<string>  $columns
     * @return Collection<int, TModel>
     */
    public function all(array $columns = ['*']): Collection;

    /**
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(int $perPage = 15): LengthAwarePaginator;

    public function count(): int;

    /**
     * @param  array<array-key, mixed>  $conditions
     */
    public function exists(array $conditions): bool;

    public function chunk(int $count, \Closure $callback, bool $byId = false): bool;
}
