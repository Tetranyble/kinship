<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tetranyble\Kinship\Catalog\OrganizationCatalogSeeder;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class WorkspaceOrganizationCatalogTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.catalog.enabled', true);
        $app['config']->set('kinship.workspace.enabled', true);
    }

    public function test_each_workspace_receives_its_own_structure(): void
    {
        $seeder = app(OrganizationCatalogSeeder::class);
        $this->assertSame(26, $seeder->seed('a')['created']);
        $this->assertSame(26, $seeder->seed('b')['created']);
        $a = Unit::forWorkspace('a')->where('slug', 'finance')->firstOrFail();
        $b = Unit::forWorkspace('b')->where('slug', 'finance')->firstOrFail();
        $this->assertNotSame($a->uuid, $b->uuid);
        $this->assertSame('a', $a->parent->workspace_id);
        $this->assertSame('b', $b->parent->workspace_id);
        $this->assertSame(0, $seeder->seed('a')['created']);
    }
}
