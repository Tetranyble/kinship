<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\PackageTestCase;
use Tetranyble\Kinship\Tests\UsesHardeningDatabase;

class StrictCacheTest extends PackageTestCase
{
    use MigratesPackageDatabase;
    use UsesHardeningDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureHardeningDatabase($app);
    }

    public function test_strict_cache_ignores_warmed_allow_after_untracked_database_revocation(): void
    {
        config(['kinship.cache.consistency' => 'eventual']);
        $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
        $role = Role::create(['name' => 'maker']);
        $permission = Permission::create(['name' => 'payment.create']);
        $role->givePermissionTo($permission);
        $user->assignRoles($role);
        $this->assertTrue($user->hasPermission('payment.create'));
        $this->assertTrue($user->hasRole('maker'));
        DB::table('role_user')->where('user_id', $user->id)->delete(); // deliberately no model event
        config(['kinship.cache.consistency' => 'strict']);
        $this->assertFalse($user->hasPermission('payment.create'));
        $this->assertFalse($user->hasRole('maker'));
    }

    public function test_legacy_cache_never_publishes_uncommitted_role_or_permission(): void
    {
        config(['kinship.cache.consistency' => 'eventual']);
        $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
        $role = Role::create(['name' => 'maker']);
        $permission = Permission::create(['name' => 'payment.create']);
        $role->givePermissionTo($permission);
        $this->assertFalse($user->hasPermission('payment.create'));
        $this->assertFalse($user->hasRole('maker'));
        DB::beginTransaction();
        try {
            $user->assignRoles($role);
            $this->assertTrue($user->hasPermission('payment.create'));
            $this->assertTrue($user->hasRole('maker'));
        } finally {
            DB::rollBack();
        }
        $this->assertFalse($user->hasPermission('payment.create'));
        $this->assertFalse($user->hasRole('maker'));
    }

    public function test_legacy_cache_does_not_reuse_committed_allow_inside_revocation_transaction(): void
    {
        config(['kinship.cache.consistency' => 'eventual']);
        $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
        $permission = Permission::create(['name' => 'payment.create']);
        $user->assignPermissions($permission);
        $this->assertTrue($user->hasPermission('payment.create'));
        DB::beginTransaction();
        try {
            $user->removePermissions($permission);
            $this->assertFalse($user->hasPermission('payment.create'));
        } finally {
            DB::rollBack();
        }
        $this->assertTrue($user->hasPermission('payment.create'));
    }
}
