# Models, data and audit

## Public ULIDs and repositories

Every independently addressable package-owned entity has an internal integer primary key and a separate public `uuid` column (unique non-null ULID). Activities already had one. Memberships have an independent lifecycle; delegations have independently revocable records. They receive ULIDs as well. Permission restrictions also have public ULIDs and a repository. The seven pivot tables (including `position_role`), `role_assignments` and `role_inheritance` retain their existing relationship keys. No changes to foreign keys or the four-column permission grant contract.

The consolidated development baseline declares ULIDs directly in each entity creation migration. There are no backfill or column-alteration migrations. Rebuild disposable development schemas only; applications with existing data need a separate upgrade plan. See [Migration baseline and domain events](models-data-and-audit.md). Core/organization migrations use the default database connection; activities use the configured role connection. Raw inserts and event-suppressed saves bypass Eloquent generation; supply a valid ULID yourself for trusted raw inserts. The Uuidable trait merges uuid into fillable, generates it only when null on creation, and preserves a supplied value. It validates canonical uppercase ULIDs on creation and whenever uuid changes on update (null is generated on creation only). Invalid values throw InvalidArgumentException. Valid changes remain allowed; keep public identifiers stable through trusted application inputs. Repository UUID lookups use the same validator. Bulk writes and event-suppressed saves bypass model validation.

Package models use `getRouteKeyName(): string` returning `uuid`; `getKeyName()` remains `id`. Route model binding now expects ULIDs, so existing integer URLs should be migrated. For host-owned group models using `IsGroup`, creation fills UUID if its table has that column; existing custom route behavior is unchanged unless the model opts into `Uuidable` or implements its own route key. No changes to host-owned user/workspace schema. ULIDs are identifiers, not authorization tokens. Public API resources should explicitly serialize `uuid` instead of exposing integer IDs or relationships indiscriminately. Resource audit references still use the original identity algorithm so existing timelines do not break.

### Repository architecture

The shared `Readable`, `Persistence`, `ReadRepository`, `BaseRepository` and `Searchable` abstractions support small entity-specific Eloquent repositories. All classes are autowirable by Laravel. Role, Permission and Group honor `KinshipModels` configuration; structure and Activity repositories use the package models. Repository constructors use the configured model at resolution time. Do not retain repositories across configuration changes or requests that switch database connections.

```php
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;

$roles = app(RoleRepository::class);
$role = $roles->findByUuidAtOrFail($uuid, $trustedWorkspaceId);
$roles->update($role, ['label' => 'Reviewer']);
$roles->attachPermission($role, $permission);
```

`find`, `findOrFail`, `findBy`, `findByUuid`, `all`, `paginate`, `count`, `exists`, `chunk` are shared reads. `create`, `update`, `delete`, `findOrCreate`, `updateOrCreate`, `firstOrNew`, `fresh`, `refresh` and `transaction` belong to the writable persistence contract. All queries begin with a fresh builder. Role, Group and Permission additionally support search and soft-deletion operations (host-owned group must use SoftDeletes for those operations). Units, UnitTypes and Positions support search; membership supports `activeAt`; units support `childrenOf`. No generic repository for pivot tables: relation APIs preserve existing validation and cache invalidation. Repositories are trusted storage access, **not authorization policies**. `findByUuid` is an unscoped internal lookup. Use `findByUuidAt`, `findByUuidAtOrFail` or `forWorkspace` with a trusted resolved workspace for workspace-bound entities. Middleware still must authorize the actor and resource. Activity has an explicit null global scope. Search columns and generic query methods are for trusted application code; do not pass arbitrary client-selected identifiers to them.

ActivityRepository implements only the read contract and has an internal append method used by `AuditLog` after validation. There is no generic create/update/delete API for historical activity. Event-only installations do not require a table, and the application owns timeline retrieval in that mode.

