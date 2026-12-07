<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tetranyble\Kinship\Catalog\OrganizationCatalogSeeder;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\PackageTestCase;

class OrganizationCatalogTest extends PackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.catalog.enabled', true);
        $app['config']->set('kinship.workspace.enabled', false);
    }

    public function test_default_catalog_is_additive_and_preserves_public_identifiers(): void
    {
        $seeder = app(OrganizationCatalogSeeder::class);
        $this->assertSame(26, $seeder->seed()['created']);
        $finance = Unit::query()->where('slug', 'finance')->firstOrFail();
        $this->assertSame('head-office', $finance->parent->slug);
        $this->assertSame('department', $finance->type->slug);
        $this->assertSame(8, UnitType::count());
        $this->assertSame(9, Unit::count());
        $this->assertSame(9, Position::count());
        $this->assertSame(0, $seeder->seed()['created']);
        $this->assertSame($finance->uuid, $finance->fresh()->uuid);
    }

    public function test_command_dry_run_does_not_write(): void
    {
        $this->artisan('kinship:seed', ['--only' => 'organization', '--global' => true, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, UnitType::count());
        $this->assertSame(0, Unit::count());
        $this->assertSame(0, Position::count());
    }

    public function test_conflicting_existing_hierarchy_rolls_back_new_records(): void
    {
        $type = UnitType::create(['slug' => 'branch', 'name' => 'Branch']);
        Unit::create(['slug' => 'finance', 'name' => 'Finance', 'unit_type_id' => $type->id]);
        try {
            app(OrganizationCatalogSeeder::class)->seed();
            $this->fail('Expected conflicting existing hierarchy to be rejected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('different type or parent', $e->getMessage());
        }
        $this->assertSame(1, UnitType::count());
        $this->assertSame(1, Unit::count());
        $this->assertSame(0, Position::count());
    }
}
