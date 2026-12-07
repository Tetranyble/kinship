<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\SoftDeletable;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;
use Tetranyble\Kinship\Support\KinshipModels;

/**
 * @extends BaseRepository<Permission>
 *
 * @implements SearchableRepository<Permission>
 */
class PermissionRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<Permission> */
    use Searchable;

    use SoftDeletable;

    public function __construct()
    {
        parent::__construct(new (KinshipModels::permission()));
    }

    /**
     * @var list<string>
     */
    protected array $searchableColumns = ['name', 'label', 'group'];

    public function findByName(string $name): ?Model
    {
        return $this->query()->where('name', $name)->first();
    }
}
