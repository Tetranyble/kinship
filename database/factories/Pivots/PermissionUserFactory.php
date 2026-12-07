<?php

namespace Tetranyble\Kinship\Database\Factories\Pivots;

use Tetranyble\Kinship\Contracts\Workspace;
use Tetranyble\Kinship\Models\Pivots\PermissionUser;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** @extends PivotFactory<PermissionUser> */
class PermissionUserFactory extends PivotFactory
{
    protected $model = PermissionUser::class;

    protected function endpoints(): array
    {
        return ['permission', 'user'];
    }

    public function forWorkspace(Workspace|int|string|null $workspace): static
    {
        $configuration = app(WorkspaceConfiguration::class);
        $identifier = $workspace instanceof Workspace ? $workspace->getWorkspaceIdentifier() : $workspace;

        return $this->state([$configuration->roleForeignKey() => $configuration->scopeValue($identifier, $configuration->enabledFor())]);
    }
}