DelegationRepository is a specialized query repository without an Eloquent model (a service-managed relationship). It offers issuer/workspace-filtered UUID lookup and supports the existing transactional service. Public delegation IDs can be requested without breaking the existing integer-ID API:

```php
$uuid = $grantor->delegatePermissionAt(
    to: $grantee, permission: 'payment.approve', scope: $unit,
    expiresAt: now()->addDay(), returnUuid: true,
);
$grantor->revokeDelegation($uuid);
```

Mutation services keep transactions, locks, actor checks, cache invalidation and audit delivery. The repositories do not replace specialized SQL grant collectors, relationship/pivot operations, host-model queries or domain hierarchy validation. The repository abstraction is separate from the specialized authorization compiler and CTEs; see [compiled authorization](authorization-and-caching.md).

### Verification

`python3 benchmarks/check-repository-coverage.py`; `php benchmarks/check-activity-delivery.php`; `vendor/bin/phpunit --filter PublicUuidRepositoryTest`; `composer check`. Source/syntax checks are not a substitute for Laravel integration and production database migration tests.

## Factories and authorization fixtures

All nine non-pivot concrete package models and seven custom pivot models expose namespaced
Laravel factories through `Model::factory()`. The abstract `StructureModel`
needs no factory. Faker is a development dependency of the consuming application,
not a new runtime dependency of Kinship. Enable and migrate the relevant optional
organization, delegation and activity modules before creating fixtures.

### Organization

```php
use Tetranyble\Kinship\Models\{UnitType, Unit, Position, Membership};

$type = UnitType::factory()->forWorkspace($workspace)->branch()->create();
$branch = Unit::factory()->ofType($type)->root()->create();
$department = Unit::factory()->childOf($branch)->create();
$position = Position::factory()->forUnit($department)->create();
$membership = Membership::factory()->forUser($user)
    ->forPosition($position)->primary()->active()->create();
```

`forWorkspace()` accepts a workspace contract, integer/string identifier or null
in global mode. When workspace mode is enabled, standalone structural factories
require an explicit workspace or a relationship that establishes it. Unit and
position factories create missing parent dependencies within the selected
workspace, including during `make()` when implicit relationships need persisted
keys. Supply existing related models to avoid those inserts. `childOf()` reuses
the parent's unit type unless `ofType()` subsequently supplies another type.
`branch()`, `department()` and `division()` use fixed slugs, so reuse an existing
unit type rather than creating the same named type twice in one workspace.

Memberships require an existing configured user; Kinship does not assume a
host user factory or user schema. Prefer `forUser()` to derive the workspace.
Laravel's `for($user, 'user')` also works with an explicitly selected unit or
workspace. `forPosition()` sets both position and unit. `reportsTo()` sets an
existing supervisor. Available states: `active`, `inactive` (suspended),
`suspended`, `ended`, `expired` (active status, elapsed end date), `future`,
and `primary`. Normal model validation enforces the relationships and dates.

### Pivot fixtures

```php
use Tetranyble\Kinship\Models\Pivots\{GroupPermission, GroupRole, GroupUser,
    PermissionRole, PermissionUser, RoleUser};

PermissionRole::factory()->forRole($role)->forPermission($permission)->create();
RoleUser::factory()->forRole($role)->forUser($user)->create();
PermissionUser::factory()->forPermission($permission)->forUser($user)->create();
GroupPermission::factory()->forGroup($group)->forPermission($permission)->create();
GroupRole::factory()->forGroup($group)->forRole($role)->create();
GroupUser::factory()->forGroup($group)->forUser($user)->create();
```

Explicit persisted endpoints (or equivalent valid foreign key attributes) are
required. Factories use configured model classes, table names, foreign key
columns and the role connection. They validate endpoints and workspace before
saving; `PermissionUser` derives its stored workspace from the user and supports
an explicit `forWorkspace()` assertion. Existing pivot model save/create hooks
remain active, including cache invalidation and applicable events. These are
trusted fixture creation helpers, not actor-authorized mutation endpoints.
They do not retrofit static SoD onto the legacy pivot mutation paths. Use a
fresh user instance for assertions following fixture setup. Do not use standalone
pivot instances to update or delete composite-key assignments; use Kinship's
relationship/mutation APIs. Duplicate pivot creation is rejected by the database
primary key; use regular assignment APIs for idempotent provisioning.

