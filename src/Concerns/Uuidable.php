<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Support\PublicUuid;

trait Uuidable
{
    public function initializeUuidable(): void
    {
        $this->mergeFillable(['uuid']);
    }

    protected static function bootUuidable(): void
    {
        static::creating(function (Model $model) {
            $uuid = $model->getAttribute('uuid') ?? (string) str()->ulid();
            PublicUuid::validate($uuid);
            $model->setAttribute('uuid', $uuid);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('uuid')) {
                PublicUuid::validate($model->getAttribute('uuid'));
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
