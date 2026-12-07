<?php

namespace Tetranyble\Kinship\Catalog;

use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitTypeRepository;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class OrganizationCatalogSeeder
{
    public function __construct(
        private readonly ConfigOrganizationCatalog $catalog,
        private readonly WorkspaceConfiguration $workspaces,
        private readonly UnitTypeRepository $types,
        private readonly UnitRepository $units,
        private readonly PositionRepository $positions,
        private readonly PermissionCacheInvalidator $cache,
    ) {}

    /** @return array{unit_types:int,units:int,positions:int,created:int} */
    public function seed(int|string|null $workspace = null, bool $dryRun = false): array
    {
        if (! config('kinship.organization.enabled', false) || ! config('kinship.organization.catalog.enabled', false)) {
            throw new RuntimeException('Enable kinship.organization.enabled and kinship.organization.catalog.enabled before seeding.');
        }
        $enabled = $this->workspaces->enabledFor();
        if (($enabled && $workspace === null) || (! $enabled && $workspace !== null)) {
            throw new RuntimeException('Kinship organization catalog requires a workspace in workspace mode and global scope otherwise.');
        }
        $scope = $this->workspaces->scopeValue($workspace, $enabled);
        if ($scope === null || strlen($scope) > 191) {
            throw new RuntimeException('Invalid Kinship organization catalog workspace.');
        }
        $definitions = $this->catalog->definitions();
        $result = ['unit_types' => count($definitions['unit_types']), 'units' => count($definitions['units']), 'positions' => array_sum(array_map('count', $definitions['positions'])), 'created' => 0];
        if ($definitions['position_roles'] !== [] && ! PositionAuthority::enabled()) {
            throw new RuntimeException('Position role catalog requires enabled position authorization.');
        }
        if ($dryRun) {
            return $result;
        }
        $connection = (new Unit)->getConnection();
        if ($connection !== (new UnitType)->getConnection() || $connection !== (new Position)->getConnection()) {
            throw new RuntimeException('Kinship organization models must share a database connection.');
        }

        return $this->cache->batch(fn (): array => $connection->transaction(function () use ($scope, $definitions, $result): array {
            $types = [];
            $units = [];
            foreach ($definitions['unit_types'] as $slug => $name) {
                $model = $this->types->findOrCreate(['workspace_id' => $scope, 'slug' => $slug], ['name' => $name]);
                $types[$slug] = $model->getKey();
                $result['created'] += (int) $model->wasRecentlyCreated;
            }
            foreach ($definitions['units'] as $slug => $unit) {
                $parent = $unit['parent'] === null ? null : $units[$unit['parent']];
                $type = $types[$unit['type']];
                $model = $this->units->findOrCreate(['workspace_id' => $scope, 'slug' => $slug], ['name' => $unit['name'], 'unit_type_id' => $type, 'parent_id' => $parent]);
                if ((string) $model->getAttribute('unit_type_id') !== (string) $type || (string) $model->getAttribute('parent_id') !== (string) $parent) {
                    throw new RuntimeException("Existing Kinship unit [{$slug}] has a different type or parent. Resolve it explicitly before seeding.");
                }
                $units[$slug] = $model->getKey();
                $result['created'] += (int) $model->wasRecentlyCreated;
            }
            foreach ($definitions['positions'] as $unit => $positions) {
                foreach ($positions as $slug => $name) {
                    $model = $this->positions->findOrCreate(['workspace_id' => $scope, 'unit_id' => $units[$unit], 'slug' => $slug], ['name' => $name]);
                    $result['created'] += (int) $model->wasRecentlyCreated;
                    foreach ($definitions['position_roles'][$unit][$slug] ?? [] as $role => $descendants) {
                        $existing = $model->roles()->where('name', $role)->first();
                        if ($existing !== null && (bool) $existing->pivot->include_descendants !== $descendants) {
                            throw new RuntimeException('Existing position role has different descendant scope. Resolve it explicitly before seeding.');
                        }
                        $model->assignRole($role, $descendants);
                    }
                }
            }

            return $result;
        }));
    }
}
