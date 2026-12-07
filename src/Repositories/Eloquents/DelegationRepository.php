<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Tetranyble\Kinship\Support\PublicUuid;

/** Service-managed relationship records; mutations belong to DelegationService. */
class DelegationRepository
{
    public function query(Connection $connection): Builder
    {
        return $connection->table((string) config('kinship.tables.delegations', 'delegations'));
    }

    public function forGrantor(Model $grantor, string $workspace): Builder
    {
        return $this->query($grantor->getConnection())
            ->where('workspace_id', $workspace)->where('grantor_id', $grantor->getKey());
    }

    public function findByUuid(Model $grantor, string $workspace, string $uuid): ?object
    {
        if (! $grantor->exists || $grantor->getKey() === null || ! PublicUuid::valid($uuid)) {
            return null;
        }

        return $this->forGrantor($grantor, $workspace)->where('uuid', $uuid)->first();
    }
}
