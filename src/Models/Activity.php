<?php

namespace Tetranyble\Kinship\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Tetranyble\Kinship\Database\Factories\ActivityFactory;
use Tetranyble\Kinship\Support\KinshipModels;

/** Read model for the append-only activity store. Use AuditLog to append. */
class Activity extends Model
{
    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    protected static function newFactory(): ActivityFactory
    {
        return ActivityFactory::new();
    }

    public $timestamps = false;

    protected $guarded = ['*'];

    /**
     * @var array<string, mixed>
     */
    protected $casts = [
        'changes' => 'array',
        'meta' => 'array',
        'occurred_at' => 'immutable_datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function getTable(): string
    {
        return (string) config('kinship.tables.activities', 'activities');
    }

    public function getConnectionName()
    {
        $role = KinshipModels::role();

        return parent::getConnectionName() ?? (new $role)->getConnectionName();
    }

    protected static function booted(): void
    {
        static::saving(static function (): never {
            throw new LogicException('Activity records are append-only. Use AuditLog to record events.');
        });
        static::deleting(static function (): never {
            throw new LogicException('Activity records are append-only.');
        });
    }
}
