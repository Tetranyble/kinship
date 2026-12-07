<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tetranyble\Kinship\Administration\ManagementService;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Events\UserRoleAssigned;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\PackageTestCase;

class ManagementServiceTest extends PackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.workspace.enabled', false);
        $app['config']->set('kinship.management.enabled', true);
        $app['config']->set('kinship.management.prefix', 'airvend');
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.audit.persist', false);
        $app['config']->set('kinship.audit.dispatch_events', true);
    }

    private function permission(string $name): Permission
    {
        return Permission::query()->firstOrCreate(['name' => $name]);
    }

    private function actor(array $actions, array $permissions = []): User
    {
        $this->permission(ManagementPermissions::name('roles.create'));
        $actor = User::create(['name' => 'Actor', 'email' => 'actor@example.test']);
        foreach ($actions as $action) {
            $actor->assignPermissions($this->permission(ManagementPermissions::name($action)));
        }
        foreach ($permissions as $permission) {
            $actor->assignPermissions($this->permission($permission));
        }

        return $actor;
    }

    private function recipient(): User
    {
        return User::create(['name' => 'Recipient', 'email' => 'recipient@example.test']);
    }

    private function service(): ManagementService
    {
        return app(ManagementService::class);
    }

    public function test_workspace_role_assignment_and_revocation_emit_events_and_actor_activity(): void
    {
        $actor = $this->actor(['users.assign_role', 'users.revoke_role'], ['payment.view']);
        $recipient = $this->recipient();
        $role = Role::create(['name' => 'viewer'])->givePermissionTo($this->permission('payment.view'));
        $events = [];
        $activities = [];
        Event::listen(UserRoleAssigned::class, function ($event) use (&$events): void {
            $events[] = $event;
        });
        Event::listen(ActivityOccurred::class, function ($event) use (&$activities): void {
            $activities[] = $event;
        });
        $this->service()->assignRole($actor, $recipient, $role);
        $this->assertTrue($recipient->fresh()->hasPermission('payment.view'));
        $this->assertCount(1, $events);
        $this->assertCount(1, $activities);
        $this->assertSame((string) $actor->id, $activities[0]->actorId);
        $this->assertSame('management.users.assign_role', $activities[0]->type);
        $this->service()->revokeRole($actor, $recipient, $role);
        $this->assertFalse($recipient->fresh()->hasPermission('payment.view'));
    }

    public function test_direct_grants_and_revocations_use_the_same_authority_boundary(): void
    {
        $actor = $this->actor(['users.grant_permission', 'users.revoke_permission'], ['payment.view']);
        $recipient = $this->recipient();
        $permission = $this->permission('payment.view');
        $this->service()->grantPermission($actor, $recipient, $permission);
        $this->assertTrue($recipient->fresh()->hasPermission('payment.view'));
        $this->service()->revokePermission($actor, $recipient, $permission);
        $this->assertFalse($recipient->fresh()->hasPermission('payment.view'));
    }

    public function test_action_permission_alone_cannot_assign_an_unheld_permission(): void
    {
        $actor = $this->actor(['users.assign_role']);
        $recipient = $this->recipient();
        $role = Role::create(['name' => 'approver'])->givePermissionTo($this->permission('payment.approve'));
        try {
            $this->service()->assignRole($actor, $recipient, $role);
            $this->fail('Expected denial');
        } catch (AuthorizationException) {
            $this->assertFalse($recipient->fresh()->hasPermission('payment.approve'));
        }
    }

    public function test_management_permissions_cannot_be_transferred_even_when_held(): void
    {
        $actor = $this->actor(['users.grant_permission', 'roles.update']);
        $recipient = $this->recipient();
        $this->expectException(AuthorizationException::class);
        $this->service()->grantPermission($actor, $recipient, $this->permission('airvend.roles.update'));
    }

    public function test_self_assignment_is_rejected(): void
    {
        $actor = $this->actor(['users.assign_role'], ['payment.view']);
        $role = Role::create(['name' => 'viewer'])->givePermissionTo($this->permission('payment.view'));
        $this->expectException(AuthorizationException::class);
        $this->service()->assignRole($actor, $actor, $role);
    }

    public function test_group_definition_changes_require_no_members_and_can_then_be_assigned(): void
    {
        $actor = $this->actor(['groups.create', 'groups.grant_permission', 'groups.assign_role', 'groups.add_member', 'groups.remove_member'], ['payment.view', 'payment.review']);
        $recipient = $this->recipient();
        $group = $this->service()->createGroup($actor, ['name' => 'finance']);
        $this->service()->grantGroupPermission($actor, $group, $this->permission('payment.view'));
        $role = Role::create(['name' => 'reviewer'])->givePermissionTo($this->permission('payment.review'));
        $this->service()->assignGroupRole($actor, $group, $role);
        $this->service()->addGroupMember($actor, $group, $recipient);
        $this->assertTrue($recipient->fresh()->hasPermission('payment.view'));
        $this->assertTrue($recipient->fresh()->hasPermission('payment.review'));
        try {
            $this->service()->grantGroupPermission($actor, $group, $this->permission('payment.review'));
            $this->fail('Expected denial');
        } catch (AuthorizationException) {
            $this->assertSame(1, $group->permissions()->count());
        }
        $this->service()->removeGroupMember($actor, $group, $recipient);
        $this->assertFalse($recipient->fresh()->hasPermission('payment.view'));
    }

    public function test_role_definition_can_be_changed_until_referenced(): void
    {
        $actor = $this->actor(['roles.create', 'roles.grant_permission', 'roles.update', 'users.assign_role'], ['payment.view', 'payment.review']);
        $role = $this->service()->createRole($actor, ['name' => 'viewer']);
        $this->service()->grantRolePermission($actor, $role, $this->permission('payment.view'));
        $this->assertSame('Renamed label', $this->service()->updateRole($actor, $role, ['label' => 'Renamed label'])->label);
        $this->service()->assignRole($actor, $this->recipient(), $role);
        $this->expectException(AuthorizationException::class);
        $this->service()->grantRolePermission($actor, $role, $this->permission('payment.review'));
    }

    public function test_global_permission_catalog_crud_preserves_reserved_permissions(): void
    {
        $actor = $this->actor(['permissions.create', 'permissions.update', 'permissions.delete', 'permissions.restore', 'permissions.force_delete']);
        $permission = $this->service()->createPermission($actor, ['name' => 'payment.view']);
        $this->assertSame('View payments', $this->service()->updatePermission($actor, $permission, ['label' => 'View payments'])->label);
        $this->service()->deletePermission($actor, $permission);
        $this->assertSoftDeleted('permissions', ['id' => $permission->id]);
        $this->service()->restorePermission($actor, $permission);
        $this->assertNotNull($permission->fresh());
        $this->service()->forceDeletePermission($actor, $permission);
        $this->assertDatabaseMissing('permissions', ['id' => $permission->id]);
        $this->expectException(AuthorizationException::class);
        $this->service()->deletePermission($actor, $this->permission('airvend.roles.create'));
    }

    public function test_untrusted_definition_fields_are_rejected(): void
    {
        $actor = $this->actor(['roles.create']);
        $this->expectException(AuthorizationException::class);
        $this->service()->createRole($actor, ['name' => 'owner', 'is_system' => true]);
    }

    public function test_revoked_actor_authority_is_not_reused_from_cache(): void
    {
        $actor = $this->actor(['users.grant_permission'], ['payment.view']);
        $this->assertTrue($actor->hasPermission('airvend.users.grant_permission'));
        $actor->removePermissions($this->permission('airvend.users.grant_permission'));
        $this->expectException(AuthorizationException::class);
        $this->service()->grantPermission($actor, $this->recipient(), $this->permission('payment.view'));
    }

    public function test_existing_outer_transaction_is_rejected(): void
    {
        $actor = $this->actor(['roles.create']);
        DB::beginTransaction();
        try {
            $this->expectException(AuthorizationException::class);
            $this->service()->createRole($actor, ['name' => 'viewer']);
        } finally {
            DB::rollBack();
        }
    }

    public function test_role_lifecycle_for_unreferenced_empty_role(): void
    {
        $actor = $this->actor(['roles.create', 'roles.delete', 'roles.restore', 'roles.force_delete']);
        $role = $this->service()->createRole($actor, ['name' => 'empty']);
        $this->service()->deleteRole($actor, $role);
        $this->assertSoftDeleted('roles', ['id' => $role->id]);
        $this->service()->restoreRole($actor, $role);
        $this->assertNotNull($role->fresh());
        $this->service()->forceDeleteRole($actor, $role);
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_impersonation_state_blocks_management(): void
    {
        $actor = $this->actor(['roles.create']);
        session()->put((string) config('kinship.impersonation.session_key'), ['active' => true]);
        $this->expectException(AuthorizationException::class);
        $this->service()->createRole($actor, ['name' => 'empty']);
    }
}
