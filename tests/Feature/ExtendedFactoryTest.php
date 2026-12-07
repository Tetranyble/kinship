<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use RuntimeException;
use Tetranyble\Kinship\Audit\ResourceReference;
use Tetranyble\Kinship\Database\Factories\AuthorizationFixtures;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Pivots\GroupPermission;
use Tetranyble\Kinship\Models\Pivots\GroupRole;
use Tetranyble\Kinship\Models\Pivots\GroupUser;
use Tetranyble\Kinship\Models\Pivots\PermissionRole;
use Tetranyble\Kinship\Models\Pivots\PermissionUser;
use Tetranyble\Kinship\Models\Pivots\RoleUser;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ExtendedFactoryTest extends WorkspacePackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.delegations.enabled', true);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('auth.providers.users.model', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    private function user(string $name, string $workspace = 'a'): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }

    public function test_all_concrete_models_expose_factories(): void
    {
        foreach ([Activity::class, Group::class, Membership::class, Permission::class, Position::class,
            Role::class, Unit::class, UnitType::class, GroupPermission::class, GroupRole::class,
            GroupUser::class, PermissionRole::class, PermissionUser::class, RoleUser::class] as $model) {
            $this->assertSame($model, $model::factory()->modelName());
        }
    }

    public function test_structure_factories_keep_the_same_workspace_and_validate_dates(): void
    {
        $type = UnitType::factory()->forWorkspace('a')->branch()->create();
        $branch = Unit::factory()->ofType($type)->root()->create();
        $child = Unit::factory()->childOf($branch)->create();
        $generated = Unit::factory()->forWorkspace('a')->create();
        $this->assertSame('a', $generated->type->workspace_id);
        $this->assertTrue($child->parent->is($branch));
        $position = Position::factory()->forUnit($branch)->create();
        $manager = Membership::factory()->forUser($this->user('manager'))->forPosition($position)->primary()->active()->create();
        $user = $this->user('worker');
        $worker = Membership::factory()->forUser($user)->forUnit($child)->reportsTo($manager)->create();
        $this->assertTrue($manager->position->is($position));
        $this->assertTrue($worker->supervisor->is($manager));
        Membership::factory()->forUser($user)->forUnit($branch)->expired()->create();
        Membership::factory()->forUser($user)->forUnit($branch)->future()->create();
        Membership::factory()->forUser($user)->forUnit($branch)->inactive()->create();
        Membership::factory()->forUser($user)->forUnit($branch)->ended()->create();
        $this->assertSame(1, Membership::query()->where('user_id', $user->id)->active()->count());
    }

    public function test_membership_rejects_cross_workspace_relations(): void
    {
        $unit = Unit::factory()->forWorkspace('a')->create();
        $this->expectException(RuntimeException::class);
        Membership::factory()->forUser($this->user('outsider', 'b'))->forUnit($unit)->create();
    }

    public function test_all_pivot_factories_create_real_authorization_grants(): void
    {
        $user = $this->user('worker');
        $role = Role::factory()->forWorkspace('a')->create();
        $group = Group::factory()->forWorkspace('a')->create();
        $direct = Permission::factory()->create();
        $viaRole = Permission::factory()->create();
        $viaGroup = Permission::factory()->create();
        GroupPermission::factory()->forGroup($group)->forPermission($viaGroup)->create();
        GroupRole::factory()->forGroup($group)->forRole($role)->create();
        GroupUser::factory()->forGroup($group)->forUser($user)->create();
        PermissionRole::factory()->forPermission($viaRole)->forRole($role)->create();
        PermissionUser::factory()->forPermission($direct)->forUser($user)->create();
        RoleUser::factory()->forRole($role)->forUser($user)->create();
        foreach (['group_permission', 'group_role', 'group_user', 'permission_role', 'permission_user', 'role_user'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
        $this->assertDatabaseHas('permission_user', ['workspace_id' => 'a', 'user_id' => $user->id]);
        $user = $user->fresh();
        foreach ([$direct, $viaRole, $viaGroup] as $permission) {
            $this->assertTrue($user->hasPermission($permission->name));
        }
    }

    public function test_pivot_rejects_cross_workspace_user(): void
    {
        $role = Role::factory()->forWorkspace('a')->create();
        $this->expectException(RuntimeException::class);
        RoleUser::factory()->forRole($role)->forUser($this->user('outsider', 'b'))->create();
    }

    public function test_activity_factory_uses_append_service_and_reference(): void
    {
        $subject = Role::factory()->forWorkspace('a')->create();
        $actor = $this->user('actor');
        $activity = Activity::factory()->forSubject($subject)->performedBy($actor)->denied()->create();
        $this->assertTrue($activity->exists);
        $this->assertSame(ResourceReference::for($subject, 'a'), $activity->reference);
        $this->assertSame((string) $actor->getKey(), $activity->actor_id);
        $this->assertSame($actor->getMorphClass(), $activity->actor_type);
        $this->assertSame('denied', $activity->outcome);
        $system = Activity::factory()->forSubject($subject)->system()->global()->create();
        $this->assertNull($system->actor_id);
        $this->assertNull($system->workspace_id);
        $this->assertDatabaseCount('activities', 2);
        $this->expectException(LogicException::class);
        $activity->save();
    }

    public function test_service_owned_fixtures_use_real_mutations(): void
    {
        $unit = Unit::factory()->forWorkspace('a')->create();
        $grantor = $this->user('grantor');
        $grantee = $this->user('grantee');
        $role = Role::factory()->forWorkspace('a')->create();
        $child = Role::factory()->forWorkspace('a')->create();
        $permission = Permission::factory()->create();
        $child->givePermissionTo($permission, Permission::factory()->create(['name' => 'kinship.delegate']));
        AuthorizationFixtures::inheritance($role, $child);
        AuthorizationFixtures::scopedRole($grantor, $role, $unit);
        AuthorizationFixtures::delegation($grantor, $grantee, $permission->name, $unit, now()->addDay());
        $this->assertTrue($grantee->hasPermissionAt($permission->name, $unit));
        $this->assertFalse($grantee->hasPermission($permission->name));
    }

    public function test_activity_make_is_available_without_local_persistence(): void
    {
        config(['kinship.audit.persist' => false]);
        $subject = Role::factory()->forWorkspace('a')->create();
        $activity = Activity::factory()->forSubject($subject)->make();
        $this->assertFalse($activity->exists);
        $this->assertSame(ResourceReference::for($subject, 'a'), $activity->reference);
        $this->expectException(RuntimeException::class);
        Activity::factory()->forSubject($subject)->create();
    }
}
