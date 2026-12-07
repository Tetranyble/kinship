<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Cache\AuthorizationSnapshotResolver;
use Tetranyble\Kinship\Cache\PermissionCacheKeys;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\Fixtures\TeamPermissionGrantSource;
use Tetranyble\Kinship\Tests\Fixtures\TemporaryGrantSource;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class CompiledAuthorizationTest extends WorkspacePackageTestCase
{
    // Deliberately not RefreshDatabase: its surrounding transaction disables persistent snapshots.
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.snapshot_cache', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    public function test_all_sources_share_one_cold_query_and_zero_warm_queries(): void
    {
        $root = $this->unit('region');
        $ikeja = $this->unit('ikeja', $root);
        $lekki = $this->unit('lekki', $root);
        $user = $this->user();
        $user->assignPermissions($this->permission('direct.view'));
        $user->assignRoles($this->role('officer', 'role.view'));
        $group = Group::create(['name' => 'finance', 'workspace_id' => 'a']);
        $group->addMembers($user)->givePermissionTo($this->permission('group.view'));
        $group->assignRoles($this->role('group_role', 'group.role.view'));
        $manager = $this->role('manager', 'payment.approve');
        $manager->inherits($this->role('reviewer', 'payment.review'));
        $user->assignRoleAt($manager, $ikeja, includeDescendants: true);
        $desk = $this->unit('desk', $ikeja);

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue($user->hasPermissionAt('payment.review', $desk));
        $this->assertCount(1, DB::getQueryLog());
        app(AuthorizationSnapshotResolver::class)->forget(); // simulate a new request
        DB::flushQueryLog();
        $this->assertTrue($user->hasAllPermissions('direct.view', 'role.view', 'group.view', 'group.role.view'));
        $this->assertTrue($user->hasPermissionAt('payment.approve', $ikeja));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $lekki));
        $this->assertFalse($user->hasPermission('payment.approve'));
        $this->assertTrue($user->hasPermissionAt('group.view', $lekki));
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_future_activation_and_expiry_rebuild_at_boundary_without_scheduler(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user();
        $start = now()->startOfSecond()->addSeconds(20);
        $end = $start->copy()->addSeconds(20);
        $user->assignRoleAt($this->role('approver', 'payment.approve'), $unit, startsAt: $start, expiresAt: $end);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
        $this->travelTo($start);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $this->travelTo($end);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
        $this->travelBack();
    }

    public function test_overlapping_grants_survive_expiration_and_revocation_of_one_source(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user();
        $permanent = $this->role('manager', 'payment.approve');
        $temporary = $this->role('temporary', 'payment.approve');
        $end = now()->startOfSecond()->addSeconds(20);
        $user->assignRoleAt($permanent, $unit)->assignRoleAt($temporary, $unit, expiresAt: $end);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $this->travelTo($end);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $user->removeRoleAt($permanent, $unit);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
        $this->travelBack();
    }

    public function test_warm_scope_invalidation_on_move_and_inheritance_revocation(): void
    {
        $root = $this->unit('root');
        $branch = $this->unit('branch', $root);
        $desk = $this->unit('desk', $branch);
        $other = $this->unit('other', $root);
        $user = $this->user();
        $manager = $this->role('manager', 'payment.approve');
        $reviewer = $this->role('reviewer', 'payment.review');
        $manager->inherits($reviewer);
        $user->assignRoleAt($manager, $branch, includeDescendants: true);
        $this->assertTrue($user->hasPermissionAt('payment.review', $desk));
        $manager->stopsInheriting($reviewer);
        $this->assertFalse($user->hasPermissionAt('payment.review', $desk));
        $this->assertTrue($user->hasPermissionAt('payment.approve', $desk));
        $desk->update(['parent_id' => $other->id]);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $desk));
    }

    public function test_deleted_units_and_users_cannot_reuse_cached_global_grants(): void
    {
        $unit = $this->unit('branch');
        $staleUnit = Unit::findOrFail($unit->id);
        $user = $this->user()->assignPermissions($this->permission('payment.view'));
        $staleUser = OrganizationUser::findOrFail($user->id);
        $this->assertTrue($staleUser->hasPermissionAt('payment.view', $staleUnit));
        $unit->delete();
        $this->assertFalse($staleUser->hasPermissionAt('payment.view', $staleUnit));
        $user->delete();
        $this->assertFalse($staleUser->hasPermission('payment.view'));
    }

    public function test_rollback_never_publishes_uncommitted_grants(): void
    {
        $unit = $this->unit('finance');
        $user = $this->user();
        $role = $this->role('manager', 'payment.approve');
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
        DB::beginTransaction();
        try {
            $user->assignRoleAt($role, $unit);
            $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        } finally {
            DB::rollBack();
        }
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
    }

    public function test_missing_generation_cannot_resurrect_old_snapshot(): void
    {
        $unit = $this->unit('branch');
        $user = $this->user();
        $role = $this->role('manager', 'payment.approve');
        $user->assignRoleAt($role, $unit);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $user->removeRoleAt($role, $unit);
        Cache::forget(app(PermissionCacheKeys::class)->subjectVersion($user, 'a'));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
    }

    public function test_legacy_custom_grant_source_participates_in_one_query(): void
    {
        Schema::create('team_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('user_id');
        });
        Schema::create('permission_team', function (Blueprint $table): void {
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('permission_id');
        });
        config(['kinship.permission_sources' => [TeamPermissionGrantSource::class, DatabasePermissionGrantSource::class]]);
        $user = $this->user();
        $unit = $this->unit('branch');
        $permission = $this->permission('team.view');
        DB::table('team_user')->insert(['team_id' => 10, 'user_id' => $user->id]);
        DB::table('permission_team')->insert(['team_id' => 10, 'permission_id' => $permission->id]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue($user->hasPermissionAt('team.view', $unit));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_structured_sources_keep_their_scope_and_expiration(): void
    {
        Schema::create('external_grants', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id');
            $table->string('workspace_id');
            $table->string('name');
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('expires_at')->nullable();
        });
        config(['kinship.permission_sources' => [DatabasePermissionGrantSource::class, TemporaryGrantSource::class]]);
        $user = $this->user();
        $unit = $this->unit('branch');
        $other = $this->unit('other');
        $start = now()->startOfSecond()->addSeconds(20);
        $end = $start->copy()->addSeconds(20);
        DB::table('external_grants')->insert([
            'user_id' => $user->id, 'workspace_id' => 'a', 'name' => 'external.approve',
            'unit_id' => $unit->id, 'starts_at' => $start->copy()->utc()->format('Y-m-d H:i:s'),
            'expires_at' => $end->copy()->utc()->format('Y-m-d H:i:s'),
        ]);
        $this->assertFalse($user->hasPermissionAt('external.approve', $unit));
        $this->travelTo($start);
        $this->assertTrue($user->hasPermissionAt('external.approve', $unit));
        $this->assertFalse($user->hasPermission('external.approve'));
        $this->assertFalse($user->hasPermissionAt('external.approve', $other));
        $this->travelTo($end);
        $this->assertFalse($user->hasPermissionAt('external.approve', $unit));
        $this->travelBack();
    }

    public function test_request_consistent_mode_still_invalidates_after_local_mutation(): void
    {
        config(['kinship.organization.request_snapshot' => true]);
        $unit = $this->unit('branch');
        $user = $this->user();
        $role = $this->role('manager', 'payment.approve');
        $user->assignRoleAt($role, $unit);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $user->removeRoleAt($role, $unit);
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
    }

    public function test_commit_rotates_generation_after_nested_transaction(): void
    {
        $unit = $this->unit('branch');
        $user = $this->user();
        $role = $this->role('manager', 'payment.approve');
        $user->assignRoleAt($role, $unit);
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $versionKey = app(PermissionCacheKeys::class)->subjectVersion($user, 'a');
        DB::beginTransaction();
        try {
            $user->removeRoleAt($role, $unit);
            $preCommit = Cache::get($versionKey);
            $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
            DB::commit();
        } catch (\Throwable $error) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            throw $error;
        }
        $this->assertNotSame($preCommit, Cache::get($versionKey));
        $this->assertFalse($user->hasPermissionAt('payment.approve', $unit));
    }

    public function test_strict_live_mode_still_collects_grants_in_one_query(): void
    {
        config(['kinship.organization.snapshot_cache' => false]);
        $unit = $this->unit('branch');
        $user = $this->user()->assignRoleAt($this->role('manager', 'payment.approve'), $unit);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue($user->hasPermissionAt('payment.approve', $unit));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    private function permission(string $name): Permission
    {
        return Permission::firstOrCreate(['name' => $name]);
    }

    private function role(string $name, string $permission): Role
    {
        return Role::create(['name' => $name, 'workspace_id' => 'a'])->givePermissionTo($this->permission($permission));
    }

    private function unit(string $slug, ?Unit $parent = null): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => 'a', 'slug' => 'branch'], ['name' => 'Branch']);

        return Unit::create(['workspace_id' => 'a', 'unit_type_id' => $type->id, 'name' => $slug, 'slug' => $slug, 'parent_id' => $parent?->id]);
    }

    private function user(): OrganizationUser
    {
        return OrganizationUser::create(['name' => 'James', 'email' => 'james@example.test', 'workspace_id' => 'a']);
    }
}
