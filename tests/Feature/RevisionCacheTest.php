<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Tests\Fixtures\User;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\PackageTestCase;
use Tetranyble\Kinship\Tests\UsesHardeningDatabase;

class RevisionCacheTest extends PackageTestCase
{
    use MigratesPackageDatabase;
    use UsesHardeningDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureHardeningDatabase($app);
        $app['config']->set('kinship.workspace.enabled', false);
        $app['config']->set('kinship.cache.consistency', 'revision');
    }

    public function test_revision_rotates_on_raw_revocation_and_rollback_does_not_poison_cache(): void
    {
        $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
        $role = Role::create(['name' => 'maker']);
        $permission = Permission::create(['name' => 'payment.create']);
        $role->givePermissionTo($permission);
        $user->assignRoles($role);
        $this->assertTrue($user->hasPermission('payment.create'));
        $this->assertTrue($user->hasRole('maker'));
        $revision = DB::table('authorization_revision')->value('revision');
        DB::beginTransaction();
        try {
            DB::table('role_user')->where('user_id', $user->id)->delete();
            $this->assertFalse($user->hasPermission('payment.create'));
        } finally {
            DB::rollBack();
        }
        $this->assertEquals($revision, DB::table('authorization_revision')->value('revision'));
        $this->assertTrue($user->hasPermission('payment.create'));
        DB::table('role_user')->where('user_id', $user->id)->delete();
        $this->assertGreaterThan($revision, DB::table('authorization_revision')->value('revision'));
        $this->assertFalse($user->hasPermission('payment.create'));
        $this->assertFalse($user->hasRole('maker'));
    }

    public function test_missing_revision_falls_back_to_primary_instead_of_stale_allow(): void
    {
        $user = User::create(['name' => 'User', 'email' => 'user@example.test']);
        $permission = Permission::create(['name' => 'payment.create']);
        $user->assignPermissions($permission);
        $this->assertTrue($user->hasPermission('payment.create'));
        DB::table('authorization_revision')->delete();
        DB::table('permission_user')->where('user_id', $user->id)->delete();
        $this->assertFalse($user->hasPermission('payment.create'));
    }
}
