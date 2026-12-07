<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class ActivityEventOnlyTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.audit.persist', false);
        $app['config']->set('kinship.audit.dispatch_events', true);
    }

    public function test_event_only_requires_no_activity_table_and_respects_transactions(): void
    {
        $this->assertFalse(Schema::hasTable('activities'));
        $this->assertFalse(Schema::hasTable('audit_logs'));
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $events = [];
        Event::listen(ActivityOccurred::class, function (ActivityOccurred $event) use (&$events): void {
            $events[] = $event;
        });
        $id = DB::transaction(function () use ($role, &$events) {
            $id = app(AuditLog::class)->record($role, 'a', 'example.created');
            $this->assertSame([], $events);

            return $id;
        });
        $this->assertCount(1, $events);
        $this->assertSame($id, $events[0]->uuid);
        $this->assertFalse($events[0]->persisted);
        $this->assertSame($id, $events[0]->toArray()['uuid']);
        DB::beginTransaction();
        app(AuditLog::class)->record($role, 'a', 'example.rolled_back');
        DB::rollBack();
        $this->assertCount(1, $events);
        config(['kinship.audit.enabled' => false]);
        $this->assertNull(app(AuditLog::class)->record($role, 'a', 'example.disabled'));
        $this->assertCount(1, $events);
    }
}
