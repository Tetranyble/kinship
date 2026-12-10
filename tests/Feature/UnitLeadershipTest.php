<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;
use Tetranyble\Kinship\Administration\ManagementService;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Support\ManagementPermissions;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

/** Overlay this file on the full Kinship development checkout (public archives omit the harness). */
class UnitLeadershipTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.organization.position_authorization', false);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.audit.persist', true);
        $app['config']->set('kinship.audit.dispatch_events', false);
    }

    private function user(string $name, string $workspace = 'a'): OrganizationUser
    {
        return OrganizationUser::create(['name' => $name, 'email' => $name.'@example.test', 'workspace_id' => $workspace]);
    }

    private function unit(string $workspace = 'a'): Unit
    {
        return Unit::factory()->ofType(UnitType::factory()->forWorkspace($workspace)->create())->create();
    }

    public function test_substantive_leadership_follows_membership_and_not_permission(): void
    {
        $unit = $this->unit();
        $position = Position::factory()->forUnit($unit)->create();
        $sarah = $this->user('sarah');
        $james = $this->user('james');
        $unit->setHeadPosition($position);
        $this->assertNull($unit->head());
        $old = Membership::factory()->forUser($sarah)->forPosition($position)->active()->create();
        $this->assertTrue($unit->head()->is($sarah));
        $this->assertTrue($sarah->isHeadOf($unit));
        $this->assertCount(1, $sarah->headedUnits());
        Permission::create(['name' => 'payment.approve']);
        $this->assertFalse($sarah->hasPermissionAt('payment.approve', $unit));
        $old->update(['status' => 'ended', 'ends_at' => now()]);
        $this->assertFalse($sarah->isUnitHead());
        Membership::factory()->forUser($james)->forPosition($position)->active()->create(['starts_at' => now()]);
        $this->assertTrue($unit->head()->is($james));
        $this->assertDatabaseHas('activities', ['type' => 'unit.leadership.membership_updated']);
    }

    public function test_overlapping_head_is_rejected_and_future_successor_allowed(): void
    {
        $unit = $this->unit();
        $position = Position::factory()->forUnit($unit)->create();
        $unit->setHeadPosition($position);
        $now = now()->startOfSecond();
        $end = $now->copy()->addDay();
        $first = Membership::factory()->forUser($this->user('first'))->forPosition($position)->active()->create(['ends_at' => $end]);
        $second = $this->user('second');
        try {
            Membership::factory()->forUser($second)->forPosition($position)->active()->create(['starts_at' => $now]);
            $this->fail('Overlapping appointment was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('must not overlap', $exception->getMessage());
        }
        $this->assertDatabaseCount('memberships', 1);
        Membership::factory()->forUser($second)->forPosition($position)->active()->create(['starts_at' => $end]);
        $this->assertTrue($unit->headMembership()->is($first));
        $this->travelTo($end);
        $this->assertTrue($unit->head()->is($second));
        $this->travelBack();
    }

    public function test_designation_rejects_wrong_unit_and_ambiguous_position(): void
    {
        $unit = $this->unit();
        $foreign = Position::factory()->forUnit($this->unit())->create();
        try {
            $unit->setHeadPosition($foreign);
            $this->fail('Wrong unit position was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('same unit', $exception->getMessage());
        }
        $position = Position::factory()->forUnit($unit)->create();
        foreach (['first', 'second'] as $name) {
            Membership::factory()->forUser($this->user($name))->forPosition($position)->active()->create();
        }
        $this->expectExceptionMessage('must not overlap');
        $unit->setHeadPosition($position);
    }

    public function test_acting_head_window_and_suspension_fallback(): void
    {
        $unit = $this->unit();
        $headPosition = Position::factory()->forUnit($unit)->create();
        $unit->setHeadPosition($headPosition);
        $sarah = $this->user('sarah');
        $peter = $this->user('peter');
        Membership::factory()->forUser($sarah)->forPosition($headPosition)->active()->create();
        $membership = Membership::factory()->forUser($peter)->forUnit($unit)->active()->create();
        $start = now()->startOfSecond()->addHour();
        $end = $start->copy()->addHour();
        $unit->appointActingHead($peter, $start, $end);
        $this->assertNull($unit->actingHead());
        $this->assertTrue($unit->effectiveHead()->is($sarah));
        $this->travelTo($start);
        $this->assertTrue($unit->head()->is($sarah));
        $this->assertTrue($unit->effectiveHead()->is($peter));
        $membership->update(['status' => 'suspended']);
        $this->assertTrue($unit->effectiveHead()->is($sarah));
        $membership->update(['status' => 'active']);
        $this->assertTrue($unit->effectiveHead()->is($peter));
        $this->travelTo($end);
        $this->assertTrue($unit->effectiveHead()->is($sarah));
        $unit->clearActingHead();
        $this->travelBack();
    }

    public function test_managed_designation_requires_permission_and_records_actor(): void
    {
        config(['kinship.management.enabled' => true]);
        $actor = $this->user('admin');
        $unit = $this->unit();
        $position = Position::factory()->forUnit($unit)->create();
        Permission::firstOrCreate(['name' => ManagementPermissions::name('roles.create')]);
        $service = app(ManagementService::class);
        try {
            $service->setHeadPosition($actor, $unit, $position);
            $this->fail('Missing permission accepted.');
        } catch (AuthorizationException) {
            $this->assertNull($unit->headPosition());
        }
        $actor->assignPermissions(Permission::firstOrCreate(['name' => ManagementPermissions::name('units.set_head_position')]));
        $service->setHeadPosition($actor, $unit, $position);
        $this->assertTrue($unit->headPosition()->is($position));
        $this->assertDatabaseHas('activities', ['type' => 'unit.leadership.designated', 'actor_id' => (string) $actor->getKey()]);
    }
}
