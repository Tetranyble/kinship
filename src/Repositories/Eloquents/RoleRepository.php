<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\SoftDeletable;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * @extends BaseRepository<Role>
 *
 * @implements SearchableRepository<Role>
 */
class RoleRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<Role> */
    use Searchable;

    use SoftDeletable;

    /** @use WorkspaceScoped<Role> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new (KinshipModels::role()));
    }

    /**
     * @var list<string>
     */
    protected array $searchableColumns = ['name', 'label', 'description'];

    protected function workspaceColumn(): string
    {
        return app(WorkspaceConfiguration::class)->roleForeignKey();
    }

    public function findByName(string $name, int|string|null $workspace): ?Model
    {
        return $this->forWorkspace($workspace)->where('name', $name)->first();
    }

    public function attachPermission(Role $role, Permission $permission): Role
    {
        $this->assertModel($role);
        $role->givePermissionTo($permission);

        return $role;
    }

    public function detachPermission(Role $role, Permission $permission): Role
    {
        $this->assertModel($role);
        $role->revokePermissionTo($permission);

        return $role;
    }
}