### Activities

```php
use Tetranyble\Kinship\Models\Activity;

$activity = Activity::factory()->forSubject($requisition)
    ->performedBy($user)->denied()->create();
$global = Activity::factory()->forSubject($resource)->global()->system()->create();
```

`forSubject()` resolves the workspace using the subject's activity hook,
package model scope or Kinship authorization context. `global()` explicitly
selects a global activity, a trusted fixture operation. `performedBy()` accepts
an existing Eloquent actor, including integer, UUID and ULID keys; `system()`
clears the actor. `allowed()` and `denied()` set the outcome. The factory
computes the reference through `ResourceReference` rather than a random hash.

`create()` calls the real `AuditLog::record()` service, re-reads the inserted
record and returns a hydrated `Activity` model. The service generates the final
ULID and event timestamp, so do not expect a supplied `uuid` or `occurred_at`
state to control persisted values. Use the test clock when testing timestamps.
The factory does not bypass append-only guards, switch on logging or suppress
configured events. It requires local persistence to be enabled; `make()` can
build an unsaved fixture in event-only mode. Subject and actor models must be
resolvable using their configured morph type and key, and the same-connection
rules of `AuditLog` apply. Use the normal service to test event-only delivery.
The factory is intended for standalone activity records, not relationship trees
or historical import of arbitrary raw activity rows.

### Service-owned tables

```php
use Tetranyble\Kinship\Database\Factories\AuthorizationFixtures;

AuthorizationFixtures::inheritance($manager, $reviewer);
AuthorizationFixtures::scopedRole($user, $manager, $branch,
    expiresAt: now()->addWeek(), includeDescendants: true);
AuthorizationFixtures::delegation($grantor, $recipient, 'payment.approve',
    $branch, now()->addDay());
```

No artificial Eloquent models are introduced for `role_assignments`,
`role_inheritance` or `delegations`. These helpers use the actual services,
including temporal checks, workspace rules, cache invalidation, audit logging
and applicable duty checks. Delegation fixtures require real independent
issuer authority and the configured delegation control permission.

### Position role and restriction fixtures

Enable position authorization and create the related persisted models before creating these fixtures:

```php
use Tetranyble\Kinship\Models\Pivots\PositionRole;
use Tetranyble\Kinship\Models\PermissionRestriction;

PositionRole::factory()->forPosition($position)->forRole($role)->create();
PermissionRestriction::factory()->forUser($user)->forPermission($permission)->forUnit($unit)->create();
```

These are trusted test fixtures, not public management operations. See [position authorization](organization.md).

### Verification

```bash
python3 benchmarks/check-factory-coverage.py
vendor/bin/phpunit --filter 'FactoryTest|ExtendedFactoryTest'
composer check
```

The source-level check confirms all sixteen explicit model/factory bindings.
The integration suite exercises actual Eloquent creation and authorization;
run it in a Composer-installed environment with PDO SQLite. Syntax and
standalone checks alone do not establish framework/runtime compatibility.

## General model activities

Enable `kinship.audit.enabled`, choose a stable `kinship.audit.namespace` for the installation, and run migrations. `kinship.tables.activities` controls the table (default `activities`). The read model is `Tetranyble\Kinship\Models\Activity`. No changes to permission collection or snapshots. Audit is opt-in. The table lives on the configured role connection.

`ResourceReference::for($model, $workspace)` yields `kr_` plus the SHA-256 of a versioned JSON tuple of installation namespace, workspace, morph class and normalized key. The reference is not a secret, credential, or access token. Use stable, unique morph aliases; changing aliases, workspace, namespace, or keys changes the reference. If primary keys are reused, a new resource can share an old reference; use immutable resource keys or a persistent identity registry when reuse must be supported. Hash collisions are theoretically possible but negligible for ordinary use. Models using UUID/ULID need no extra column. Event ULIDs are distinct from subject references.

