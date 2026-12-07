<?php

namespace Tetranyble\Kinship\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Tetranyble\Kinship\Catalog\OrganizationCatalogSeeder;
use Tetranyble\Kinship\Catalog\PermissionCatalogSeeder;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class SeedPermissionCatalogCommand extends Command
{
    protected $signature = 'kinship:seed
        {--workspace= : Workspace identifier to receive the starter roles}
        {--global : Explicitly seed roles in the global scope}
        {--only=authorization : Catalog to seed: authorization or organization}
        {--sync : Replace permissions on managed roles instead of adding missing grants}
        {--dry-run : Validate and show the planned matrix without writing}';

    protected $description = 'Seed Kinship authorization or organization from the opt-in catalogs';

    public function handle(PermissionCatalogSeeder $seeder, WorkspaceConfiguration $workspaces, OrganizationCatalogSeeder $organization): int
    {
        $only = $this->option('only');
        if (! in_array($only, ['authorization', 'organization'], true)) {
            $this->error('Use --only=authorization or --only=organization.');

            return self::INVALID;
        }
        if ($only === 'authorization' && ! (bool) config('kinship.catalog.enabled', false)) {
            $this->error('Kinship catalog seeding is disabled. Set kinship.catalog.enabled to true first.');

            return self::FAILURE;
        }

        $workspace = $this->option('workspace');
        $workspace = is_string($workspace) && trim($workspace) !== '' ? trim($workspace) : null;
        $global = (bool) $this->option('global');

        if ($workspace !== null && $global) {
            $this->error('Use either --workspace or --global, not both.');

            return self::INVALID;
        }

        $applicationUsesWorkspaces = $workspaces->enabledFor();
        if ($workspace !== null && ! $applicationUsesWorkspaces) {
            $this->error('Workspace seeding requires Kinship workspace mode to be enabled.');

            return self::FAILURE;
        }

        if ($applicationUsesWorkspaces && $workspace === null && ! $global) {
            $this->error('This application uses workspaces. Supply --workspace=<identifier> or explicitly use --global.');

            return self::FAILURE;
        }

        if ($only === 'organization') {
            if ($this->option('sync')) {
                $this->error('Organization seeding is additive; --sync is not supported.');

                return self::INVALID;
            }
            try {
                $counts = $organization->seed($workspace, (bool) $this->option('dry-run'));
            } catch (RuntimeException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
            $this->table(['Metric', 'Count'], array_map(static fn ($key, $value) => [$key, $value], array_keys($counts), array_values($counts)));
            $this->info($this->option('dry-run') ? 'Validated Kinship organization catalog.' : 'Seeded Kinship organization catalog.');

            return self::SUCCESS;
        }

        try {
            $result = $seeder->seed(
                $workspace,
                workspaceScoped: $workspace !== null,
                sync: (bool) $this->option('sync'),
                dryRun: (bool) $this->option('dry-run'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Metric', 'Count'], [
            ['Permissions', $result->permissions],
            ['Roles', $result->roles],
            ['Matrix grants', $result->assignments],
            ['Attached', $result->attached],
            ['Detached', $result->detached],
            ['Restored', $result->restored],
        ]);

        $scope = $workspace === null ? 'global' : "workspace [{$workspace}]";
        $verb = $result->dryRun ? 'Validated' : 'Seeded';
        $this->info("{$verb} Kinship catalog in {$scope} scope.");

        return self::SUCCESS;
    }
}
