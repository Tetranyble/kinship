<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tetranyble\Kinship\Cache\AuthorizationSnapshotResolver;
use Tetranyble\Kinship\Events\PermissionRestrictionChanged;
use Tetranyble\Kinship\Events\PositionRoleChanged;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\PermissionRestriction;
use Tetranyble\Kinship\Models\Pivots\PositionRole;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class PositionAuthorizationTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.position_authorization', true);
        $app['config']->set('kinship.organization.snapshot_cache', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    private function fixture(): array
    {
        $type = UnitType::factory()->forWorkspace('a')->create();
        $finance = Unit::factory()->ofType($type)->root()->create();
        $child = Unit::factory()->childOf($finance)->create();
        $other = Unit::factory()->ofType($type)->root()->create();
        $position = Position::factory()->forUnit($finance)->create();
        $role = Role::create(['name' => 'finance-officer', 'workspace_id' => 'a']);
        $permission = Permission::create(['name' => 'payment.create']);
        $view = Permission::create(['name' => 'payment.view']);
        $role->givePermissionTo($permission, $view);
        $position->assignRole($role, includeDescendants: true);
        $james = OrganizationUser::create(['name' => 'James', 'email' => 'james@example.test', 'workspace_id' => 'a']);
        $peter = OrganizationUser::create(['name' => 'Peter', 'email' => 'peter@example.test', 'workspace_id' => 'a']);
        $jm = Membership::factory()->forUser($james)->forPosition($position)->active()->create();
        $pm = Membership::factory()->forUser($peter)->forPosition($position)->active()->create();

        return [$james, $peter, $finance, $child, $other, $position, $role, $jm, $pm, $permission];
    }

    public function test_same_position_individual_restriction_and_expiry(): void
    {
        [$james, $peter, $finance, $child, $other] = $this->fixture();
        $this->assertTrue($james->hasPermissionAt('payment.create', $finance));
        $this->assertTrue($peter->hasPermissionAt('payment.create', $child));
        $this->assertFalse($peter->hasPermissionAt('payment.create', $other));
        $this->assertFalse($peter->hasPermission('payment.create'));
        $expiry = now()->startOfSecond()->addHour();
        $restriction = $peter->restrictPermission('payment.create', expiresAt: $expiry, reason: 'Temporary review');
        $this->assertNotEmpty($restriction->uuid);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertFalse($peter->hasPermissionAt('payment.create', $child));
        $this->assertTrue($james->hasPermissionAt('payment.create', $finance));
        $this->assertTrue($peter->hasPermissionAt('payment.view', $finance));
        $this->travelTo($expiry);
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
        $this->travelBack();
    }

    public function test_scoped_restriction_overrides_independent_and_workspace_grants(): void
    {
        [, $peter, $finance, $child, , , $role] = $this->fixture();
        $peter->assignRoles($role);
        $peter->assignRoleAt($role, $finance);
        $restriction = $peter->restrictPermission('payment.create', scope: $finance);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertTrue($peter->hasPermissionAt('payment.create', $child));
        $this->assertTrue($peter->hasPermission('payment.create'));
        $this->assertTrue($peter->liftPermissionRestriction($restriction->uuid));
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
    }

    public function test_suspending_membership_removes_appointment_grant_not_independent_grant(): void
    {
        [$james, $peter, $finance, , , , $role, , $membership] = $this->fixture();
        $membership->update(['status' => 'suspended']);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertTrue($james->hasPermissionAt('payment.create', $finance));
        $peter->assignRoleAt($role, $finance);
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
    }

    public function test_removing_position_role_revokes_both_appointments(): void
    {
        [$james, $peter, $finance, , , $position, $role] = $this->fixture();
        $position->removeRoles($role);
        $this->assertFalse($james->hasPermissionAt('payment.create', $finance));
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
    }

    public function test_future_restriction_and_multiple_overlapping_restrictions(): void
    {
        [, $peter, $finance, , , , , , , $permission] = $this->fixture();
        $start = now()->startOfSecond()->addHour();
        $first = PermissionRestriction::factory()->forUser($peter)->forPermission($permission)->forUnit($finance)->create(['starts_at' => $start, 'expires_at' => $start->copy()->addHour()]);
        $second = $peter->restrictPermission('payment.create', scope: $finance, startsAt: $start, expiresAt: $start->copy()->addHours(2));
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
        $this->travelTo($start);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $peter->liftPermissionRestriction($first->uuid);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $peter->liftPermissionRestriction($second->uuid);
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
        $this->travelBack();
    }

    public function test_control_permissions_are_not_derived_even_if_role_modified_later(): void
    {
        [$james, , $finance, , , , $role] = $this->fixture();
        $control = Permission::create(['name' => 'kinship.delegate']);
        $role->givePermissionTo($control);
        $this->assertFalse($james->hasPermissionAt('kinship.delegate', $finance));
    }

    public function test_restriction_cannot_be_lifted_for_another_user(): void
    {
        [$james, $peter, $finance] = $this->fixture();
        $restriction = $peter->restrictPermission('payment.create');
        $this->assertFalse($james->liftPermissionRestriction($restriction->uuid));
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
    }

    public function test_cross_workspace_mapping_is_rejected(): void
    {
        [, , , , , $position] = $this->fixture();
        $foreignRole = Role::create(['name' => 'other', 'workspace_id' => 'b']);
        $this->expectException(ModelNotFoundException::class);
        $position->assignRole($foreignRole);
    }

    public function test_warm_cache_retains_deny_hashset_without_extra_queries(): void
    {
        [, $peter, $finance, $child] = $this->fixture();
        $peter->restrictPermission('payment.create', scope: $finance);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertCount(1, DB::getQueryLog());
        app(AuthorizationSnapshotResolver::class)->forget();
        DB::flushQueryLog();
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertTrue($peter->hasPermissionAt('payment.create', $child));
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_membership_future_activation_and_expiry(): void
    {
        [, $peter, $finance, , , , , , $membership] = $this->fixture();
        $start = now()->startOfSecond()->addHour();
        $end = $start->copy()->addHour();
        $membership->update(['starts_at' => $start, 'ends_at' => $end]);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->travelTo($start);
        $this->assertTrue($peter->hasPermissionAt('payment.create', $finance));
        $this->travelTo($end);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->travelBack();
    }

    public function test_position_mapping_rolls_back_prospective_sod_conflict(): void
    {
        [, $peter, $finance, , , $position] = $this->fixture();
        config(['kinship.segregation.enabled' => true, 'kinship.segregation.conflicts' => [['payment.create', 'payment.approve']]]);
        $approver = Role::create(['name' => 'approver', 'workspace_id' => 'a']);
        $approver->givePermissionTo(Permission::create(['name' => 'payment.approve']));
        try {
            $position->assignRole($approver);
            $this->fail('Expected prospective appointment conflict to be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('conflicting duties', $exception->getMessage());
        }
        $this->assertFalse($peter->hasPermissionAt('payment.approve', $finance));
        $this->assertFalse($position->hasRole('approver'));
    }

    public function test_factories_and_post_commit_events_for_new_entities(): void
    {
        [, $peter, $finance, , , $position, , , , $permission] = $this->fixture();
        Event::fake([
            PositionRoleChanged::class,
            PermissionRestrictionChanged::class,
        ]);
        $role = Role::create(['name' => 'additional', 'workspace_id' => 'a']);
        PositionRole::factory()->forPosition($position)->forRole($role)->create();
        $restriction = PermissionRestriction::factory()->forUser($peter)->forPermission($permission)->forUnit($finance)->create();
        Event::assertDispatched(PositionRoleChanged::class);
        Event::assertDispatched(PermissionRestrictionChanged::class);
        $this->assertFalse($peter->hasPermissionAt('payment.create', $finance));
        $this->assertNotNull($restriction->uuid);
    }
}
