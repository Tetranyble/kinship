<?php

namespace Tetranyble\Kinship\Repositories\Contracts;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Tetranyble\Kinship\Support\PublicUuid;

/**
 * Trusted internal data access. No implicit HTTP authorization or tenant guessing.
 *
 * @template TModel of Model
 *
 * @implements Readable<TModel>
 */
abstract class ReadRepository implements Readable
{
    /** @param TModel $model */
    public function __construct(protected Model $model) {}

    /** @return Builder<TModel> Fresh Eloquent escape hatch; callers own scoping. */
    public function query(): Builder
    {
        return $this->model->newQuery();
    }

    /**
     * @return TModel|null
     */
    public function find(int|string $id): ?Model
    {
        return $this->query()->find($id);
    }

    /**
     * @return TModel
     */
    public function findOrFail(int|string $id): Model
    {
        return $this->query()->findOrFail($id);
    }

    /**
     * @param  list<string>  $columns
     * @return TModel|null
     */
    public function findBy(string $column, mixed $value, array $columns = ['*']): ?Model
    {
        return $this->query()->where($column, $value)->first($columns);
    }

    /**
     * @return TModel|null
     */
    public function findByUuid(string $uuid): ?Model
    {
        if (! PublicUuid::valid($uuid)) {
            return null;
        }

        return $this->findBy('uuid', $uuid);
    }

    /**
     * @return TModel
     */
    public function findByUuidOrFail(string $uuid): Model
    {
        return $this->findByUuid($uuid) ?? throw (new ModelNotFoundException)->setModel(get_class($this->model), [$uuid]);
    }

    /**
     * @param  list<string>  $columns
     * @return Collection<int, TModel>
     */
    public function all(array $columns = ['*']): Collection
    {
        return $this->query()->get($columns);
    }

    /**
     * @return LengthAwarePaginator<int, TModel>
     */
    public function paginate(int $perPage = 15): LengthAwarePaginator
    {
        return $this->query()->orderBy($this->model->getQualifiedKeyName())->paginate($perPage);
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    /**
     * @param  array<array-key, mixed>  $conditions
     */
    public function exists(array $conditions): bool
    {
        return $this->query()->where($conditions)->exists();
    }

    public function chunk(int $count, \Closure $callback, bool $byId = false): bool
    {
        return $byId ? $this->query()->chunkById($count, $callback) : $this->query()->orderBy($this->model->getQualifiedKeyName())->chunk($count, $callback);
    }

    protected function assertModel(Model $model): void
    {
        if (! is_a($model, get_class($this->model)) || $model->getConnection() !== $this->model->getConnection() || $model->getTable() !== $this->model->getTable()) {
            throw new InvalidArgumentException('Model does not belong to this Kinship repository.');
        }
    }
}
