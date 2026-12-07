<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tetranyble\Kinship\Events\DelegationCreated;
use Tetranyble\Kinship\Events\DelegationRevoked;
use Tetranyble\Kinship\Events\RoleInheritanceAdded;
use Tetranyble\Kinship\Events\RoleInheritanceRemoved;
use Tetranyble\Kinship\Events\RolePermissionGranted;
use Tetranyble\Kinship\Events\RolePermissionRevoked;
use Tetranyble\Kinship\Events\ScopedRoleAssigned;
use Tetranyble\Kinship\Events\ScopedRoleRevoked;
use Tetranyble\Kinship\Events\UserPermissionGranted;
use Tetranyble\Kinship\Events\UserPermissionRevoked;
use Tetranyble\Kinship\Events\UserRoleAssigned;
use Tetranyble\Kinship\Events\UserRoleRevoked;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class AuthorizationLifecycleEventTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.delegations.enabled', true);
        $app['config']->set('kinship.audit.enabled', false);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    private function user(string $name): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => 'a']);
    }

    public function test_scoped_and_inheritance_events_wait_for_outer_commit_and_skip_noops(): void
    {
        $user = $this->user('recipient');
        $role = Role::factory()->forWorkspace('a')->create();
        $child = Role::factory()->forWorkspace('a')->create();
        $unit = Unit::factory()->forWorkspace('a')->create();
        $events = [];
        foreach ([ScopedRoleAssigned::class, ScopedRoleRevoked::class, RoleInheritanceAdded::class, RoleInheritanceRemoved::class] as $class) {
            Event::listen($class, function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }
        DB::transaction(function () use ($user, $role, $child, $unit, &$events): void {
            $role->inherits($child);
            $role->inherits($child);
            $user->assignRoleAt($role, $unit);
            $user->assignRoleAt($role, $unit);
            $this->assertSame([], $events);
        });
        $this->assertCount(2, $events);
        $this->assertInstanceOf(RoleInheritanceAdded::class, $events[0]);
        $this->assertInstanceOf(ScopedRoleAssigned::class, $events[1]);
        $this->assertSame((string) $unit->getKey(), (string) $events[1]->unitId);
        DB::beginTransaction();
        $user->removeRoleAt($role, $unit);
        $role->stopsInheriting($child);
        DB::rollBack();
        $this->assertCount(2, $events);
        $user->removeRoleAt($role, $unit);
        $user->removeRoleAt($role, $unit);
        $role->stopsInheriting($child);
        $role->stopsInheriting($child);
        $this->assertCount(4, $events);
        $this->assertInstanceOf(ScopedRoleRevoked::class, $events[2]);
        $this->assertInstanceOf(RoleInheritanceRemoved::class, $events[3]);
    }

    public function test_legacy_grant_events_are_independent_of_activity_logging(): void
    {
        $user = $this->user('operator');
        $role = Role::factory()->forWorkspace('a')->create();
        $permission = Permission::factory()->create();
        $classes = [UserRoleAssigned::class, UserRoleRevoked::class, UserPermissionGranted::class, UserPermissionRevoked::class, RolePermissionGranted::class, RolePermissionRevoked::class];
        $events = [];
        foreach ($classes as $class) {
            Event::listen($class, function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }
        DB::transaction(function () use ($role, $user, $permission, &$events): void {
            $role->givePermissionTo($permission);
            $user->assignRoles($role);
            $user->assignPermissions($permission);
            $this->assertSame([], $events);
        });
        $this->assertCount(3, $events);
        $role->revokePermissionTo($permission);
        $user->removeRoles($role);
        $user->removePermissions($permission);
        $user->removePermissions($permission);
        $this->assertCount(6, $events);
        $this->assertInstanceOf(UserPermissionRevoked::class, $events[5]);
        $this->assertSame('a', $events[5]->workspaceScope);
        $this->assertFalse($user->hasPermission($permission->name));
    }

    public function test_delegation_events_include_public_identifier_and_revoke_once(): void
    {
        $issuer = $this->user('issuer');
        $recipient = $this->user('receiver');
        $unit = Unit::factory()->forWorkspace('a')->create();
        $issuer->assignPermissions(Permission::factory()->create(['name' => 'kinship.delegate']), Permission::factory()->create(['name' => 'payment.approve']));
        $events = [];
        foreach ([DelegationCreated::class, DelegationRevoked::class] as $class) {
            Event::listen($class, function (object $event) use (&$events): void {
                $events[] = $event;
            });
        }
        $uuid = DB::transaction(function () use ($issuer, $recipient, $unit, &$events) {
            $uuid = $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, now()->addDay(), returnUuid: true);
            $this->assertSame([], $events);

            return $uuid;
        });
        $this->assertCount(1, $events);
        $this->assertSame($uuid, $events[0]->uuid);
        $this->assertTrue($issuer->revokeDelegation($uuid));
        $this->assertFalse($issuer->revokeDelegation($uuid));
        $this->assertCount(2, $events);
        $this->assertInstanceOf(DelegationRevoked::class, $events[1]);
        $this->assertSame($uuid, $events[1]->uuid);
    }
}
