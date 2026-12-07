<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;
use Tetranyble\Kinship\Administration\ManagementService;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class WorkspaceManagementServiceTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('auth.providers.users.model', OrganizationUser::class);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.management.enabled', true);
        $app['config']->set('kinship.segregation.enabled', true);
        $app['config']->set('kinship.segregation.conflicts', [['payment.create', 'payment.approve']]);
    }

    private function permission(string $name): Permission
    {
        return Permission::query()->firstOrCreate(['name' => $name]);
    }

    private function user(string $name, int $workspace = 1): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }

    private function actor(array $actions, array $permissions): OrganizationUser
    {
        $this->permission(ManagementPermissions::name('roles.create'));
        $actor = $this->user('actor');
        foreach ($actions as $action) {
            $actor->assignPermissions($this->permission(ManagementPermissions::name($action)));
        }
        foreach ($permissions as $permission) {
            $actor->assignPermissions($this->permission($permission));
        }

        return $actor;
    }

    public function test_cross_workspace_user_and_role_are_denied(): void
    {
        $actor = $this->actor(['users.assign_role'], ['payment.view']);
        $local = $this->user('local');
        $foreign = $this->user('foreign', 2);
        $role = Role::factory()->forWorkspace(1)->create()->givePermissionTo($this->permission('payment.view'));
        $foreignRole = Role::factory()->forWorkspace(2)->create()->givePermissionTo($this->permission('payment.view'));
        foreach ([[$foreign, $role], [$local, $foreignRole]] as [$subject,$definition]) {
            try {
                app(ManagementService::class)->assignRole($actor, $subject, $definition);
                $this->fail('Expected denial');
            } catch (AuthorizationException) {
                $this->assertFalse($subject->fresh()->hasPermission('payment.view'));
            }
        }
    }

    public function test_role_with_inherited_unheld_permission_is_rejected(): void
    {
        $actor = $this->actor(['users.assign_role'], ['payment.view']);
        $role = Role::factory()->forWorkspace(1)->create()->givePermissionTo($this->permission('payment.view'));
        $child = Role::factory()->forWorkspace(1)->create()->givePermissionTo($this->permission('payment.review'));
        $role->inherits($child);
        $this->expectException(AuthorizationException::class);
        app(ManagementService::class)->assignRole($actor, $this->user('recipient'), $role);
    }

    public function test_static_conflict_rolls_back_new_direct_grant(): void
    {
        $actor = $this->actor(['users.grant_permission'], ['payment.approve']);
        $subject = $this->user('recipient')->assignPermissions($this->permission('payment.create'));
        try {
            app(ManagementService::class)->grantPermission($actor, $subject, $this->permission('payment.approve'));
            $this->fail('Expected conflict');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('conflicting duties', $exception->getMessage());
            $this->assertFalse($subject->fresh()->hasPermission('payment.approve'));
        }
    }

    public function test_scoped_management_permission_cannot_be_used_for_workspace_grant(): void
    {
        $actor = $this->actor([], ['payment.view']);
        $unit = Unit::factory()->forWorkspace(1)->create();
        $role = Role::factory()->forWorkspace(1)->create()->givePermissionTo($this->permission('kinship.users.grant_permission'));
        $actor->assignRoleAt($role, $unit);
        $this->expectException(AuthorizationException::class);
        app(ManagementService::class)->grantPermission($actor, $this->user('recipient'), $this->permission('payment.view'));
    }

    public function test_shared_catalog_mutation_denied_from_workspace(): void
    {
        $actor = $this->actor(['permissions.create'], []);
        $this->expectException(AuthorizationException::class);
        app(ManagementService::class)->createPermission($actor, ['name' => 'payment.view']);
    }
}
