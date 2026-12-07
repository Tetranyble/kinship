<?php

namespace Tetranyble\Kinship\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Concerns\Uuidable;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * Package-owned organisational data. Position authority is resolved through effective memberships.
 *
 * @property string $workspace_id
 * @property string $uuid
 */
abstract class StructureModel extends Model
{
    use Uuidable;

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if (! config('kinship.organization.enabled', false)) {
                throw new RuntimeException('Kinship organization support is disabled.');
            }

            $configuration = app(WorkspaceConfiguration::class);
            $enabled = $configuration->enabledFor();
            $value = $model->getAttribute('workspace_id');
            if ($value !== null && ! is_int($value) && ! is_string($value)) {
                throw new RuntimeException('Invalid Kinship organizational workspace identifier.');
            }
            if (! $enabled && $value !== null && $value !== $configuration->globalScopeValue) {
                throw new RuntimeException('Kinship organization requires the global scope in single-workspace mode.');
            }
            $scope = $configuration->scopeValue($value, $enabled);
            if ($scope === null || strlen($scope) > 191) {
                throw new RuntimeException('Kinship organization requires a valid workspace scope.');
            }
            $model->setAttribute('workspace_id', $scope);
            if ($model->exists && $model->isDirty('workspace_id')) {
                throw new RuntimeException('Kinship organizational workspace scope is immutable.');
            }
            $model->validateStructure();
        });
    }

    protected function validateStructure(): void {}

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForWorkspace(Builder $query, int|string|null $workspaceId): Builder
    {
        $configuration = app(WorkspaceConfiguration::class);
        $scope = $configuration->scopeValue($workspaceId, $configuration->enabledFor());

        return $scope === null ? $query->whereRaw('1 = 0') : $query->where('workspace_id', $scope);
    }

    /** @param class-string<StructureModel> $model */
    protected function relatedInScope(string $model, mixed $id): StructureModel
    {
        if (! is_int($id) && ! is_string($id)) {
            throw new RuntimeException('Kinship organizational relationship requires a valid identifier.');
        }
        $related = $model::query()->where('workspace_id', $this->getAttribute('workspace_id'))->find($id);
        if (! $related instanceof StructureModel) {
            throw new RuntimeException('Kinship rejected a missing or cross-workspace organizational relationship.');
        }

        return $related;
    }

    /** @return list<static> Nearest ancestor first. */
    protected function walkHierarchy(string $foreignKey): array
    {
        $result = [];
        $seen = $this->getKey() === null ? [] : [(string) $this->getKey() => true];
        $id = $this->getAttribute($foreignKey);
        while ($id !== null) {
            if (! is_int($id) && ! is_string($id)) {
                throw new RuntimeException('Invalid Kinship hierarchy identifier.');
            }
            if (isset($seen[(string) $id])) {
                throw new RuntimeException('Kinship rejected a circular organizational hierarchy.');
            }
            $seen[(string) $id] = true;
            /** @var static $ancestor */
            $ancestor = $this->relatedInScope(static::class, $id);
            $result[] = $ancestor;
            $id = $ancestor->getAttribute($foreignKey);
        }

        return $result;
    }
}