```php
$ref = ResourceReference::for($requisition, $workspace);
// Expose audit_ref in the resource response after authorization.
$events = app(AuditLog::class)->timeline($workspace, $ref)->cursorPaginate(50);
```

The timeline query is a trusted internal query, not an authorized endpoint. The host MUST derive workspace from authenticated context and authorize the actual resource (including archived/deleted resources if supported). Do not expose arbitrary reference lookups without a policy. A reference alone is not proof of access. No routes are registered.

### Model integration

Any Eloquent model can use `HasAuditTimeline` for manual activity events, without roles, permissions or organization traits. Automatic tracking requires the `Auditable` contract and `LogsAuditChanges` trait. Contract methods are public (PHP interfaces cannot declare protected methods). The trait supplies workspace and actor defaults, with an explicit attribute allowlist required for automatic logging.

```php
use Tetranyble\Kinship\Contracts\Auditable;
use Tetranyble\Kinship\Concerns\LogsAuditChanges;

class Requisition extends Model implements Auditable
{
    use LogsAuditChanges;

    public function auditAttributes(): array
    {
        return ['title', 'amount', 'status', 'approved_by'];
    }
}
```

`auditWorkspace()` uses the existing `AuthorizationContextResolver` and `WorkspaceConfiguration` on the **resource**, not the currently authenticated user. It honors configured mappings and custom resolvers, and returns null when workspaces are disabled (the configured legacy global sentinel remains the hash input). In workspace mode an unresolved resource workspace throws rather than falling back to a global workspace. If a resource stores its workspace indirectly, override the public method to return the canonical scope. Configure `audit.actor_guard` with an explicit Laravel guard (e.g. `api`), or override `auditActor()`; the default null guard means unknown/system actor. This avoids guessing between guards. Both methods remain overridable.

```php
$resource->audit_ref;          // virtual Eloquent accessor, null if no primary key
$resource->auditReference();  // same stable reference, requires identity
$resource->append('audit_ref')->toArray(); // opt-in serialization
$resource->recordActivity('requisition.approved', actor: $user);
$resource->activityTimeline()->cursorPaginate(50);
```

`auditTimeline()` and `activityTimeline()` return Eloquent queries of Activity, not Eloquent relationships (they are scoped to a specific model identity). They cast changes and metadata as arrays. Existing explicit `auditReference($workspace)`, `auditTimeline($workspace)` and `recordAudit($workspace, $type, ...)` methods remain supported for trusted callers; the explicit workspace must match the intended resource scope. `recordActivity()` derives workspace and actor if omitted. The legacy `recordAudit()` preserves its explicit actor behavior. Activity model saving/deleting events reject modifications; optional fresh-install storage guards reject ordinary UPDATE/DELETE at the database. Privileged DDL, retention and quiet/bulk paths still require database permissions and operational controls.

### Development schema

The consolidated migration creates `activities` directly in its final form. This is not an in-place upgrade from historical Kinship migration layouts. Rebuild disposable development databases after backing up any needed data. For an application with existing data or an existing `activities` table, use a separate migration plan or configure a separate table name. Do not run a destructive reset against a production/shared database. See [Migration baseline and domain events](models-data-and-audit.md).

Keep identity immutable and attributes non-sensitive. Use a transaction around model writes for audit atomicity. Durable outbox mode rejects autocommit saves/deletes on models using `LogsAuditChanges`. Bulk SQL, quiet saves and restores are not covered by this trait. The record service does not automatically redact custom payloads; callers must allowlist fields and metadata. No automatic request-body or user-agent logging. Audit records survive model deletion (no cascading FKs). The service only appends; database privileges and external retention controls are still required for tamper resistance.

