<?php

namespace Tetranyble\Kinship\Repositories\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

trait SoftDeletable
{
    private function assertSoftDeletes(Model $model): void
    {
        $this->assertModel($model);
        if (! in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            throw new LogicException('Configured model does not support soft deletes.');
        }
    }

    public function trashed(Model $model): bool
    {
        $this->assertSoftDeletes($model);

        if (! is_callable([$model, 'trashed'])) {
            throw new LogicException('Configured model does not support soft deletes.');
        }

        return (bool) call_user_func([$model, 'trashed']);
    }

    public function restore(Model $model): bool
    {
        $this->assertSoftDeletes($model);

        if (! is_callable([$model, 'restore'])) {
            throw new LogicException('Configured model does not support restoration.');
        }

        return (bool) call_user_func([$model, 'restore']);
    }

    public function forceDelete(Model $model): bool
    {
        $this->assertSoftDeletes($model);

        return (bool) $model->forceDelete();
    }
}
