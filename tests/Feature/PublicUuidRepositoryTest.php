<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Repositories\Contracts\Persistence;
use Tetranyble\Kinship\Repositories\Eloquents\ActivityRepository;
use Tetranyble\Kinship\Repositories\Eloquents\DelegationRepository;
use Tetranyble\Kinship\Repositories\Eloquents\GroupRepository;
use Tetranyble\Kinship\Repositories\Eloquents\MembershipRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitTypeRepository;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class PublicUuidRepositoryTest extends WorkspacePackageTestCase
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
    }

    private function user(string $name): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => 'a']);
    }

    public function test_public_identifiers_and_repository_coverage(): void
    {
        $type = UnitType::factory()->forWorkspace('a')->create();
        $unit = Unit::factory()->ofType($type)->create();
        $position = Position::factory()->forUnit($unit)->create();
        $user = $this->user('actor');
        $membership = Membership::factory()->forUser($user)->forPosition($position)->create();
        $role = Role::factory()->forWorkspace('a')->create();
        $permission = Permission::factory()->create();
        $group = Group::factory()->forWorkspace('a')->create();
        $activity = Activity::factory()->forSubject($user)->system()->create();
        foreach ([[$type, UnitTypeRepository::class], [$unit, UnitRepository::class], [$position, PositionRepository::class], [$membership, MembershipRepository::class], [$role, RoleRepository::class], [$permission, PermissionRepository::class], [$group, GroupRepository::class], [$activity, ActivityRepository::class]] as [$model, $repository]) {
            $this->assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $model->uuid);
            $this->assertSame('uuid', $model->getRouteKeyName());
            $this->assertSame('id', $model->getKeyName());
            $this->assertTrue(app($repository)->findByUuidOrFail($model->uuid)->is($model));
        }
        foreach (['role_user', 'permission_role', 'permission_user', 'group_user', 'group_role', 'group_permission', 'role_assignments', 'role_inheritance'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'uuid'));
        }
        $this->assertNotInstanceOf(Persistence::class, app(ActivityRepository::class));
    }

    public function test_scoped_repository_and_fresh_queries(): void
    {
        $role = Role::factory()->forWorkspace('a')->create();
        $repository = app(RoleRepository::class);
        $this->assertTrue($repository->findByUuidAtOrFail($role->uuid, 'a')->is($role));
        $this->assertNull($repository->findByUuidAt($role->uuid, 'b'));
        $this->assertNull($repository->findByUuidAt($role->uuid, null));
        $this->assertNull($repository->findByUuid('123'));
        $this->assertSame(0, $repository->query()->where('id', -1)->count());
        $this->assertSame(1, $repository->query()->count());
        $repository->update($role, ['label' => 'Updated']);
        $this->assertSame('Updated', $repository->find($role->id)->label);
        $this->assertTrue($repository->delete($role));
        $this->assertNull($repository->findByUuid($role->uuid));
        $this->assertTrue($repository->restore($role));
        $this->assertTrue($repository->findByUuid($role->uuid)->is($role));
    }

    public function test_uuidable_preserves_explicit_ulid_and_merges_fillable(): void
    {
        $uuid = (string) Str::ulid();
        $role = new Role(['name' => 'provided-uuid', 'workspace_id' => 'a', 'uuid' => $uuid]);
        $this->assertContains('uuid', $role->getFillable());
        $this->assertSame($uuid, $role->uuid);
        $role->save();
        $this->assertSame($uuid, $role->fresh()->uuid);
        $this->assertSame('uuid', $role->getRouteKeyName());
        $this->assertSame('id', $role->getKeyName());
    }

    public function test_uuidable_rejects_invalid_creation_values(): void
    {
        foreach (['', '123', '550e8400-e29b-41d4-a716-446655440000', '81JQY5G4X3V9M8N2B7K6C1D0EF', '01jqy5g4x3v9m8n2b7k6c1d0ef'] as $uuid) {
            try {
                Role::create(['name' => 'invalid-uuid', 'workspace_id' => 'a', 'uuid' => $uuid]);
                $this->fail('Invalid ULID was accepted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('ULID', $exception->getMessage());
            }
        }
        $this->assertSame(0, Role::query()->where('name', 'invalid-uuid')->count());
    }

    public function test_uuidable_rejects_invalid_updates_without_changing_stored_uuid(): void
    {
        $role = Role::factory()->forWorkspace('a')->create();
        $original = $role->uuid;
        foreach ([null, 'invalid'] as $uuid) {
            try {
                $role->update(['uuid' => $uuid]);
                $this->fail('Invalid ULID update was accepted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('ULID', $exception->getMessage());
            }
            $this->assertSame($original, $role->fresh()->uuid);
        }
        $valid = (string) Str::ulid();
        $role->update(['uuid' => $valid]);
        $this->assertSame($valid, $role->fresh()->uuid);
    }

    public function test_delegation_returns_and_revokes_public_identifier(): void
    {
        $grantor = $this->user('grantor');
        $grantee = $this->user('grantee');
        $unit = Unit::factory()->forWorkspace('a')->create();
        $control = Permission::factory()->create(['name' => 'kinship.delegate']);
        $permission = Permission::factory()->create(['name' => 'payment.approve']);
        $grantor->assignPermissions($control, $permission);
        $uuid = $grantor->delegatePermissionAt(to: $grantee, permission: 'payment.approve', scope: $unit, expiresAt: now()->addDay(), returnUuid: true);
        $this->assertIsString($uuid);
        $this->assertNotNull(app(DelegationRepository::class)->findByUuid($grantor, 'a', $uuid));
        $this->assertFalse($grantee->revokeDelegation($uuid));
        $this->assertTrue($grantor->revokeDelegation($uuid));
        $this->assertFalse($grantor->revokeDelegation($uuid));
    }
}
