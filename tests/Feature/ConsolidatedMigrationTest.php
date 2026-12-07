<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\WorkspaceUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ConsolidatedMigrationTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    public function test_final_schema_is_created_without_upgrade_migrations(): void
    {
        $entities = ['roles', 'permissions', 'groups', 'unit_types', 'units', 'positions', 'memberships', 'delegations', 'activities', 'permission_restrictions'];
        $pivots = ['role_user', 'permission_user', 'permission_role', 'group_user', 'group_role', 'group_permission', 'role_assignments', 'role_inheritance', 'position_role'];
        foreach ($entities as $table) {
            $this->assertTrue(Schema::hasColumns($table, ['id', 'uuid']), $table);
        }
        foreach ($pivots as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertFalse(Schema::hasColumn($table, 'uuid'), $table);
        }
        $this->assertFalse(Schema::hasTable('audit_logs'));
        $this->assertFalse(Schema::hasColumn('activities', 'event_id'));
        $this->assertFalse(Schema::hasColumn('activities', 'subject_ref'));
        $this->assertFalse(Schema::hasColumn('activities', 'actor_reference'));
        $this->assertTrue(Schema::hasColumns('activities', ['reference', 'actor_id', 'actor_type', 'workspace_id']));
        // SQLite schema introspection verifies the actual database, not just migration text.
        $indexes = collect(DB::select("PRAGMA index_list('activities')"))->pluck('name');
        $this->assertContains('kinship_activity_reference_idx', $indexes->all());
        $this->assertContains('kinship_audit_subject_idx', $indexes->all());
        $columns = collect(DB::select("PRAGMA table_info('activities')"))->keyBy('name');
        $this->assertSame(0, (int) $columns['workspace_id']->notnull);
        $this->assertSame(1, (int) $columns['uuid']->notnull);
        $this->assertSame(1, (int) $columns['reference']->notnull);
    }

    public function test_activity_migration_can_be_rolled_back_and_recreated(): void
    {
        $migration = require __DIR__.'/../../database/audit-migrations/2026_12_06_000008_create_activities_table.php';
        $migration->down();
        try {
            $this->assertFalse(Schema::hasTable('activities'));
        } finally {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumns('activities', ['uuid', 'reference', 'workspace_id']));
    }

    public function test_populated_organization_rolls_back_with_foreign_keys_enabled(): void
    {
        $type = UnitType::factory()->forWorkspace('a')->create();
        $parent = Unit::factory()->ofType($type)->root()->create();
        $child = Unit::factory()->childOf($parent)->create();
        $manager = WorkspaceUser::create(['name' => 'Manager', 'email' => 'rollback-manager@example.test', 'workspace_id' => 'a']);
        $officer = WorkspaceUser::create(['name' => 'Officer', 'email' => 'rollback-officer@example.test', 'workspace_id' => 'a']);
        $supervisor = Membership::factory()->forUser($manager)->forUnit($parent)->create();
        $report = Membership::factory()->forUser($officer)->forUnit($child)->reportsTo($supervisor)->create();
        $permission = Permission::create(['name' => 'rollback.permission']);
        // Raw fixture for the schema test: the FK must hold regardless of whether
        // position authorization is enabled at runtime.
        DB::table('permission_restrictions')->insert([
            'uuid' => (string) str()->ulid(),
            'workspace_id' => 'a',
            'user_id' => $officer->getKey(),
            'permission_id' => $permission->getKey(),
            'unit_id' => $child->getKey(),
            'starts_at' => now(),
        ]);
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
        $this->assertSame((string) $supervisor->getKey(), (string) $report->getAttribute('reports_to_id'));
        // Dropping units before their dependents must still fail. The down()
        // transaction must restore the hierarchy rather than leaving it detached.
        $migration = require __DIR__.'/../../database/organization-migrations/2026_12_06_000002_create_units_table.php';
        try {
            $migration->down();
            $this->fail('Dropping a referenced unit table must fail.');
        } catch (QueryException) {
            $this->assertSame((string) $parent->getKey(), (string) $child->fresh()->getAttribute('parent_id'));
        }
        $this->artisan('migrate:rollback', $this->packageMigrationOptions())->assertExitCode(0);
        foreach (['permission_restrictions', 'memberships', 'units', 'permissions', 'users'] as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame(1, (int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys);
    }
}