Automatic transactional hooks cover scoped role assignments/revocations (actor when managed admin API is used), role inheritance addition/removal, explicit delegation issuance/revocation. Managed administration, console provisioning, and the position/restriction provisioning services also record activities when enabled; see their respective guides. Legacy provisioning actor may be null (unknown/system). Automatic user deletion delegation revocations, legacy pivot changes, impersonation events, ordinary model mutations without opt-in trait, and full grant provenance are not automatically persisted as activities yet. Separate authorization lifecycle events are available to host listeners; see [Migration baseline and domain events](models-data-and-audit.md). Role assignment/delegation timeline is indexed by recipient, related role/delegation ID is metadata. No automatic expiry event is written. Optional `audit.decisions` (`off`, `denied`, `all`) records decisions for authenticated, resolved, same-workspace resources at the resource middleware only. Early denials are excluded; an allowed decision is not evidence the controller succeeded. No actual actor inference during impersonation; middleware actor is effective principal. Audit writes are synchronous (transactional for covered mutations), intentionally not queued; optional decision logging adds an insert to HTTP checks. Optional durable outbox delivery is now available; see [production hardening](operations-and-migrations.md).

Full Laravel verification requires Composer dependencies and a supported PDO driver. Run `php benchmarks/check-audit-reference.php`, `php benchmarks/check-activity-contract.php` and `vendor/bin/phpunit --filter AuditLogTest`.

All activity writes currently use the configured role connection and require the subject and any actor to use that same connection. Cross-database atomic activity storage is not implemented. The virtual reference requires a stable workspace, morph identity and key; changes to any of these split the historical timeline. Do not use a reference as a credential.

### Independent activity delivery

```php
'audit' => [
    'enabled' => true,
    'persist' => false,
    'dispatch_events' => true,
],
```

`enabled` is the master switch. `persist` and `dispatch_events` default to true when omitted. Both false means capture is skipped. In event-only mode, package auto-loading of audit migrations is skipped; previously published migrations are still controlled by the host. Existing activity tables are not dropped. Timeline reads still require an existing table and an enabled audit subsystem. Event-only storage and retrieval are the host's responsibility. Re-enable persistence and run migrations before writing to the table again.

The `activities.uuid` column is a unique ULID (26 characters), declared directly in the consolidated creation migration. Every captured activity generates one ULID and uses it in the return value, the optional row and the optional event. The event is `Tetranyble\Kinship\Events\ActivityOccurred` with explicitly typed readonly properties (`uuid`, `workspaceId`, `reference`, `subjectType`, `subjectId`, `actorId`, `actorType`, `unitId`, `type`, `outcome`, `description`, `changes`, `meta`, `occurredAt`, `persisted`). `toArray()` maps these fields to storage keys (excluding the delivery flag). No live model is serialized. A listener can consume the payload directly, even when no row exists. Treat the UUID as an idempotency key and enforce uniqueness in the destination. Do not call `record()` recursively from an activity listener.

In `audit.delivery=immediate` mode, events dispatch immediately if no subject transaction is active, otherwise via the subject connection's `afterCommit` callback. A rolled-back transaction does not emit a success event. Persisted activity rows retain synchronous transactional writes on the same connection. Immediate event-only delivery does not require the configured role or actor connection to match the subject connection; durable outbox delivery requires a shared connection. In either mode, only the subject connection's transaction boundary is considered, not distributed transactions. Listener failures after commit cannot roll back a committed operation and may propagate to the caller. Listeners can implement `ShouldQueue`. Immediate mode has no durable event delivery or replay. Select `audit.delivery=outbox` for transactional capture and retryable at-least-once dispatch; consumers must be idempotent. Neither mode guarantees exactly-once execution or completion of queued listeners. Custom activity metadata must not contain secrets.

### Event and reference identity

