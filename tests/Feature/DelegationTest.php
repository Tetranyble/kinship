<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tetranyble\Kinship\Cache\AuthorizationSnapshotResolver;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\DenyDelegationPolicy;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class DelegationTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.snapshot_cache', true);
        $app['config']->set('kinship.delegations.enabled', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
    }

    public function test_delegation_is_exact_scope_and_uses_one_cold_query(): void
    {
        $root = $this->unit('ikeja');
        $child = $this->unit('desk', $root);
        $other = $this->unit('lekki');
        $issuer = $this->user('issuer');
        $recipient = $this->user('recipient');
        $issuer->assignRoleAt($this->role('manager', 'payment.approve', 'kinship.delegate'), $root, includeDescendants: true);
        $issuer->delegatePermissionAt($recipient, 'payment.approve', $root, now()->addDays(2));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $root));
        $this->assertCount(1, DB::getQueryLog());
        app(AuthorizationSnapshotResolver::class)->forget();
        DB::flushQueryLog();
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $root));
        $this->assertFalse($recipient->hasPermissionAt('payment.approve', $child));
        $this->assertFalse($recipient->hasPermissionAt('payment.approve', $other));
        $this->assertFalse($recipient->hasPermission('payment.approve'));
        $this->assertFalse($recipient->hasPermissionAt('kinship.delegate', $root));
        $this->assertCount(0, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_future_delegation_is_clipped_by_issuer_control_expiry(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer');
        $recipient = $this->user('recipient');
        $start = now()->startOfSecond()->addSeconds(10);
        $controlEnd = $start->copy()->addSeconds(10);
        $issuer->assignRoleAt($this->role('approver', 'payment.approve'), $unit);
        $issuer->assignRoleAt($this->role('delegate', 'kinship.delegate'), $unit, expiresAt: $controlEnd);
        $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, $controlEnd->copy()->addMinutes(5), $start);
        try {
            $this->assertFalse($recipient->hasPermissionAt('payment.approve', $unit));
            $this->travelTo($start);
            $this->assertTrue($recipient->hasPermissionAt('payment.approve', $unit));
            $this->travelTo($controlEnd);
            $this->assertFalse($recipient->hasPermissionAt('payment.approve', $unit));
        } finally {
            $this->travelBack();
        }
    }

    public function test_grantor_revocation_invalidates_a_warm_recipient_snapshot(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer');
        $recipient = $this->user('recipient');
        $permission = $this->permission('payment.approve');
        $issuer->assignPermissions($permission, $this->permission('kinship.delegate'));
        $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, now()->addDay());
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $unit));
        $issuer->removePermissions($permission);
        app(AuthorizationSnapshotResolver::class)->forget();
        $this->assertFalse($recipient->hasPermissionAt('payment.approve', $unit));
    }

    public function test_revocation_is_issuer_only_and_preserves_other_grants(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer');
        $recipient = $this->user('recipient');
        $issuer->assignPermissions($this->permission('payment.approve'), $this->permission('kinship.delegate'));
        $role = $this->role('approver', 'payment.approve');
        $recipient->assignRoleAt($role, $unit);
        $id = $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, now()->addDay());
        $this->assertFalse($recipient->revokeDelegation($id));
        $this->assertTrue($issuer->revokeDelegation($id));
        $this->assertFalse($issuer->revokeDelegation($id));
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $unit));
        $recipient->removeRoleAt($role, $unit);
        $this->assertFalse($recipient->hasPermissionAt('payment.approve', $unit));
    }

    public function test_recipient_cannot_redelegate_even_with_independent_control_permission(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer');
        $recipient = $this->user('recipient');
        $third = $this->user('third');
        $control = $this->permission('kinship.delegate');
        $issuer->assignPermissions($this->permission('payment.approve'), $control);
        $recipient->assignPermissions($control);
        $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, now()->addDay());
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $unit));
        $this->expectException(RuntimeException::class);
        $recipient->delegatePermissionAt($third, 'payment.approve', $unit, now()->addDay());
    }

    public function test_delegation_requires_control_permission(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer')->assignPermissions($this->permission('payment.approve'));
        $this->expectException(RuntimeException::class);
        $issuer->delegatePermissionAt($this->user('recipient'), 'payment.approve', $unit, now()->addDay());
    }

    public function test_control_permission_cannot_itself_be_delegated(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer')->assignPermissions($this->permission('kinship.delegate'));
        $this->expectException(RuntimeException::class);
        $issuer->delegatePermissionAt($this->user('recipient'), 'kinship.delegate', $unit, now()->addDay());
    }

    public function test_cross_workspace_recipient_is_rejected(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer')->assignPermissions($this->permission('payment.approve'), $this->permission('kinship.delegate'));
        $this->expectException(RuntimeException::class);
        $issuer->delegatePermissionAt($this->user('foreign', 'b'), 'payment.approve', $unit, now()->addDay());
    }

    public function test_grantor_deletion_invalidates_recipient(): void
    {
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer')->assignPermissions($this->permission('payment.approve'), $this->permission('kinship.delegate'));
        $recipient = $this->user('recipient');
        $issuer->delegatePermissionAt($recipient, 'payment.approve', $unit, now()->addDay());
        $this->assertTrue($recipient->hasPermissionAt('payment.approve', $unit));
        $issuer->delete();
        $this->assertFalse($recipient->hasPermissionAt('payment.approve', $unit));
    }

    public function test_host_policy_can_reject_issuance(): void
    {
        config(['kinship.delegations.policy' => DenyDelegationPolicy::class]);
        $unit = $this->unit('finance');
        $issuer = $this->user('issuer')->assignPermissions($this->permission('payment.approve'), $this->permission('kinship.delegate'));
        $this->expectException(RuntimeException::class);
        $issuer->delegatePermissionAt($this->user('recipient'), 'payment.approve', $unit, now()->addDay());
    }

    public function test_disabled_feature_refuses_issuance(): void
    {
        config(['kinship.delegations.enabled' => false]);
        $this->expectException(RuntimeException::class);
        $this->user('issuer')->delegatePermissionAt($this->user('recipient'), 'payment.approve', $this->unit('finance'), now()->addDay());
    }

    private function permission(string $name): Permission
    {
        return Permission::firstOrCreate(['name' => $name]);
    }

    private function role(string $name, string ...$permissions): Role
    {
        return Role::create(['name' => $name, 'workspace_id' => 'a'])
            ->givePermissionTo(...array_map(fn ($permission) => $this->permission($permission), $permissions));
    }

    private function unit(string $slug, ?Unit $parent = null): Unit
    {
        $type = UnitType::firstOrCreate(['workspace_id' => 'a', 'slug' => 'branch'], ['name' => 'Branch']);

        return Unit::create(['workspace_id' => 'a', 'unit_type_id' => $type->id, 'name' => $slug, 'slug' => $slug, 'parent_id' => $parent?->id]);
    }

    private function user(string $name, string $workspace = 'a'): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }
}
