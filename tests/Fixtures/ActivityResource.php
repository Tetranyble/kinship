<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Concerns\LogsAuditChanges;
use Tetranyble\Kinship\Contracts\Auditable;

/** Ordinary domain model, intentionally without any Kinship authorization traits. */
class ActivityResource extends Model implements Auditable
{
    use LogsAuditChanges;

    public $timestamps = false;

    protected $fillable = ['workspace_id', 'title', 'secret'];

    public function auditAttributes(): array
    {
        return ['title'];
    }
}
