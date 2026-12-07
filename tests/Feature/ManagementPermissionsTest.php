<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\PackageTestCase;

class ManagementPermissionsTest extends PackageTestCase
{
    use RefreshDatabase;

    public function test_management_catalog_requires_explicit_role_grants_and_is_idempotent(): void
    {
        config([
            'kinship.catalog.enabled' => true,
            'kinship.management.enabled' => true,
            'kinship.management.prefix' => 'airvend',
            'kinship.management.permissions' => ['roles.create' => 'airvend.access.create-role'],
            'kinship.catalog.roles.access-admin' => ['permissions' => ['airvend.access.create-role']],
        ]);
        $this->artisan('kinship:seed')->assertSuccessful();
        $this->artisan('kinship:seed')->assertSuccessful();
        $names = array_values(ManagementPermissions::names());
        $this->assertSame(count($names), Permission::query()->whereIn('name', $names)->count());
        $this->assertSame(0, Role::query()->where('name', 'owner')->firstOrFail()->permissions()->whereIn('name', $names)->count());
        $this->assertSame(['airvend.access.create-role'], Role::query()->where('name', 'access-admin')->firstOrFail()->permissions()->pluck('name')->all());
        $this->assertDatabaseMissing('permissions', ['name' => 'airvend.roles.create']);
    }

    public function test_management_middleware_requires_exact_workspace_permission_and_enabled_feature(): void
    {
        config(['kinship.management.enabled' => true, 'kinship.management.prefix' => 'airvend']);
        Route::post('/manage/roles', fn () => 'OK')->middleware(['auth:web', 'kinship.manage:roles.create']);
        Route::post('/manage/unknown', fn () => 'OK')->middleware(['auth:web', 'kinship.manage:roles.unknown']);
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.test']);
        $generic = Permission::query()->create(['name' => 'role.create', 'label' => 'Generic create']);
        $managed = Permission::query()->create(['name' => 'airvend.roles.create', 'label' => 'Management create']);
        $user->assignPermissions($generic);
        $this->actingAs($user)->postJson('/manage/roles')->assertForbidden();
        $user->assignPermissions($managed);
        $this->postJson('/manage/roles')->assertOk();
        $this->postJson('/manage/unknown')->assertForbidden();
        config(['kinship.management.enabled' => false]);
        $this->postJson('/manage/roles')->assertForbidden();
    }

    public function test_management_names_must_not_collide_with_existing_control_names(): void
    {
        config(['kinship.management.enabled' => true, 'kinship.management.permissions' => ['roles.create' => 'kinship.delegate']]);
        $this->expectException(RuntimeException::class);
        ControlPermissions::reserved();
    }
}
