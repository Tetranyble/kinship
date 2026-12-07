<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Builder;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;

/**
 * @extends BaseRepository<Unit>
 *
 * @implements SearchableRepository<Unit>
 */
class UnitRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<Unit> */
    use Searchable;

    /** @use WorkspaceScoped<Unit> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new Unit);
    }

    /**
     * @var list<string>
     */
    protected array $searchableColumns = ['name', 'slug', 'description'];

    protected function workspaceColumn(): string
    {
        return 'workspace_id';
    }

    /**
     * @return Builder<Unit>
     */
    public function childrenOf(Unit $unit): Builder
    {
        return $this->query()->where('workspace_id', $unit->workspace_id)->where('parent_id', $unit->getKey());
    }
}
