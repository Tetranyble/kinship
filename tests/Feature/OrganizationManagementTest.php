<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use Tetranyble\Kinship\Administration\ManagementService;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\UsesHardeningDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class OrganizationManagementTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;
    use UsesHardeningDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureHardeningDatabase($app);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('auth.providers.users.model', OrganizationUser::class);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.position_authorization', true);
        $app['config']->set('kinship.management.enabled', true);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.audit.persist', true);
        $app['config']->set('kinship.audit.dispatch_events', false);
        $app['config']->set('kinship.cache.consistency', 'strict');
    }

    private function user(string $name, int $workspace = 1): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }

    private function grant(OrganizationUser $actor, string ...$actions): void
    {
        Permission::query()->firstOrCreate(['name' => ManagementPermissions::name('roles.create')]);
        foreach ($actions as $action) {
            $actor->assignPermissions(Permission::query()->firstOrCreate(['name' => ManagementPermissions::name($action)]));
        }
    }

    public function test_managed_organization_crud_and_membership_lifecycle(): void
    {
        $actor = $this->user('actor');
        $subject = $this->user('subject');
        $this->grant($actor, 'unit_types.create', 'units.create', 'positions.create', 'memberships.create', 'memberships.update', 'memberships.delete', 'positions.delete', 'units.delete', 'unit_types.delete');
        $service = app(ManagementService::class);
        $type = $service->createUnitType($actor, ['name' => 'Department', 'slug' => 'department']);
        $unit = $service->createUnit($actor, $type, ['name' => 'Finance', 'slug' => 'finance']);
        $position = $service->createPosition($actor, $unit, ['name' => 'Officer', 'slug' => 'officer']);
        $permission = Permission::create(['name' => 'payment.create']);
        $actor->assignPermissions($permission);
        $role = Role::create(['name' => 'officer', 'workspace_id' => 1]);
        $role->givePermissionTo($permission);
        $position->assignRole($role);
        $member = $service->createMembership($actor, $subject, $unit, $position);
        $this->assertTrue($subject->hasPermissionAt('payment.create', $unit));
        $service->updateMembership($actor, $member, ['status' => 'suspended']);
        $this->assertFalse($subject->hasPermissionAt('payment.create', $unit));
        $service->deleteMembership($actor, $member);
        $position->removeRoles($role);
        $service->deletePosition($actor, $position);
        $service->deleteUnit($actor, $unit);
        $service->deleteUnitType($actor, $type);
        $this->assertDatabaseHas('activities', ['type' => 'management.memberships.update', 'actor_id' => (string) $actor->id]);
    }

    public function test_membership_creation_requires_independent_authority_over_position_grants(): void
    {
        $actor = $this->user('actor');
        $subject = $this->user('subject');
        $this->grant($actor, 'memberships.create');
        $type = UnitType::factory()->forWorkspace(1)->create();
        $unit = Unit::factory()->ofType($type)->create();
        $position = Position::factory()->forUnit($unit)->create();
        $role = Role::create(['name' => 'officer', 'workspace_id' => 1]);
        $role->givePermissionTo(Permission::create(['name' => 'payment.create']));
        $position->assignRole($role);
        $this->expectException(AuthorizationException::class);
        app(ManagementService::class)->createMembership($actor, $subject, $unit, $position);
    }

    public function test_self_appointment_and_foreign_unit_are_rejected(): void
    {
        $actor = $this->user('actor');
        $subject = $this->user('subject');
        $this->grant($actor, 'memberships.create');
        $local = Unit::factory()->ofType(UnitType::factory()->forWorkspace(1)->create())->create();
        $foreign = Unit::factory()->ofType(UnitType::factory()->forWorkspace(2)->create())->create();
        foreach ([[$actor, $local], [$subject, $foreign]] as [$user,$unit]) {
            try {
                app(ManagementService::class)->createMembership($actor, $user, $unit);
                $this->fail('Expected denial');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('memberships', 0);
            }
        }
    }

    public function test_activity_read_is_workspace_isolated_and_permission_specific(): void
    {
        $actor = $this->user('actor');
        $foreign = $this->user('foreign', 2);
        $this->grant($actor, 'activities.index', 'activities.view');
        $log = app(AuditLog::class);
        $localId = $log->record($actor, '1', 'test.local');
        $foreignId = $log->record($foreign, '2', 'test.foreign');
        $service = app(ManagementService::class);
        $this->assertSame($localId, $service->viewActivity($actor, $localId)->uuid);
        $this->assertSame(1, $service->listActivities($actor)->total());
        try {
            $service->exportActivities($actor);
            $this->fail('Expected export denial');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        $this->expectException(AuthorizationException::class);
        $service->viewActivity($actor, $foreignId);
    }
}
