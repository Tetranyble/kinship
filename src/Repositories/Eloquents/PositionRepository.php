<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;

/**
 * @extends BaseRepository<Position>
 *
 * @implements SearchableRepository<Position>
 */
class PositionRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<Position> */
    use Searchable;

    /** @use WorkspaceScoped<Position> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new Position);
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
