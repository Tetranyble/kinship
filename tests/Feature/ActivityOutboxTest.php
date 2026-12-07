<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tetranyble\Kinship\Audit\ActivityOutbox;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\PackageTestCase;
use Tetranyble\Kinship\Tests\UsesHardeningDatabase;

class ActivityOutboxTest extends PackageTestCase
{
    use MigratesPackageDatabase;
    use UsesHardeningDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $this->configureHardeningDatabase($app);
        $app['config']->set('kinship.workspace.enabled', false);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.audit.persist', true);
        $app['config']->set('kinship.audit.dispatch_events', true);
        $app['config']->set('kinship.audit.delivery', 'outbox');
        $app['config']->set('kinship.audit.protect_storage', true);
    }

    public function test_activity_and_outbox_are_atomic_and_delivery_is_explicit(): void
    {
        $role = Role::create(['name' => 'manager']);
        $events = [];
        Event::listen(ActivityOccurred::class, function ($event) use (&$events) {
            $events[] = $event;
        });
        DB::beginTransaction();
        try {
            app(AuditLog::class)->record($role, null, 'test.rollback');
            $this->assertDatabaseCount('activities', 1);
            $this->assertDatabaseCount('activity_outbox', 1);
            $this->assertSame([], $events);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('activities', 0);
        $this->assertDatabaseCount('activity_outbox', 0);
        $id = app(AuditLog::class)->record($role, null, 'test.commit');
        $this->assertDatabaseHas('activities', ['uuid' => $id]);
        $this->assertDatabaseHas('activity_outbox', ['uuid' => $id]);
        $this->assertSame([], $events);
        $this->artisan('kinship:outbox:drain')->assertExitCode(0);
        $this->assertCount(1, $events);
        $this->assertSame($id, $events[0]->uuid);
        $this->assertSame(0, app(ActivityOutbox::class)->drain()['delivered']);
    }

    public function test_failed_listener_is_retried_and_expired_lease_is_recoverable(): void
    {
        $role = Role::create(['name' => 'manager']);
        $id = app(AuditLog::class)->record($role, null, 'test.retry');
        $outbox = app(ActivityOutbox::class);
        $first = $outbox->claim(1);
        $this->assertSame($id, $first->uuid);
        $this->assertNull($outbox->claim(1));
        DB::table('activity_outbox')->where('uuid', $id)->update(['leased_until' => now()->utc()->subMinute()->format('Y-m-d H:i:s.u')]);
        $second = $outbox->claim();
        $this->assertNotSame($first->lease_token, $second->lease_token);
        $this->assertFalse($outbox->acknowledge($first));
        $this->assertTrue($outbox->retry($second));
        DB::table('activity_outbox')->where('uuid', $id)->update(['available_at' => now()->utc()->subMinute()->format('Y-m-d H:i:s.u')]);
        $attempts = 0;
        Event::listen(ActivityOccurred::class, function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new \RuntimeException('listener failed');
            }
        });
        $this->assertSame(1, $outbox->drain()['failed']);
        $this->assertNull(DB::table('activity_outbox')->where('uuid', $id)->value('delivered_at'));
        DB::table('activity_outbox')->where('uuid', $id)->update(['available_at' => now()->utc()->subMinute()->format('Y-m-d H:i:s.u')]);
        $this->assertSame(1, $outbox->drain()['delivered']);
        $this->assertNotNull(DB::table('activity_outbox')->where('uuid', $id)->value('delivered_at'));
    }

    public function test_outbox_can_deliver_without_local_activity_persistence(): void
    {
        config(['kinship.audit.persist' => false]);
        $role = Role::create(['name' => 'manager']);
        $id = app(AuditLog::class)->record($role, null, 'test.event_only');
        $this->assertDatabaseCount('activities', 0);
        $event = ActivityOutbox::decode(DB::table('activity_outbox')->where('uuid', $id)->value('payload'));
        $this->assertFalse($event->persisted);
        $this->assertSame($id, $event->uuid);
    }

    public function test_database_storage_guard_rejects_raw_activity_update(): void
    {
        $role = Role::create(['name' => 'manager']);
        $uuid = app(AuditLog::class)->record($role, null, 'test.immutable');
        $this->expectException(QueryException::class);
        DB::table('activities')->where('uuid', $uuid)->update(['description' => 'tampered']);
    }
}
