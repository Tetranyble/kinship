<?php

namespace Tetranyble\Kinship\Positions;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Models\Pivots\PositionRole;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Trusted provisioning. HTTP callers must enforce actor authorization separately. */
final class PositionRoles
{
    public function mutate(Position $position, Model|string $role, bool $assign, bool $includeDescendants = false): void
    {
        if (! PositionAuthority::enabled() || ! $position->exists) {
            throw new RuntimeException('Position authorization requires an existing position and enabled feature.');
        }
        $db = $position->getConnection();
        $db->transaction(function () use ($position, $role, $assign, $includeDescendants, $db): void {
            PositionAuthority::lock($db);
            $live = app(PositionRepository::class)->query()->where('workspace_id', $position->workspace_id)->whereKey($position->getKey())->lockForUpdate()->firstOrFail();
            $query = app(RoleRepository::class)->query()->where(app(WorkspaceConfiguration::class)->roleForeignKey(), $live->workspace_id);
            $definition = $role instanceof Model ? $query->whereKey($role->getKey())->firstOrFail() : $query->where('name', $role)->firstOrFail();
            if ($role instanceof Model ? (! $role->is($definition)) : $definition->name !== $role) {
                throw new RuntimeException('Role identity mismatch.');
            }
            $identity = ['workspace_id' => $live->workspace_id, 'position_id' => $live->getKey(), PositionRole::roleColumn() => $definition->getKey()];
            $link = PositionRole::query()->where($identity)->lockForUpdate()->first();
            if ($assign) {
                if ($link === null) {
                    $link = new PositionRole;
                    $link->forceFill($identity);
                }
                $link->include_descendants = $includeDescendants;
                if ($link->exists && ! $link->isDirty('include_descendants')) {
                    return;
                }
                $link->save();
            } elseif ($link !== null) {
                $link->delete();
            } else {
                return;
            }
            if (AuditLog::enabled()) {
                app(AuditLog::class)->record($live, $live->workspace_id, $assign ? 'position.role.assigned' : 'position.role.revoked', meta: ['role_id' => (string) $definition->getKey(), 'include_descendants' => $includeDescendants], unitId: $live->unit_id);
            }
        });
    }
}
