<?php

namespace Tetranyble\Kinship\Repositories\Eloquents;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\Group;
use Tetranyble\Kinship\Repositories\Concerns\Searchable;
use Tetranyble\Kinship\Repositories\Concerns\SoftDeletable;
use Tetranyble\Kinship\Repositories\Concerns\WorkspaceScoped;
use Tetranyble\Kinship\Repositories\Contracts\BaseRepository;
use Tetranyble\Kinship\Repositories\Contracts\SearchableRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * @extends BaseRepository<Model&Group>
 *
 * @implements SearchableRepository<Model&Group>
 */
class GroupRepository extends BaseRepository implements SearchableRepository
{
    /** @use Searchable<Model&Group> */
    use Searchable;

    use SoftDeletable;

    /** @use WorkspaceScoped<Model&Group> */
    use WorkspaceScoped;

    public function __construct()
    {
        parent::__construct(new (KinshipModels::group()));
    }

    /**
     * @var list<string>
     */
    protected array $searchableColumns = ['name', 'label', 'description'];

    protected function workspaceColumn(): string
    {
        return app(WorkspaceConfiguration::class)->groupForeignKey();
    }

    public function findByName(string $name, int|string|null $workspace): ?Model
    {
        return $this->forWorkspace($workspace)->where('name', $name)->first();
    }

    /**
     * Match built-in grant SQL, not custom Eloquent relation/global scopes.
     *
     * @return list<string>
     */
    public function effectivePermissionNames(Model $group, string $workspace): array
    {
        $this->assertModel($group);
        $db = $group->getConnection();
        $role = app(RoleRepository::class)->query()->getModel();
        $permission = app(PermissionRepository::class)->query()->getModel();
        $key = fn (string $type): string => (string) config('kinship.columns.'.$type.'_foreign_key', $type.'_id');
        $table = fn (string $name): string => (string) config('kinship.tables.'.$name, $name);
        $direct = $db->table($table('group_permission').' as gp')
            ->join($permission->getTable().' as p', 'p.'.$permission->getKeyName(), '=', 'gp.'.$key('permission'))
            ->where('gp.'.$key('group'), $group->getKey())->whereNull('p.deleted_at')->useWritePdo()->pluck('p.name')->all();
        $ids = $db->table($table('group_role').' as gr')
            ->join($role->getTable().' as r', 'r.'.$role->getKeyName(), '=', 'gr.'.$key('role'))
            ->where('gr.'.$key('group'), $group->getKey())
            ->where('r.'.app(WorkspaceConfiguration::class)->roleForeignKey(), $workspace)
            ->whereNull('r.deleted_at')->useWritePdo()->pluck('r.'.$role->getKeyName())->all();
        $hierarchy = app(RoleHierarchy::class);

        return array_values(array_unique([...$direct, ...$hierarchy->permissionQuery($hierarchy->expand($ids, $workspace), $workspace)->useWritePdo()->pluck('name')->all()]));
    }
}
