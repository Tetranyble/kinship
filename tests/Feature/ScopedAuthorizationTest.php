<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ScopedAuthorizationTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
    }

    public function test_same_role_has_independent_exact_branch_scopes(): void
    {
        $ikeja = $this->unit('ikeja');
        $lekki = $this->unit('lekki');
        $manager = $this->role('manager', 'requisition.approve');
        $james = $this->user('james');
        $peter = $this->user('peter');
        $james->assignRoleAt(role: 'manager', scope: $ikeja);
        $peter->assignRoleAt(role: $manager, scope: $lekki);
        $this->assertTrue($james->hasPermissionAt('requisition.approve', $ikeja));
        $this->assertFalse($james->hasPermissionAt('requisition.approve', $lekki));
        $this->assertTrue($peter->hasPermissionAt('requisition.approve', $lekki));
        $this->assertFalse($peter->hasPermissionAt('requisition.approve', $ikeja));
        $this->assertFalse($james->hasPermission('requisition.approve'));
        $this->assertFalse($james->hasRole('manager'));
        $this->assertFalse($james->actAs($manager));
        $this->assertFalse($james->roles()->whereKey($manager->id)->exists());
        $this->assertDatabaseCount('role_assignments', 2);
    }

    public function test_descendants_are_explicit_and_never_flow_up_or_sideways(): void
    {
        $region = $this->unit('region');
        $ikeja = $this->unit('ikeja', parent: $region);
        $desk = $this->unit('desk', parent: $ikeja);
        $lekki = $this->unit('lekki', parent: $region);
        $this->role('manager', 'payment.approve');
        $user = $this->user('manager');
        $user->assignRoleAt('manager', $ikeja);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $desk));
        $user->assignRoleAt('manager', $ikeja, includeDescendants: true);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $desk));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $region));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $lekki));
        $this->assertDatabaseCount('role_assignments', 1);
        $desk->update(['parent_id' => $lekki->id]);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $desk));
    }

    public function test_temporary_roles_start_inclusively_and_expire_exclusively_on_same_instance(): void
    {
        $finance = $this->unit('finance');
        $this->role('finance_approver', 'payment.approve');
        $user = $this->user('acting-manager');
        $start = now()->startOfSecond()->addDay();
        $end = $start->copy()->addDays(14);
        $user->assignRoleAt(role: 'finance_approver', scope: $finance, startsAt: $start, expiresAt: $end);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
        $this->travelTo($start);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $finance));
        $this->travelTo($end->copy()->subSecond());
        $this->assertTrue($user->hasPermissionAt('payment.approve', $finance));
        $this->travelTo($end);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
        $this->travelBack();
    }

    public function test_rejects_invalid_time_window(): void
    {
        $finance = $this->unit('finance');
        $this->role('manager', 'payment.approve');
        $this->expectException(RuntimeException::class);
        $this->user('user')->assignRoleAt('manager', $finance, startsAt: now()->addDay(), expiresAt: now());
    }

    public function test_transitive_inheritance_respects_assignment_scope(): void
    {
        $finance = $this->unit('finance');
        $compliance = $this->unit('compliance');
        $manager = $this->role('finance_manager', 'payment.approve');
        $reviewer = $this->role('finance_reviewer', 'payment.review');
        $officer = $this->role('finance_officer', 'payment.view');
        $manager->inherits($reviewer);
        $reviewer->inherits($officer);
        $user = $this->user('manager');
        $user->assignRoleAt($manager, $finance);
        foreach (['payment.approve', 'payment.review', 'payment.view'] as $permission) {
            $this->assertTrue($user->hasPermissionAt($permission, $finance));
            $this->assertFalse($user->hasPermissionAt($permission, $compliance));
            $this->assertFalse($user->hasPermission($permission));
        }
        $reviewer->stopsInheriting($officer);
        $this->assertFalse($user->hasPermissionAt('payment.view', $finance));
        $this->assertTrue($user->hasPermissionAt('payment.review', $finance));
        $user->removeRoleAt($manager, $finance);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
    }

    public function test_workspace_and_group_role_inheritance_and_revocation(): void
    {
        $finance = $this->unit('finance');
        $manager = $this->role('manager', 'payment.approve');
        $reviewer = $this->role('reviewer', 'payment.review');
        $officer = $this->role('officer', 'payment.view');
        $manager->inherits($reviewer);
        $reviewer->inherits($officer);
        $direct = $this->user('direct');
        $direct->assignRoles($manager);
        $groupMember = $this->user('group-member');
        $group = Group::create(['name' => 'finance', 'workspace_id' => 'a']);
        $group->assignRoles($manager)->addMembers($groupMember);
        foreach ([$direct, $groupMember] as $user) {
            $this->assertTrue($user->hasRole('officer'));
            $this->assertTrue($user->hasPermission('payment.view'));
            $this->assertTrue($user->hasPermissionAt('payment.view', $finance));
        }
        $reviewer->stopsInheriting($officer);
        foreach ([$direct, $groupMember] as $user) {
            $this->assertFalse($user->hasRole('officer'));
            $this->assertFalse($user->hasPermission('payment.view'));
        }
    }

    public function test_inheritance_is_transitive_but_cycles_are_rejected(): void
    {
        $manager = $this->role('manager', 'payment.approve');
        $reviewer = $this->role('reviewer', 'payment.review');
        $officer = $this->role('officer', 'payment.view');
        $manager->inherits($reviewer)->inherits($reviewer);
        $reviewer->inherits($officer);
        $this->assertDatabaseCount('role_inheritance', 2);
        $this->expectException(RuntimeException::class);
        $officer->inherits($manager);
    }

    public function test_self_inheritance_is_rejected(): void
    {
        $manager = $this->role('manager', 'payment.approve');
        $this->expectException(RuntimeException::class);
        $manager->inherits($manager);
    }

    public function test_cross_workspace_inheritance_is_rejected(): void
    {
        $manager = $this->role('manager', 'payment.approve');
        $foreign = $this->role('reviewer', 'payment.review', 'b');
        $this->expectException(RuntimeException::class);
        $manager->inherits($foreign);
    }

    public function test_cross_workspace_scope_is_denied_even_with_workspace_wide_permission(): void
    {
        $foreign = $this->unit('foreign', 'b');
        $manager = $this->role('manager', 'payment.approve');
        $user = $this->user('manager');
        $user->assignRoles($manager);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $foreign));
        $this->expectException(RuntimeException::class);
        $user->assignRoleAt($manager, $foreign);
    }

    public function test_cross_workspace_role_assignment_is_rejected(): void
    {
        $finance = $this->unit('finance');
        $foreign = $this->role('manager', 'payment.approve', 'b');
        $this->expectException(RuntimeException::class);
        $this->user('manager')->assignRoleAt($foreign, $finance);
    }

    public function test_database_rejects_cross_workspace_assignment_even_if_application_checks_are_bypassed(): void
    {
        $finance = $this->unit('finance');
        $foreign = $this->role('manager', 'payment.approve', 'b');
        $user = $this->user('manager');
        $this->expectException(QueryException::class);
        DB::table('role_assignments')->insert(['workspace_id' => 'a', 'user_id' => $user->id, 'unit_id' => $finance->id, 'role_id' => $foreign->id]);
    }

    public function test_database_rejects_cross_workspace_inheritance_even_if_application_checks_are_bypassed(): void
    {
        $manager = $this->role('manager', 'payment.approve');
        $foreign = $this->role('reviewer', 'payment.review', 'b');
        $this->expectException(QueryException::class);
        DB::table('role_inheritance')->insert(['workspace_id' => 'a', 'role_id' => $manager->id, 'inherited_role_id' => $foreign->id]);
    }

    public function test_soft_deleted_roles_and_intermediate_roles_do_not_grant_permissions(): void
    {
        $finance = $this->unit('finance');
        $manager = $this->role('manager', 'payment.approve');
        $reviewer = $this->role('reviewer', 'payment.review');
        $officer = $this->role('officer', 'payment.view');
        $manager->inherits($reviewer);
        $reviewer->inherits($officer);
        $user = $this->user('manager');
        $user->assignRoleAt($manager, $finance);
        $this->assertTrue($user->hasPermissionAt('payment.view', $finance));
        $reviewer->delete();
        $this->assertFalse($user->hasPermissionAt('payment.view', $finance));
        $this->assertTrue($user->hasPermissionAt('payment.approve', $finance));
        $manager->delete();
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
    }

    public function test_unscoped_and_scoped_role_revocation_are_independent(): void
    {
        $finance = $this->unit('finance');
        $manager = $this->role('manager', 'payment.approve');
        $user = $this->user('manager');
        $user->assignRoles($manager)->assignRoleAt($manager, $finance);
        $user->removeRoles($manager);
        $this->assertFalse($user->hasPermission('payment.approve'));
        $this->assertTrue($user->hasPermissionAt('payment.approve', $finance));
        $user->removeRoleAt($manager, $finance);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
    }

    public function test_replace_mode_does_not_regain_scoped_grants_and_merge_mode_does(): void
    {
        $finance = $this->unit('finance');
        $manager = $this->role('manager', 'payment.approve');
        $viewer = $this->role('viewer', 'payment.view');
        $user = $this->user('manager');
        $user->assignRoles($viewer)->assignRoleAt($manager, $finance);
        $this->assertTrue($user->actAs($viewer));
        $this->assertTrue($user->hasPermissionAt('payment.view', $finance));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $finance));
        config(['kinship.acting_roles.mode' => 'merge']);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $finance));
    }

    public function test_scope_and_inheritance_resolution_queries_do_not_scale_with_tree_depth(): void
    {
        $root = $this->unit('root');
        $leaf = $root;
        $manager = $this->role('manager', 'payment.approve');
        $previous = $manager;
        for ($i = 0; $i < 12; $i++) {
            $leaf = $this->unit('unit-'.$i, parent: $leaf);
            $role = $this->role('role-'.$i, 'permission.'.$i);
            $previous->inherits($role);
            $previous = $role;
        }
        $user = $this->user('manager');
        $user->assignRoleAt($manager, $root, includeDescendants: true);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue($user->hasPermissionAt('permission.11', $leaf));
        $this->assertLessThanOrEqual(10, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    private function unit(string $slug, string $workspace = 'a', ?Unit $parent = null): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => $workspace, 'slug' => 'department'], ['name' => 'Department']);

        return Unit::create(['workspace_id' => $workspace, 'unit_type_id' => $type->id, 'name' => $slug, 'slug' => $slug, 'parent_id' => $parent?->id]);
    }

    private function role(string $name, string $permission, string $workspace = 'a'): Role
    {
        $role = Role::create(['name' => $name, 'workspace_id' => $workspace]);
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission]));

        return $role;
    }

    private function user(string $name): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => 'a']);
    }
}