The activity row uses `reference` instead of `subject_ref`. `audit_ref`, `auditReference()` and `activityReference()` on the resource all expose the same value. Neither manual callers (`recordActivity`, `recordAudit`, `AuditLog::record`) nor automatic model event callbacks supply a hash: the recording service calculates it from the model and workspace. Resource references retain the existing algorithm, so historical subject references do not change. `subject_type` and `subject_id` are retained for trusted server-side resource resolution and authorization; the hash is not reversible. Earlier schemas included `actor_reference`, which was later removed as redundant. Current records contain the actor morph alias/class and original key as nullable strings (`actor_type`, `actor_id`); the application can resolve actors through its trusted morph map. No new registry is created. The model accessor stays `audit_ref` to avoid overriding an application's own business `reference` attribute.

```php
$resource->recordActivity('requisition.approved', actor: $user);
$reference = $resource->activityReference();
// In an ActivityOccurred listener:
$event->reference;
$event->actorId;
$event->actorType;
$event->changes;
$event->toArray(); // optional storage mapping, not a generic event property
```

Listeners consume typed fields or `toArray()`; there is no `attributes` property. Actor IDs are stored as VARCHAR(191), preserving integer IDs as decimal strings and UUID/ULID strings verbatim. Both event-only and persisted modes use the same model-derived identity.

### Nullable workspace and simplified identity

`reference` has its own nonunique index (`kinship_activity_reference_idx`), in addition to the existing workspace/reference/id and workspace/id indexes. Multiple activities share a reference. `workspace_id` and `ActivityOccurred::$workspaceId` are nullable; null is the global/no-workspace scope, not a wildcard. The default trait returns null only when workspace resolution is disabled; unresolved required workspaces still throw. A custom `auditWorkspace(): ?string` may explicitly designate a global model. Existing overrides returning `string` remain valid. Direct `record()` and `timeline()` accept nullable workspace arguments; they are trusted service APIs, not access checks. Global timeline queries use `IS NULL`; tenant queries remain scoped. Never use a null workspace as an authorization fallback.

Global references continue hashing the configured global scope value, even though global activities store SQL NULL. Keep the installation namespace, morph aliases and global scope configuration stable. The final creation migration defines the reference index and nullable workspace directly; there are no historical actor hash columns or upgrade migrations in this development baseline.

### Durable delivery and authorized administrative reads

Configure `audit.delivery=outbox` and optionally `audit.protect_storage=true`, run migrations, and schedule `kinship:outbox:drain`. See [production hardening](operations-and-migrations.md) for lease/retry semantics, idempotent listeners and workspace-authorized activity APIs. Immediate delivery remains available.

## Development baseline and authorization lifecycle events

### Migration ownership and reset

This is a clean development baseline, not an upgrade from earlier Kinship migration histories. There are 20 independent creation files, with one table per `up()`/`down()` pair. Core (9), organization (10, opt-in), activity (1, only when persistence is enabled) migration paths remain independently publishable. The roles creation migration includes the composite workspace/id unique key required by the organization foreign keys. Ten independently addressable entities have unique non-null ULIDs (`uuid`); ten intermediary or service-owned tables use internal keys. Position roles and permission restrictions are created directly in the organization baseline. Activity storage uses its final schema, with nullable workspace, indexed reference, actor morph/key, and no legacy columns. Activity-only/event-only behavior is unchanged.

For a disposable development database, confirm the new migration files/configuration, remove obsolete previously published Kinship migration files, and rebuild the database (e.g. `php artisan migrate:fresh --seed` in a disposable environment). This destroys all tables on the selected connection. Do not run it on a shared, staging or production database containing data you need. Back up data first, and use an explicit upgrade/migration plan if preserving data. The old migration paths no longer exist; do not mix their files or migration history with the new baseline. No reset or migration is executed automatically by Kinship.

### Explicit domain events

The following are independent of `kinship.audit.enabled`, `persist` and `dispatch_events`. They notify applications about grant mutations and do not create additional activity rows by themselves.

