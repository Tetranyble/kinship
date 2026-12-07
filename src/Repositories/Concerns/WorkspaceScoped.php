<?php

namespace Tetranyble\Kinship\Repositories\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tetranyble\Kinship\Support\PublicUuid;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * Explicit workspace scope, never inferred from request input or a global query.
 *
 * @template TModel of Model
 */
trait WorkspaceScoped
{
    abstract protected function workspaceColumn(): string;

    /**
     * @return Builder<TModel>
     */
    public function forWorkspace(int|string|null $workspace): Builder
    {
        $configuration = app(WorkspaceConfiguration::class);
        // An explicit global query is allowed only when the installation is global.
        if (! $configuration->enabledFor() && $workspace !== null && (string) $workspace !== $configuration->globalScopeValue) {
            return $this->query()->whereRaw('1 = 0');
        }
        $scope = $configuration->scopeValue($workspace, $configuration->enabledFor());

        return $scope === null ? $this->query()->whereRaw('1 = 0') : $this->query()->where($this->workspaceColumn(), $scope);
    }

    /**
     * @return TModel|null
     */
    public function findByUuidAt(string $uuid, int|string|null $workspace): ?Model
    {
        if (! PublicUuid::valid($uuid)) {
            return null;
        }

        return $this->forWorkspace($workspace)->where('uuid', $uuid)->first();
    }

    /**
     * @return TModel
     */
    public function findByUuidAtOrFail(string $uuid, int|string|null $workspace): Model
    {
        return $this->findByUuidAt($uuid, $workspace) ?? throw (new ModelNotFoundException)->setModel(get_class($this->model), [$uuid]);
    }
}
