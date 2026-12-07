<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ScopedAdministrationTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.administration.enabled', true);
        $app['config']->set('kinship.administration.permission', 'airvend.roles.manage');
        $app['config']->set('kinship.administration.roles', ['officer', 'approver']);
        $app['config']->set('kinship.delegations.enabled', true);
        $app['config']->set('kinship.delegations.permission', 'airvend.delegate');
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    public function test_configured_controls_are_seeded_explicitly_not_by_wildcard(): void
    {
        config(['kinship.catalog.enabled' => true]);
        $this->artisan('kinship:seed', ['--workspace' => 'a'])->assertSuccessful();
        $this->assertDatabaseHas('permissions', ['name' => 'airvend.delegate']);
        $this->assertDatabaseHas('permissions', ['name' => 'airvend.roles.manage']);
        $this->assertDatabaseMissing('permissions', ['name' => 'kinship.delegate']);
        $owner = Role::query()->where('workspace_id', 'a')->where('name', 'owner')->firstOrFail();
        $this->assertFalse($owner->permissions()->where('name', 'airvend.delegate')->exists());
        $this->assertFalse($owner->permissions()->where('name', 'airvend.roles.manage')->exists());
        config(['kinship.catalog.roles.admin' => ['permissions' => ['airvend.roles.manage']]]);
        $this->artisan('kinship:seed', ['--workspace' => 'a'])->assertSuccessful();
        $this->assertTrue(Role::query()->where('workspace_id', 'a')->where('name', 'admin')->firstOrFail()->permissions()->where('name', 'airvend.roles.manage')->exists());
    }

    public function test_scoped_administrator_can_assign_and_revoke_only_local_roles(): void
    {
        $unit = $this->unit('ikeja');
        $other = $this->unit('lekki');
        $actor = $this->user('actor');
        $target = $this->user('target');
        $role = $this->role('officer', 'payment.view');
        $actor->assignRoleAt($this->role('admin', 'payment.view', 'airvend.roles.manage'), $unit);
        $actor->assignRoleToAt($target, 'officer', $unit);
        $this->assertTrue($target->hasPermissionAt('payment.view', $unit));
        $this->assertFalse($target->hasPermissionAt('payment.view', $other));
        $actor->revokeRoleFromAt($target, $role, $unit);
        $this->assertFalse($target->hasPermissionAt('payment.view', $unit));
        $this->expectException(AuthorizationException::class);
        $actor->assignRoleToAt($target, $role, $other);
    }

    public function test_inherited_permissions_must_be_independently_held(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor')->assignPermissions($this->permission('airvend.roles.manage'), $this->permission('payment.view'));
        $role = $this->role('officer', 'payment.view');
        $role->inherits($this->role('sensitive', 'payment.approve'));
        $this->expectException(AuthorizationException::class);
        $actor->assignRoleToAt($this->user('target'), $role, $unit);
    }

    public function test_descendant_assignment_requires_workspace_authority(): void
    {
        $unit = $this->unit('ikeja');
        $child = $this->unit('desk', $unit);
        $actor = $this->user('actor');
        $target = $this->user('target');
        $actor->assignRoleAt($this->role('admin', 'payment.view', 'airvend.roles.manage'), $unit, includeDescendants: true);
        $role = $this->role('officer', 'payment.view');
        try {
            $actor->assignRoleToAt($target, $role, $unit, includeDescendants: true);
            $this->fail('Expected descendant grant to be rejected');
        } catch (AuthorizationException) {
            $this->assertFalse($target->hasPermissionAt('payment.view', $child));
        }
        $actor->assignPermissions($this->permission('airvend.roles.manage'), $this->permission('payment.view'));
        $actor->assignRoleToAt($target, $role, $unit, includeDescendants: true);
        $this->assertTrue($target->hasPermissionAt('payment.view', $child));
    }

    public function test_existing_broad_assignment_cannot_be_replaced_by_local_admin(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $target = $this->user('target');
        $role = $this->role('officer', 'payment.view');
        $target->assignRoleAt($role, $unit, includeDescendants: true);
        $actor->assignRoleAt($this->role('admin', 'payment.view', 'airvend.roles.manage'), $unit);
        $this->expectException(AuthorizationException::class);
        $actor->assignRoleToAt($target, $role, $unit);
    }

    public function test_control_bearing_roles_are_not_managed(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor')->assignPermissions($this->permission('airvend.roles.manage'), $this->permission('airvend.delegate'));
        $this->expectException(AuthorizationException::class);
        $actor->assignRoleToAt($this->user('target'), $this->role('officer', 'airvend.delegate'), $unit);
    }

    public function test_temporary_admin_cannot_create_persistent_authority(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor');
        $actor->assignRoleAt($this->role('admin', 'airvend.roles.manage', 'payment.view'), $unit, expiresAt: now()->addDay());
        $this->expectException(AuthorizationException::class);
        $actor->assignRoleToAt($this->user('target'), $this->role('officer', 'payment.view'), $unit);
    }

    public function test_static_conflict_rolls_back_future_assignment(): void
    {
        config(['kinship.segregation.enabled' => true, 'kinship.segregation.conflicts' => [['payment.create', 'payment.approve']]]);
        $unit = $this->unit('ikeja');
        $target = $this->user('target')->assignPermissions($this->permission('payment.create'));
        $role = $this->role('approver', 'payment.approve');
        $actor = $this->user('actor')->assignPermissions($this->permission('airvend.roles.manage'), $this->permission('payment.approve'));
        try {
            $actor->assignRoleToAt($target, $role, $unit, startsAt: now()->addDay());
            $this->fail('Expected conflict');
        } catch (RuntimeException) {
            $this->assertDatabaseMissing('role_assignments', ['user_id' => $target->getKey(), 'role_id' => $role->getKey()]);
        }
    }

    public function test_duty_guard_enforces_contextual_maker_checker_and_entitlement_conflicts(): void
    {
        config(['kinship.segregation.enabled' => true, 'kinship.segregation.conflicts' => [['payment.create', 'payment.approve']],
            'kinship.segregation.duties' => ['payment.approve' => ['distinct_from' => ['created']]]]);
        $unit = $this->unit('ikeja');
        $other = $this->unit('lekki');
        $actor = $this->user('actor');
        $maker = $this->user('maker');
        $actor->assignRoleAt($this->role('approver', 'payment.approve'), $unit);
        $this->assertFalse($actor->allowsDuty('payment.approve', $unit, ['created' => $actor->getKey()]));
        $this->assertFalse($actor->allowsDuty('payment.approve', $unit));
        $this->assertFalse($actor->allowsDuty('payment.approve', $other, ['created' => $maker->getKey()]));
        $this->assertTrue($actor->allowsDuty('payment.approve', $unit, ['created' => $maker->getKey()]));
        $actor->assignPermissions($this->permission('payment.create')); // trusted legacy grant path
        $this->assertTrue($actor->hasPermissionAt('payment.approve', $unit)); // entitlement, not business authorization
        $this->assertFalse($actor->allowsDuty('payment.approve', $unit, ['created' => $maker->getKey()]));
    }

    public function test_renamed_delegation_control_is_used_by_issuance_and_resolution(): void
    {
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor')->assignPermissions($this->permission('airvend.delegate'), $this->permission('payment.approve'));
        $target = $this->user('target');
        $actor->delegatePermissionAt($target, 'payment.approve', $unit, now()->addDay());
        $this->assertTrue($target->hasPermissionAt('payment.approve', $unit));
        $this->expectException(RuntimeException::class);
        $actor->delegatePermissionAt($target, 'airvend.delegate', $unit, now()->addDay());
    }

    public function test_delegation_conflict_rolls_back_recipient_grant(): void
    {
        config(['kinship.segregation.enabled' => true, 'kinship.segregation.conflicts' => [['payment.create', 'payment.approve']]]);
        $unit = $this->unit('ikeja');
        $actor = $this->user('actor')->assignPermissions($this->permission('airvend.delegate'), $this->permission('payment.approve'));
        $target = $this->user('target')->assignPermissions($this->permission('payment.create'));
        try {
            $actor->delegatePermissionAt($target, 'payment.approve', $unit, now()->addDay());
            $this->fail('Expected conflicting delegation to fail');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('delegations', 0);
        }
    }

    public function test_direct_scoped_provisioning_also_checks_conflicts(): void
    {
        config(['kinship.segregation.enabled' => true, 'kinship.segregation.conflicts' => [['payment.create', 'payment.approve']]]);
        $unit = $this->unit('ikeja');
        $target = $this->user('target')->assignPermissions($this->permission('payment.create'));
        $role = $this->role('approver', 'payment.approve');
        try {
            $target->assignRoleAt($role, $unit);
            $this->fail('Expected conflicting assignment to fail');
        } catch (RuntimeException) {
            $this->assertDatabaseMissing('role_assignments', ['user_id' => $target->getKey(), 'role_id' => $role->getKey()]);
        }
    }

    private function permission(string $name): Permission
    {
        return Permission::firstOrCreate(['name' => $name]);
    }

    private function role(string $name, string ...$permissions): Role
    {
        return Role::create(['name' => $name, 'workspace_id' => 'a'])->givePermissionTo(...array_map(fn ($name) => $this->permission($name), $permissions));
    }

    private function unit(string $name, ?Unit $parent = null): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => 'a', 'slug' => 'branch'], ['name' => 'Branch']);

        return Unit::create(['workspace_id' => 'a', 'unit_type_id' => $type->id, 'name' => $name, 'slug' => $name, 'parent_id' => $parent?->id]);
    }

    private function user(string $name): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => 'a']);
    }
}
