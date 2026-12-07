<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\PackageTestCase;

class GlobalOrganizationTest extends PackageTestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.workspace.enabled', false);
    }

    public function test_global_units_use_existing_kinship_sentinel(): void
    {
        $type = UnitType::create(['name' => 'Department', 'slug' => 'department']);
        $unit = Unit::create(['unit_type_id' => $type->id, 'name' => 'Finance', 'slug' => 'finance']);
        $this->assertSame(config('kinship.workspace.global_scope_value'), $unit->workspace_id);
        $this->assertTrue(Unit::forWorkspace(null)->first()->is($unit));
    }

    public function test_global_scoped_role_inheritance_uses_the_same_sentinel(): void
    {
        $type = UnitType::create(['name' => 'Department', 'slug' => 'department']);
        $unit = Unit::create(['unit_type_id' => $type->id, 'name' => 'Finance', 'slug' => 'finance']);
        $other = Unit::create(['unit_type_id' => $type->id, 'name' => 'IT', 'slug' => 'it']);
        $manager = Role::create(['name' => 'manager']);
        $reviewer = Role::create(['name' => 'reviewer']);
        $reviewer->givePermissionTo(Permission::create(['name' => 'payment.review']));
        $manager->inherits($reviewer);
        $user = User::create(['name' => 'Manager', 'email' => 'manager@example.test']);
        $user->assignRoleAt('manager', $unit);
        $this->assertTrue($user->hasPermissionAt('payment.review', $unit));
        $this->assertFalse($user->hasPermissionAt('payment.review', $other));
        $this->assertFalse($user->hasPermission('payment.review'));
    }
}
