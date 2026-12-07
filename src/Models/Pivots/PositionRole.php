<?php

namespace Tetranyble\Kinship\Models\Pivots;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\Pivot;
use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Database\Factories\Pivots\PositionRoleFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\PositionRoleChanged;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * Position-to-role link, with transactional validation for ordinary model mutations.
 *
 * @property string $workspace_id
 * @property int|string $position_id
 * @property bool $include_descendants
 */
final class PositionRole extends Pivot
{
    /** @use HasFactory<PositionRoleFactory> */
    use HasFactory;

    protected static function newFactory(): PositionRoleFactory
    {
        return PositionRoleFactory::new();
    }

    public $incrementing = true;

    /**
     * @var array<string, mixed>
     */
    protected $casts = ['include_descendants' => 'boolean'];

    protected $attributes = ['include_descendants' => false];

    public function getTable(): string
    {
        return $this->table ?? (string) config('kinship.tables.position_role', 'position_role');
    }

    public function getConnectionName()
    {
        return parent::getConnectionName() ?? (new (KinshipModels::role()))->getConnectionName();
    }

    public static function roleColumn(): string
    {
        return (string) config('kinship.columns.role_foreign_key', 'role_id');
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function save(array $options = [])
    {
        if (! PositionAuthority::enabled()) {
            throw new RuntimeException('Kinship position authorization is disabled.');
        }
        $db = $this->getConnection();

        return $db->transaction(function () use ($db, $options) {
            PositionAuthority::lock($db);
            $position = $this->lockPosition();
            if ($this->exists && $this->isDirty(['position_id', self::roleColumn(), 'workspace_id'])) {
                throw new RuntimeException('Position role identity is immutable.');
            }
            $role = app(RoleRepository::class)->query()->where(app(WorkspaceConfiguration::class)->roleForeignKey(), $position->workspace_id)
                ->whereKey($this->getAttribute(self::roleColumn()))->lockForUpdate()->first();
            if ($role === null || $role->getConnection() !== $db) {
                throw new RuntimeException('Position role requires a live role in its workspace.');
            }
            $hierarchy = app(RoleHierarchy::class);
            $names = $hierarchy->permissionQuery($hierarchy->expand([$role->getKey()], $position->workspace_id), $position->workspace_id)->pluck('name')->all();
            if (array_intersect(array_map('strtolower', $names), array_map('strtolower', ControlPermissions::reserved())) !== []) {
                throw new RuntimeException('Positions cannot grant reserved control permissions.');
            }
            $changed = ! $this->exists || $this->isDirty('include_descendants');
            if (! parent::save($options)) {
                return false;
            }
            if ($changed) {
                $users = $position->memberships()->where('status', 'active')->pluck(config('kinship.columns.user_foreign_key', 'user_id'))->unique()->all();
                PositionAuthority::assertCompatible($db, $position->workspace_id, $users);
                $this->changed('assigned');
            }

            return true;
        });
    }

    public function delete()
    {
        return $this->getConnection()->transaction(function () {
            PositionAuthority::lock($this->getConnection());
            $this->lockPosition();
            $deleted = parent::delete();
            if ($deleted) {
                $this->changed('revoked');
            }

            return $deleted;
        });
    }

    private function lockPosition(): Position
    {
        $position = app(PositionRepository::class)->query()->whereKey($this->position_id)->lockForUpdate()->first();
        if (! $position instanceof Position || $position->getConnection() !== $this->getConnection()
            || ($this->workspace_id !== null && $this->workspace_id !== $position->workspace_id)) {
            throw new RuntimeException('Position role requires a live position in its workspace.');
        }
        $this->workspace_id = $position->workspace_id;

        return $position;
    }

    private function changed(string $operation): void
    {
        app(PermissionCacheInvalidator::class)->invalidateScope($this->workspace_id);
        DispatchAfterCommit::event($this->getConnection(), new PositionRoleChanged($this->position_id, $this->getAttribute(self::roleColumn()), $this->workspace_id, (bool) $this->include_descendants, $operation));
    }
}