| Mutation | Event classes |
| --- | --- |
| User role | `UserRoleAssigned`, `UserRoleRevoked` |
| Direct user permission | `UserPermissionGranted`, `UserPermissionRevoked` |
| Role permission | `RolePermissionGranted`, `RolePermissionRevoked` |
| Group membership | `GroupMemberAdded`, `GroupMemberRemoved` (existing) |
| Group role | `GroupRoleAssigned`, `GroupRoleRevoked` (existing) |
| Group permission | `GroupPermissionGranted`, `GroupPermissionRevoked` (existing) |
| Scoped role | `ScopedRoleAssigned`, `ScopedRoleRevoked` |
| Role inheritance | `RoleInheritanceAdded`, `RoleInheritanceRemoved` |
| Explicit delegation | `DelegationCreated`, `DelegationRevoked` |
| Position roles | `PositionRoleChanged` |
| Membership authority | `MembershipAuthorityChanged` |
| Individual restrictions | `PermissionRestrictionChanged` |

All these grant events use readonly typed fields and the mutation connection's after-commit callback when a transaction is active. Existing group events now use that boundary as well. Outside a transaction, dispatch is immediate. A queued Laravel listener can be registered by the host. Scoped assignment events include the subject, role, unit, workspace, validity window, descendant flag and optional actor identity. Delegation events include the record's internal ID, public UUID, grantor, grantee, permission, unit, workspace and validity window. Legacy events report the affected relationship and workspace, not an inferred actor. Domain events are internal notifications, not public API payloads; do not expose internal IDs through an API unintentionally.

```php
use Tetranyble\Kinship\Events\ScopedRoleAssigned;
use Illuminate\Support\Facades\Event;

Event::listen(ScopedRoleAssigned::class, function (ScopedRoleAssigned $event): void {
    // e.g. notify the recipient or send the fact to an external system.
    // $event->userId, $event->roleId, $event->unitId, $event->workspaceScope
});
```

`ActivityOccurred` remains the generic, separately configurable activity event. Existing impersonation events are session lifecycle notifications with their previous behavior. Ordinary Eloquent entity creation/update/delete/restore retain native Laravel model events; opt-in activity traits are unchanged. No events are emitted by ordinary permission lookups. Managed scoped/inheritance/delegation events suppress duplicate/no-op mutations. Scoped direct-permission detaches explicitly select and remove rows in the correct workspace, because Laravel's scoped pivot detach can bypass pivot model events. Other pivot notifications are tied to Eloquent's pivot lifecycle (not a change-data-capture system); raw/bulk SQL, cascades, quiet saves, automatic expiry, bulk delegation revocation on user deletion and session acting-role changes are not covered by the new grant event hooks. A caller can wrap multi-mutation operations in a transaction. In a non-transactional batched mutation a listener may run before the whole batch/cache invalidation finishes; listeners requiring authoritative authorization should re-read the relevant committed state. Listener failure after commit does not roll back the mutation and may propagate to the caller. No transactional outbox, durable delivery or exactly-once guarantee is added.

### Verification

`python3 benchmarks/check-migration-layout.py` checks the one-file-per-table contract and dependency ordering; `php benchmarks/check-event-dispatch.php` checks typed dispatch and transaction boundary behavior with framework doubles. Laravel integration tests `ConsolidatedMigrationTest` and `AuthorizationLifecycleEventTest` check fresh schema, rollback/recreate, domain events, and audit-disabled delivery. Run `composer check` and the full database matrix before production. Older upgrade-only tests were replaced by the baseline tests. Standalone tests do not certify actual migration execution or Laravel transaction behavior.

Two opt-in infrastructure tables now have separate creation migrations: `activity_outbox` (`audit.delivery=outbox`) and `authorization_revision` (`cache.consistency=revision`). The base schema now has 20 tables including the new service-owned `unit_leadership` mapping. With both infrastructure options enabled the full schema has 22 tables. See [production hardening](operations-and-migrations.md) before enabling them.
