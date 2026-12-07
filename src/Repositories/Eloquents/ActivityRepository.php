<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Audit\ResourceReference;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Repositories\Contracts\ReadRepository;
use Tetranyble\Kinship\Support\PublicUuid;

/**
 * Append-only read repository. All writes go through AuditLog.
 *
 * @extends ReadRepository<Activity>
 */
class ActivityRepository extends ReadRepository
{
    public function __construct()
    {
        parent::__construct(new Activity);
    }

    /** @internal Called by AuditLog after payload and connection validation. */
    public function append(ActivityOccurred $event, Connection $connection): void
    {
        $attributes = $event->toArray();
        $attributes['changes'] = json_encode($event->changes, JSON_THROW_ON_ERROR);
        $attributes['meta'] = json_encode($event->meta, JSON_THROW_ON_ERROR);
        $connection->table($this->model->getTable())->insert($attributes);
    }

    /**
     * @return Builder<Activity>
     */
    public function forWorkspace(?string $workspace): Builder
    {
        $workspace = ResourceReference::storageWorkspace($workspace);

        return $workspace === null ? $this->query()->whereNull('workspace_id') : $this->query()->where('workspace_id', $workspace);
    }

    /**
     * @return Builder<Activity>
     */
    public function timeline(?string $workspace, string $reference): Builder
    {
        if (! ResourceReference::valid($reference)) {
            throw new \InvalidArgumentException('Invalid activity reference.');
        }

        return $this->forWorkspace($workspace)->where('reference', $reference)->orderByDesc('id');
    }

    public function findByUuidAt(string $uuid, ?string $workspace): ?Model
    {
        if (! PublicUuid::valid($uuid)) {
            return null;
        }

        return $this->forWorkspace($workspace)->where('uuid', $uuid)->first();
    }
}
