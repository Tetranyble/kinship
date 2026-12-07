<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class OrganizationTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
    }

    public function test_structure_and_reporting_are_independent_of_authorization(): void
    {
        $finance = $this->unit('finance');
        $treasury = $this->unit('treasury', parent: $finance);
        $desk = $this->unit('desk', parent: $treasury);
        $position = Position::create(['workspace_id' => 'a', 'unit_id' => $finance->id, 'name' => 'Head of Finance', 'slug' => 'head']);
        $manager = $this->user('manager');
        $officer = $this->user('officer');
        $supervisor = $manager->memberships()->create(['workspace_id' => 'a', 'unit_id' => $finance->id, 'position_id' => $position->id]);
        $member = $officer->memberships()->create(['workspace_id' => 'a', 'unit_id' => $desk->id, 'reports_to_id' => $supervisor->id, 'is_primary' => true]);
        $officer->memberships()->create(['workspace_id' => 'a', 'unit_id' => $treasury->id]);
        $officer->memberships()->create(['workspace_id' => 'a', 'unit_id' => $finance->id]);

        $this->assertSame([$treasury->id, $finance->id], $desk->ancestors()->pluck('id')->all());
        $this->assertSame([$treasury->id, $desk->id], $finance->descendants()->pluck('id')->all());
        $this->assertTrue($member->supervisor->is($supervisor));
        $this->assertTrue($supervisor->position->is($position));
        $this->assertTrue($officer->primaryMembership()->is($member));
        $this->assertSame(3, $officer->activeMemberships()->count());
        Permission::create(['name' => 'requisition.approve']);
        $this->assertFalse($manager->hasPermission('requisition.approve'));
        $this->assertFalse($officer->hasPermission('requisition.approve'));
    }

    public function test_cross_workspace_parent_is_rejected(): void
    {
        $foreign = $this->unit('finance', 'b');
        $this->expectException(RuntimeException::class);
        $this->unit('treasury', 'a', $foreign);
    }

    public function test_cross_workspace_type_is_rejected(): void
    {
        $type = UnitType::create(['workspace_id' => 'b', 'name' => 'Team', 'slug' => 'team']);
        $this->expectException(RuntimeException::class);
        Unit::create(['workspace_id' => 'a', 'unit_type_id' => $type->id, 'name' => 'Treasury', 'slug' => 'treasury']);
    }

    public function test_database_rejects_cross_workspace_parent_even_when_model_events_are_bypassed(): void
    {
        $local = $this->unit('local');
        $foreign = $this->unit('foreign', 'b');
        $this->expectException(QueryException::class);
        DB::table('units')->where('id', $local->id)->update(['parent_id' => $foreign->id]);
    }

    public function test_unit_cycle_is_rejected(): void
    {
        $root = $this->unit('root');
        $child = $this->unit('child', parent: $root);
        $this->expectException(RuntimeException::class);
        $root->update(['parent_id' => $child->id]);
    }

    public function test_workspace_is_immutable(): void
    {
        $unit = $this->unit('finance');
        $this->expectException(RuntimeException::class);
        $unit->update(['workspace_id' => 'b']);
    }

    public function test_wrong_unit_position_is_rejected(): void
    {
        $finance = $this->unit('finance');
        $technology = $this->unit('technology');
        $position = Position::create(['workspace_id' => 'a', 'unit_id' => $finance->id, 'name' => 'Officer', 'slug' => 'officer']);
        $this->expectException(RuntimeException::class);
        $this->user('employee')->memberships()->create(['workspace_id' => 'a', 'unit_id' => $technology->id, 'position_id' => $position->id]);
    }

    public function test_cross_workspace_user_is_rejected(): void
    {
        $unit = $this->unit('finance');
        $this->expectException(RuntimeException::class);
        $this->user('employee', 'b')->memberships()->create(['workspace_id' => 'a', 'unit_id' => $unit->id]);
    }

    public function test_reporting_cycle_is_rejected(): void
    {
        $unit = $this->unit('finance');
        $manager = $this->user('manager')->memberships()->create(['workspace_id' => 'a', 'unit_id' => $unit->id]);
        $officer = $this->user('officer')->memberships()->create(['workspace_id' => 'a', 'unit_id' => $unit->id, 'reports_to_id' => $manager->id]);
        $this->expectException(RuntimeException::class);
        $manager->update(['reports_to_id' => $officer->id]);
    }

    public function test_self_reporting_via_another_membership_is_rejected(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user('employee');
        $first = $user->memberships()->create(['workspace_id' => 'a', 'unit_id' => $unit->id]);
        $this->expectException(RuntimeException::class);
        $user->memberships()->create(['workspace_id' => 'a', 'unit_id' => $unit->id, 'reports_to_id' => $first->id]);
    }

    public function test_active_memberships_respect_time_status_and_current_context(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user('employee');
        $base = ['workspace_id' => 'a', 'unit_id' => $unit->id];
        $active = $user->memberships()->create($base + ['starts_at' => now()->subDay(), 'is_primary' => true]);
        $user->memberships()->create($base + ['starts_at' => now()->addDay()]);
        $user->memberships()->create($base + ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
        $user->memberships()->create($base + ['status' => 'suspended']);
        $this->assertSame([$active->id], $user->activeMemberships()->pluck('id')->all());
        $user->update(['workspace_id' => 'b']);
        $this->assertSame(0, $user->activeMemberships()->count());
        $this->assertNull($user->primaryMembership());
        $this->assertSame(4, $user->memberships()->count());
    }

    public function test_database_prevents_two_primary_memberships(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user('employee');
        $attributes = ['workspace_id' => 'a', 'unit_id' => $unit->id, 'is_primary' => true];
        $user->memberships()->create($attributes);
        $this->expectException(QueryException::class);
        $user->memberships()->create($attributes);
    }

    public function test_organization_tables_are_loaded(): void
    {
        foreach (['units', 'unit_types', 'positions', 'memberships'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    private function unit(string $slug, string $workspace = 'a', ?Unit $parent = null): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => $workspace, 'slug' => 'department'], ['name' => 'Department']);

        return Unit::create(['workspace_id' => $workspace, 'unit_type_id' => $type->id, 'name' => $slug, 'slug' => $slug, 'parent_id' => $parent?->id]);
    }

    private function user(string $name, string $workspace = 'a'): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }
}
