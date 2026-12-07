<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Console\Command;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\PackageTestCase;

class ConsoleProvisioningTest extends PackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.catalog.enabled', true);
        $app['config']->set('kinship.management.enabled', true);
        $app['config']->set('kinship.workspace.enabled', false);
    }

    private function user(): User
    {
        return User::create(['name' => 'Operator', 'email' => 'operator@example.test']);
    }

    private function mutate(string $action, string $target, string $identifier, string $kind, array $values = [], array $options = []): void
    {
        $this->artisan('kinship:'.$action, ['target' => $target, 'identifier' => $identifier, 'kind' => $kind, 'values' => $values] + $options)->assertSuccessful();
    }

    public function test_admin_grants_actual_permissions_including_reserved_and_custom_permissions_idempotently(): void
    {
        $this->artisan('kinship:seed --sync')->assertSuccessful();
        Permission::create(['name' => 'loan.approve']);
        $deleted = Permission::create(['name' => 'loan.deleted']);
        $deleted->delete();
        $user = $this->user();
        $roleCount = Role::count();
        $this->artisan('kinship:admin', ['user' => $user->getKey()])->assertSuccessful();
        $this->artisan('kinship:admin', ['user' => $user->email, '--user-key' => 'email'])->assertSuccessful();
        $this->assertSame(Permission::count(), $user->userPermissions()->count());
        $this->assertSame($roleCount, Role::count());
        $this->assertTrue($user->hasAllPermissions('role.index', 'loan.approve', 'kinship.roles.create'));
        $this->assertFalse($user->hasPermission('loan.deleted'));
        Permission::create(['name' => 'loan.new']);
        $this->assertFalse($user->hasPermission('loan.new'));
        $this->artisan('kinship:admin', ['user' => $user->getKey()])->assertSuccessful();
        $this->assertTrue($user->hasPermission('loan.new'));
        $this->artisan('kinship:seed --sync')->assertSuccessful();
        $this->assertTrue($user->hasPermission('kinship.roles.create'));
    }

    public function test_admin_requires_explicit_force_in_production(): void
    {
        $this->artisan('kinship:seed')->assertSuccessful();
        $user = $this->user();
        $environment = app()->environment();
        try {
            app()->instance('env', 'production');
            $this->artisan('kinship:admin', ['user' => $user->getKey()])->assertExitCode(Command::FAILURE);
            $this->assertSame(0, $user->userPermissions()->count());
            $this->artisan('kinship:admin', ['user' => $user->getKey(), '--force' => true])->assertSuccessful();
            $this->assertTrue($user->hasPermission('role.index'));
        } finally {
            app()->instance('env', $environment);
        }
    }

    public function test_admin_fails_when_no_active_permissions_exist(): void
    {
        $user = $this->user();
        $this->artisan('kinship:admin', ['user' => $user->getKey()])->assertExitCode(Command::FAILURE);
        $this->assertSame(0, $user->userPermissions()->count());
    }

    public function test_grants_and_revocations_reuse_roles_groups_and_permissions(): void
    {
        $this->artisan('kinship:seed')->assertSuccessful();
        $user = $this->user();
        $role = Role::create(['name' => 'custom-role']);
        $group = Group::create(['name' => 'custom-group']);
        $id = (string) $user->getKey();
        $this->mutate('grant', 'role', $role->name, 'permission', ['role.index']);
        $this->mutate('grant', 'group', $group->name, 'role', [$role->name]);
        $this->mutate('grant', 'user', $id, 'group', [$group->name]);
        $this->assertTrue($user->hasPermission('role.index'));
        $this->mutate('revoke', 'group', $group->name, 'role', [$role->name]);
        $this->assertFalse($user->hasPermission('role.index'));
        $this->mutate('grant', 'user', $id, 'role', [$role->name]);
        $this->assertTrue($user->hasPermission('role.index'));
        $this->mutate('revoke', 'role', $role->name, 'permission', ['role.index']);
        $this->assertFalse($user->hasPermission('role.index'));
        $this->mutate('revoke', 'user', $id, 'role', [$role->name]);
        $this->mutate('revoke', 'user', $id, 'group', [$group->name]);
        $this->assertFalse($user->hasRole($role));
        $this->assertFalse($user->hasGroup($group));
        $this->mutate('grant', 'user', $id, 'permission', ['role.index']);
        $this->assertTrue($user->hasPermission('role.index'));
        $this->mutate('revoke', 'user', $id, 'permission', ['role.index']);
        $this->assertFalse($user->hasPermission('role.index'));
    }

    public function test_missing_grants_fail_without_partial_mutations(): void
    {
        $this->artisan('kinship:seed')->assertSuccessful();
        $user = $this->user();
        $this->artisan('kinship:grant', ['target' => 'user', 'identifier' => $user->getKey(), 'kind' => 'permission', 'values' => ['role.index', 'not.a.permission']])->assertExitCode(Command::FAILURE);
        $this->assertSame(0, $user->userPermissions()->count());
        $this->artisan('kinship:grant', ['target' => 'user', 'identifier' => $user->getKey(), 'kind' => 'permission', 'values' => ['role.index'], '--all' => true])->assertExitCode(Command::FAILURE);
        $this->artisan('kinship:admin', ['user' => '999999'])->assertExitCode(Command::FAILURE);
    }

    public function test_explicit_all_on_role_and_revoke_does_not_remove_inherited_grants(): void
    {
        $this->artisan('kinship:seed')->assertSuccessful();
        $user = $this->user();
        $role = Role::create(['name' => 'custom-role']);
        $this->mutate('grant', 'role', $role->name, 'permission', [], ['--all' => true]);
        $this->assertSame(Permission::count(), $role->permissions()->count());
        $this->mutate('grant', 'user', (string) $user->getKey(), 'role', [$role->name]);
        $this->mutate('grant', 'user', (string) $user->getKey(), 'permission', ['role.index']);
        $this->mutate('revoke', 'user', (string) $user->getKey(), 'permission', [], ['--all' => true]);
        $this->assertSame(0, $user->userPermissions()->count());
        $this->assertTrue($user->hasPermission('role.index'));
    }

    public function test_scoped_and_inherited_roles_can_be_granted_and_revoked(): void
    {
        $this->artisan('kinship:seed')->assertSuccessful();
        $type = UnitType::create(['name' => 'Department', 'slug' => 'department']);
        $unit = Unit::create(['unit_type_id' => $type->id, 'name' => 'Finance', 'slug' => 'finance']);
        $parent = Role::create(['name' => 'custom-manager']);
        $child = Role::create(['name' => 'custom-reviewer']);
        $child->givePermissionTo(Permission::create(['name' => 'payment.review']));
        $user = $this->user();
        $this->mutate('grant', 'role', $parent->name, 'inherits', [$child->name]);
        $this->mutate('grant', 'user', (string) $user->getKey(), 'role', [$parent->name], ['--unit' => 'finance', '--descendants' => true]);
        $this->assertTrue($user->hasPermissionAt('payment.review', $unit));
        $this->assertFalse($user->hasPermission('payment.review'));
        $this->mutate('revoke', 'user', (string) $user->getKey(), 'role', [$parent->name], ['--unit' => 'finance']);
        $this->assertFalse($user->hasPermissionAt('payment.review', $unit));
        $this->mutate('revoke', 'role', $parent->name, 'inherits', [$child->name]);
    }
}
