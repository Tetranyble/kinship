<?php

namespace Tetranyble\Kinship\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Audit\ResourceReference;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Tests\Fixtures\ActivityResource;
use Tetranyble\Kinship\Tests\Fixtures\OrganizationUser;
use Tetranyble\Kinship\Tests\MigratesPackageDatabase;
use Tetranyble\Kinship\Tests\WorkspacePackageTestCase;

class AuditLogTest extends WorkspacePackageTestCase
{
    use MigratesPackageDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('kinship.organization.enabled', true);
        $app['config']->set('kinship.audit.enabled', true);
        $app['config']->set('kinship.models.user', OrganizationUser::class);
    }

    public function test_reference_disambiguates_models_and_workspaces(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $log = app(AuditLog::class);
        $ref = ResourceReference::for($role, 'a');
        $log->record($role, 'a', 'example.created');
        $log->record($role, 'a', 'example.updated');
        $this->assertSame(2, $log->timeline('a', $ref)->count());
        $this->assertSame(0, $log->timeline('b', $ref)->count());
        $this->assertNotSame($ref, ResourceReference::fromIdentity('a', 'different-model', $role->getKey()));
    }

    public function test_audit_write_rolls_back_with_transaction(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        DB::beginTransaction();
        try {
            app(AuditLog::class)->record($role, 'a', 'example.updated');
            $this->assertDatabaseCount('activities', 1);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('activities', 0);
    }

    public function test_managed_grants_and_inheritance_are_audited(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $child = Role::create(['name' => 'officer', 'workspace_id' => 'a']);
        $type = UnitType::create(['workspace_id' => 'a', 'slug' => 'branch', 'name' => 'Branch']);
        $unit = Unit::create(['workspace_id' => 'a', 'unit_type_id' => $type->id, 'name' => 'Ikeja', 'slug' => 'ikeja']);
        $user = OrganizationUser::create(['name' => 'Test', 'email' => 'test@example.test', 'workspace_id' => 'a']);
        $role->inherits($child);
        $role->inherits($child);
        $user->assignRoleAt($role, $unit);
        $user->removeRoleAt($role, $unit);
        $role->stopsInheriting($child);
        $this->assertSame(['role.scoped.revoked', 'role.scoped.assigned'], app(AuditLog::class)->timeline('a', ResourceReference::for($user, 'a'))->pluck('type')->all());
        $this->assertSame(['role.inheritance.removed', 'role.inheritance.added'], app(AuditLog::class)->timeline('a', ResourceReference::for($role, 'a'))->pluck('type')->all());
    }

    public function test_arbitrary_model_uses_workspace_reference_and_activity_model(): void
    {
        Schema::create('activity_resources', function (Blueprint $table): void {
            $table->id();
            $table->string('workspace_id');
            $table->string('title');
            $table->string('secret');
        });
        $resource = ActivityResource::create(['workspace_id' => 'a', 'title' => 'Original', 'secret' => 'hidden']);
        $ref = $resource->auditReference();
        $this->assertSame('a', $resource->auditWorkspace());
        $this->assertSame($ref, $resource->audit_ref);
        $this->assertSame($ref, $resource->activityReference());
        $this->assertSame($ref, $resource->activityTimeline()->value('reference'));
        $this->assertSame($ref, $resource->append('audit_ref')->toArray()['audit_ref']);
        $this->assertSame($ref, ResourceReference::for($resource, 'a'));
        $resource->update(['secret' => 'different']);
        $this->assertSame(1, $resource->activityTimeline()->count());
        $resource->update(['title' => 'New']);
        $event = $resource->activityTimeline()->firstOrFail();
        $this->assertInstanceOf(Activity::class, $event);
        $this->assertSame(['before' => ['title' => 'Original'], 'after' => ['title' => 'New']], $event->changes);
        $resource->recordActivity('example.approved', meta: ['approved' => true]);
        $this->assertSame(3, $resource->auditTimeline()->count());
        $this->assertSame(0, app(AuditLog::class)->timeline('b', $ref)->count());
        $resource->delete();
        $this->assertSame(4, app(AuditLog::class)->timeline('a', $ref)->count());
        $this->assertFalse(Schema::hasTable('audit_logs'));
    }

    public function test_activity_model_rejects_eventful_updates(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        app(AuditLog::class)->record($role, 'a', 'example.created');
        $event = Activity::query()->firstOrFail();
        $event->description = 'tampered';
        $this->expectException(\LogicException::class);
        $event->save();
    }

    public function test_activity_event_matches_persisted_record_after_commit(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $events = [];
        Event::listen(ActivityOccurred::class, function (ActivityOccurred $event) use (&$events): void {
            $events[] = $event;
        });
        $id = DB::transaction(function () use ($role, &$events) {
            $id = app(AuditLog::class)->record($role, 'a', 'example.updated', changes: ['after' => ['name' => 'manager']]);
            $this->assertSame([], $events);
            $this->assertSame($id, Activity::query()->value('uuid'));

            return $id;
        });
        $this->assertCount(1, $events);
        $this->assertSame($id, $events[0]->uuid);
        $this->assertTrue($events[0]->persisted);
        $this->assertSame(ResourceReference::for($role, 'a'), $events[0]->reference);
        $this->assertSame($events[0]->reference, Activity::query()->value('reference'));
        $this->assertFalse(property_exists($events[0], 'attributes'));
        $this->assertFalse(property_exists($events[0], 'actorReference'));
        $this->assertNull($events[0]->actorId);
        $this->assertNull($events[0]->actorType);
        $this->assertSame(['after' => ['name' => 'manager']], $events[0]->changes);
        DB::beginTransaction();
        app(AuditLog::class)->record($role, 'a', 'example.rolled_back');
        DB::rollBack();
        $this->assertCount(1, $events);
        $this->assertDatabaseCount('activities', 1);
    }

    public function test_actor_identity_and_global_timeline(): void
    {
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $actor = OrganizationUser::create(['name' => 'Actor', 'email' => 'actor@example.test', 'workspace_id' => 'a']);
        $log = app(AuditLog::class);
        $id = $log->record($role, 'a', 'example.manual', actor: $actor);
        $ref = ResourceReference::for($role, 'a');
        $row = $log->timeline('a', $ref)->firstOrFail();
        $this->assertSame($id, $row->uuid);
        $this->assertSame($actor->getMorphClass(), $row->actor_type);
        $this->assertSame((string) $actor->getKey(), $row->actor_id);
        $this->assertFalse(Schema::hasColumn('activities', 'actor_reference'));
        // Explicit global activity is a trusted service operation, not an authorization fallback.
        $globalId = $log->record($role, null, 'example.global');
        $globalRef = ResourceReference::for($role, null);
        $this->assertSame(ResourceReference::for($role, ResourceReference::globalScope()), $globalRef);
        $this->assertNotSame($ref, $globalRef);
        $this->assertNull($log->timeline(null, $globalRef)->firstOrFail()->workspace_id);
        $this->assertSame($globalId, $log->timeline(ResourceReference::globalScope(), $globalRef)->value('uuid'));
        $this->assertSame(0, $log->timeline('a', $globalRef)->count());
        $this->assertSame(0, $log->timeline(null, $ref)->count());
    }

    public function test_persistence_without_event_dispatch(): void
    {
        config(['kinship.audit.dispatch_events' => false]);
        Event::fake([ActivityOccurred::class]);
        $role = Role::create(['name' => 'manager', 'workspace_id' => 'a']);
        $id = app(AuditLog::class)->record($role, 'a', 'example.created');
        $this->assertSame($id, Activity::query()->value('uuid'));
        Event::assertNotDispatched(ActivityOccurred::class);
    }
}
