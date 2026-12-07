<?php

namespace Tetranyble\Kinship\Database\Factories;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\PermissionRestriction;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

class PermissionRestrictionFactory extends StructureFactory
{
    protected $model = PermissionRestriction::class;

    public function definition(): array
    {
        return [PermissionRestriction::userColumn() => null, PermissionRestriction::permissionColumn() => null, 'unit_id' => null,
            'starts_at' => now()->utc(), 'expires_at' => now()->utc()->addDay(), 'reason' => 'Fixture restriction'];
    }

    public function forUser(Model $user): static
    {
        return $this->state([PermissionRestriction::userColumn() => $user->getKey(), 'workspace_id' => app(AuthorizationContextResolver::class)->resolve($user)->workspaceScope(app(WorkspaceConfiguration::class))]);
    }

    public function forPermission(Model $permission): static
    {
        return $this->state([PermissionRestriction::permissionColumn() => $permission->getKey()]);
    }

    public function forUnit(Unit $unit): static
    {
        return $this->state(['unit_id' => $unit->getKey(), 'workspace_id' => $unit->workspace_id]);
    }
}
