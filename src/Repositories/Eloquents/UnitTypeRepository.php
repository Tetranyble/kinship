<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;

/**
 * @extends BaseRepository<UnitType>
 *
 * @implements SearchableRepository<UnitType>
 */
class UnitTypeRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<UnitType> */
    use Searchable;

    /** @use WorkspaceScoped<UnitType> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new UnitType);
    }

    /**
     * @var list<string>
     */
    protected array $searchableColumns = ['name', 'slug', 'description'];

    protected function workspaceColumn(): string
    {
        return 'workspace_id';
    }
}
