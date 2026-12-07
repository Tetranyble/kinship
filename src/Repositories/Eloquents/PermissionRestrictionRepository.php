<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Tetranyble\Kinship\Models\PermissionRestriction;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Support\KinshipModels;

/** @extends BaseRepository<PermissionRestriction> */
class PermissionRestrictionRepository extends BaseRepository
{
    /** @use WorkspaceScoped<PermissionRestriction> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new PermissionRestriction);
    }

    protected function workspaceColumn(): string
    {
        return 'workspace_id';
    }

    public function rows(Model $subject, string $workspace): Builder
    {
        $class = KinshipModels::permission();
        $p = new $class;
        if ($p->getConnection() !== $this->model->getConnection()) {
            throw new \RuntimeException('Permission restrictions require the permission database connection.');
        }

        return $this->model->getConnection()->table($this->model->getTable().' as restriction')
            ->join($p->getTable().' as permission', 'permission.'.$p->getKeyName(), '=', 'restriction.'.PermissionRestriction::permissionColumn())
            ->whereNull('permission.deleted_at')->where('restriction.workspace_id', $workspace)
            ->where('restriction.'.PermissionRestriction::userColumn(), $subject->getKey())
            ->where(fn ($q) => $q->whereNull('restriction.expires_at')->orWhere('restriction.expires_at', '>', now()->utc()->format('Y-m-d H:i:s')))
            ->selectRaw("permission.name as name, restriction.unit_id as unit_id, restriction.starts_at as starts_at, restriction.expires_at as expires_at, 'deny' as effect");
    }

    /**
     * Permanent administration cannot rely on authority that is subject to a current or future restriction.
     *
     * @return list<string>
     */
    public function restrictedNames(Model $subject, string $workspace, int|string|null $unit = null, bool $allUnits = true, bool $currentOnly = false): array
    {
        if (! config('kinship.organization.position_authorization', false)) {
            return [];
        }
        $query = $this->rows($subject, $workspace);
        if (! $allUnits) {
            $query->where(fn ($q) => $q->whereNull('restriction.unit_id')->orWhere('restriction.unit_id', $unit));
        }
        if ($currentOnly) {
            $query->where('restriction.starts_at', '<=', now()->utc()->format('Y-m-d H:i:s'));
        }

        return $query->useWritePdo()->distinct()->pluck('name')->all();
    }
}
