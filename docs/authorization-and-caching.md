# Authorization and caching

## Authorization

Kinship authorization is intentionally independent of Laravel authentication guards. Authentication answers who the subject is; Kinship answers what that subject may do in the current workspace. A session-authenticated user, Sanctum token user, Passport user, or another authenticated transport therefore receives the same RBAC grants for the same subject and workspace.

### Core identity

For basic workspace-wide RBAC, authorization is resolved from three values:

1. the persisted Eloquent subject;
2. the current workspace scope, or Kinship's global scope;
3. the permission name.

Permissions are global definitions, unique by name. Roles are unique by name within a workspace scope. Role assignments inherit the role's workspace. Direct user permissions store the workspace scope on the pivot, so a direct grant in workspace A cannot leak into workspace B.

A workspace-aware subject with no resolvable workspace fails closed. Scoped checks also use the resource unit, and timed grants, membership authority and explicit restrictions add validity and deny precedence when enabled. Role membership is not an effective permission decision. See [position authorization](organization.md).

### Roles and permissions

```php
$manager = Role::create(['name' => 'manager']);
$approve = Permission::create(['name' => 'loan.approve']);
$manager->givePermissionTo($approve);
$user->assignRoles($manager);

$user->hasRole('manager');
$user->hasPermission('loan.approve');
```

Role lookups and role assignment are restricted to the subject's current workspace. Permission definitions are shared, while direct grants are attached to the subject's current workspace scope.

### Acting roles

Acting roles are stored by subject and workspace fingerprint. Switching workspace cannot reuse an acting role selected in another workspace. `replace` mode evaluates only the assumed role; `merge` adds it to normal grants.

### Cache safety

The flattened permission set is cached by subject and workspace context. Definition, scope, and subject-scope version tokens make stale entries unreachable after package-managed mutations. Custom pivot models also invalidate cache versions when consumers mutate Kinship Eloquent relationships directly. Raw SQL that bypasses Eloquent also bypasses those events and must rotate the relevant cache explicitly or avoid authorization-table writes outside Kinship.

## Groups and inherited authorization

Kinship groups are IAM/access groups that live **inside** a workspace. The workspace identifier remains the package's multi-tenancy boundary. A group never replaces a workspace and does not imply a department, branch, project, or other host-domain structure.

A host application may label Kinship groups as teams, desks, committees, access groups, security groups, or project groups in its UI.

### Authorization graph

For a subject in the current workspace, effective permissions are:

```text
direct user permissions
UNION direct user role permissions
UNION direct group permissions
UNION group role permissions
```

Effective roles are:

```text
direct user roles
UNION group roles
```

Users can belong to multiple groups. Kinship does not assign a primary group and does not implement nested groups. Avoiding nested groups keeps inherited privilege paths explicit and prevents recursive authorization graphs.

### Host-owned Group model

Kinship ships `Tetranyble\Kinship\Models\Group` as a conventional default. Applications are not required to inherit from it.

Configure an existing Eloquent model:

```php
// config/kinship.php
'models' => [
    'group' => App\Models\Team::class,
],
```

The model must implement the small contract:

```php
interface Group
{
    public function getKinshipGroupIdentifier(): int|string;

    public function getKinshipWorkspaceIdentifier(): int|string;
}
```

For a conventional persisted model, use the optional trait:

```php
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Concerns\IsGroup;
use Tetranyble\Kinship\Contracts\Group as GroupContract;

class Team extends Model implements GroupContract
{
    use IsGroup;

    protected $table = 'access_teams';
}
```

`IsGroup` supplies:

- the two required identifiers;
- `users()`, `roles()`, and `permissions()` relationships;
- member, role, and permission mutation helpers;
- immutable tenant scope after creation;
- authorization cache invalidation;
- group audit events through the package pivots.

The trait does **not** require soft deletes. A host model may use hard deletes, soft deletes, custom casts, its own timestamps, or no timestamps on the group table. Pivot timestamp behavior remains controlled by Kinship's pivot schema.

### Required semantics versus physical fields

Kinship requires these facts, not these literal database column names:

| Semantic requirement | Required | Physical name fixed? |
| --- | ---: | ---: |
| Persisted group identifier | yes | no |
| Workspace/tenant identifier | yes | no |
| Membership relation | yes when group inheritance is used | pivot names configurable |
| Group-role relation | yes when group roles are used | pivot names configurable |
| Group-permission relation | yes when direct group permissions are used | pivot names configurable |
| `name` | no | no |
| `label` | no | no |
| `description` | no | no |
| `is_system` | no | no |
| `deleted_at` | no | no |
| BIGINT primary key | no | no |

The default package migration creates a conventional `groups` table with `id`, `name`, `label`, `description`, `is_system`, a workspace column, timestamps, and soft deletes. Those fields are defaults for the package-owned model, not requirements imposed on host-owned models.

For an existing schema, publish/adapt migrations or set `kinship.migrations.load=false` after the application takes ownership of them.

### Workspace column mapping

Group and role workspace columns may differ:

```php
'workspace' => [
    'subject_foreign_key' => 'workspace_id',
    'role_foreign_key' => 'tenant_scope',
    'group_foreign_key' => 'tenant_id',
],
```

Or override only non-standard values in the mapping block:

```php
'workspace' => [
    'mapping' => [
        'group_foreign_key' => 'organization_uuid',
    ],
],
```

`kinship.models.workspace` remains the single authoritative workspace model.

### Group lookup fields

Passing a Group model instance is always the least ambiguous API:

```php
$user->assignGroups($team);
```

Scalar lookup is optional convenience. The package-owned model defaults to:

```php
'group' => [
    'lookup_columns' => ['name', 'label'],
],
```

An existing host model can use its own field:

```php
'group' => [
    'lookup_columns' => ['code'],
],
```

Then:

```php
$user->assignGroups('CRD-OPS');
```

resolves against the group's primary key and configured lookup columns within the current workspace. Ambiguous references are rejected rather than attaching multiple groups.

### Creating and assigning groups

With the package-owned model:

```php
use Tetranyble\Kinship\Models\Group;

$group = Group::create([
    'name' => 'credit-operations',
    'label' => 'Credit Operations',
    'workspace_id' => $workspace->getKey(),
]);

$group->assignRoles('loan-reviewer');
$group->givePermissionTo('customer.view');
$group->addMembers($userA, $userB);
```

The inverse user API is also available:

```php
$user->assignGroups($group);
$user->syncGroups($groupA, $groupB);
$user->removeGroups($groupA);
$user->hasGroup($groupB);
```

`groups()` is current-workspace scoped. `allGroups()` is an explicitly unscoped persistence relationship and must not be used for authorization decisions.

### Tenant isolation

A single user identity may legitimately participate in multiple tenants. Kinship therefore stores membership against the tenant-scoped group rather than treating the user's currently selected workspace as permanent ownership of that identity.

The user-side `assignGroups()`, `syncGroups()`, and `removeGroups()` APIs resolve group references only inside the user's current authorization workspace. Group-side provisioning such as `$group->addMembers($user)` may prepare that same identity for another tenant. That membership is dormant unless that tenant is the active authorization workspace.

Authorization queries independently require the group's workspace identifier to equal the current workspace. A membership in tenant B therefore cannot contribute a role or permission while tenant A is active.

Roles and groups are both tenant-scoped principals, so Kinship rejects attaching a role to a group in another workspace, including raw Eloquent pivot attaches. Group and role workspace scope is immutable after creation. Moving an existing group or role into another tenant could transform existing grants into cross-tenant access, so Kinship requires creating a new principal in the target tenant instead.

Permission definitions remain global. The group that receives the permission is tenant scoped, so the grant itself remains tenant scoped.

For resolver-driven multi-tenancy, Kinship can only enforce the active authorization boundary supplied by the host resolver. The host application remains responsible for deciding which identities are eligible to become members of each tenant.

### Cache invalidation

Adding or removing one member rotates that subject's authorization version for the group's workspace. The next permission/role check rebuilds that subject once and re-caches it.

Changing a group's roles or permissions rotates the workspace authorization version because the mutation can affect every group member. No user enumeration is required and no cache-key scan is performed. Existing members rebuild lazily on their next authorization check.

Warm permission and effective-role checks use the shared cache and do not execute authorization SQL until an invalidation changes the relevant version.

### Audit events

Kinship dispatches:

- `GroupMemberAdded`
- `GroupMemberRemoved`
- `GroupRoleAssigned`
- `GroupRoleRevoked`
- `GroupPermissionGranted`
- `GroupPermissionRevoked`

Each event contains the related model identifiers and workspace scope. The host application can listen for these events and persist actor/request metadata in its own audit trail.

### Nested groups and individual restrictions

Group inheritance remains additive and non-recursive. Nested groups are not supported. When optional [position authorization and individual restrictions](organization.md) are enabled, a matching user-level restriction overrides effective permissions from groups as well as other sources. This does not introduce group-level deny edges. Host policies must still enforce resource-specific conditions.

## Scoped authorization and role inheritance

Enable `kinship.organization.enabled` before migrating. The APIs are provided by `HasRolesAndPermissions` (including the `HasRoles` alias). `HasMemberships` is optional. Memberships do not grant access unless [position authorization](organization.md) is enabled and roles are mapped to positions.

### Schema

The consolidated development baseline creates the organization tables and composite keys directly. It does not supply historical upgrade migrations. See [migration ownership](models-data-and-audit.md) before deploying to an existing database. Use the same database connection for subjects, authorization and organization tables. The package defaults to integer relationship keys and string workspace identifiers.

### Scoped role assignment

```php
$james->assignRoleAt(role: 'manager', scope: $ikejaBranch);
$peter->assignRoleAt(role: 'manager', scope: $lekkiBranch);

$james->hasPermissionAt('requisition.approve', $ikejaBranch); // true
$james->hasPermissionAt('requisition.approve', $lekkiBranch); // false
$james->hasPermission('requisition.approve'); // false
```

The example assumes the manager role has the named permission, all objects belong to the same resolved workspace, and neither user has another applicable grant. A role may be passed as a persisted role model, ID, name, or label using the existing workspace-aware role lookup. Invalid or ambiguous role references throw rather than silently granting access. The scope must be a persisted `Unit` in the active workspace. The check returns false for an invalid/cross-workspace unit, even if the subject has workspace-wide access.

By default a grant applies to the exact unit only. Explicitly opt in to descendant access:

```php
$user->assignRoleAt('manager', $lagosRegion, includeDescendants: true);
$user->hasPermissionAt('requisition.approve', $ikejaBranch);
```

A descendant grant follows the current unit tree, never propagating upward or sideways. Moving a unit changes the inherited access applicable to it; a tree change is therefore a security-sensitive operation. Do not accept a client-supplied unit as authorization scope without deriving or validating it against the protected resource. For example, load the requisition's stored `unit_id` and resolve that unit before checking the permission. Approval workflow, ownership, maker/checker rules and transaction limits remain host responsibilities.

Workspace-wide grants (direct user permissions, direct roles, group roles and group permissions, plus existing application grant sources) remain applicable to valid units in that workspace. Scoped grants only add permissions within their own unit/descendant boundary. A scoped assignment itself does not narrow an existing broad role. Optional [individual restrictions](organization.md) introduce explicit deny precedence.

```php
$user->allPermissionNamesAt($ikejaBranch); // Collection of effective names
$user->removeRoleAt('manager', $ikejaBranch); // revoke scoped assignment
```

There is exactly one grant per workspace, user, role and unit. Reassigning the same tuple replaces its validity window and descendant flag. Workspace-wide `removeRoles`/`syncRoles` and scoped `removeRoleAt` are independent; revoking one does not revoke the other. Scoped roles do not appear in `roles()`, `allRoles()`, `hasRole()`, `allRoleNames()`, or the ordinary `hasPermission()` APIs. They cannot authorize a workspace-wide `actAs()` (unless the host explicitly permits unassigned acting roles, an existing unsafe opt-in). In acting-role replace mode the assumed workspace-wide role supplies the only permissions; scoped grants are not reintroduced. Merge mode retains normal scoped grants.

### Temporary assignments

```php
$user->assignRoleAt(
    role: 'finance_approver',
    scope: $financeDepartment,
    startsAt: now(),
    expiresAt: now()->addDays(14),
);
```

Start is inclusive; expiry is exclusive. Dates are stored as UTC, to second precision. A missing start means effective immediately and a missing expiry means indefinite. Expiry must be later than the effective start. Future grants do not activate early; expired rows are retained but cease to authorize without a scheduler or cleanup job. Reassignment replaces rather than appends a window. A host may archive expired rows according to its retention policy. Automatic delegation from one user to another, multiple independent overlapping windows and audit history are not implemented.

### Role hierarchy

```php
$financeManager->inherits($financeReviewer);
$financeReviewer->inherits($financeOfficer);

$financeManager->stopsInheriting($financeReviewer);
```

A role definition receives permissions from all reachable active inherited roles. Existing role-to-user and group-to-role assignments also resolve inheritance when organizational support is enabled. A scoped role inherits capabilities, **not a wider scope**. A deleted intermediate role breaks that inheritance path; restoration may restore grants. The graph must remain a directed acyclic graph. Self-inheritance, cycles, cross-workspace links and missing/deleted definitions are rejected through the API. The live PHP hierarchy traversal detects reachable cycles; the compiled SQL collector relies on the validated acyclic graph and uses distinct recursive rows to terminate repeated nodes. Graph edits lock the role definitions for the workspace in deterministic order; production concurrency and deadlock behavior still needs engine-specific testing. Do not mutate graph edges or the unit tree with raw writes.

### Storage and security boundaries

```text
User
 ├──< role_user >── Role (workspace-wide, existing)
 └──< role_assignments >── Role (unit-scoped)
        └── Unit
Role
 ├──< permission_role >── Permission
 └──< role_inheritance >── Role (inherited)
```

Composite foreign keys bind assignment roles/units and both ends of role inheritance to the same workspace. The host owns users; as with existing Kinship pivots, there is no user-table foreign key. Host applications must remove grants when permanently deleting users and must not recycle principal IDs. Permission assignment APIs are administrative mutation methods; they do not authorize the caller performing the change. Protect them with host policies and administrative permissions.

### Cache and performance decisions

The compiled authorization path uses one SQL collector across compatible permission grant sources, recursive scope and role expansion, and an optional versioned expiry-aware hash-map snapshot. Enable `kinship.organization.snapshot_cache` for persistent snapshots; live resolution remains the default. Acting-role checks and existing role/group membership APIs have separate resolution paths. Read the consistency requirements before enabling shared authorization caches. Concurrent unit changes still require host serialization. Production database compatibility and query budgets need runtime testing.

### Verification

```bash
composer install
vendor/bin/phpunit --filter 'CompiledAuthorizationTest|ScopedAuthorizationTest|GlobalOrganizationTest|OrganizationDisabledTest'
composer test
composer check
```

Do not deploy these unreleased changes until the integration, database, concurrency, static-analysis and regression tests have been run against your supported Laravel/PHP/database matrix.

## Compiled authorization

The optional organization feature now has a unified permission collector and compiler. It retains existing workspace-only authorization behavior when organization support is disabled. When position authorization is enabled, active mapped memberships are another scoped grant source; individual restrictions take precedence.

### Enable

Merge these settings into the published configuration:

```php
'organization' => [
    'enabled' => true,
    'snapshot_cache' => true,
    'request_snapshot' => false,
],
'cache' => [
    'consistency' => 'eventual', // opt-in; strict is default, revision requires migrations
    'enabled' => true,
    'store' => 'redis', // or another shared cache with atomic add and durable invalidation
    'ttl' => 3600,
    'prefix' => 'kinship',
],
```

The current consolidated baseline requires the organization migrations. See [migration ownership](models-data-and-audit.md) for existing installations. Clear Laravel's configuration cache after changing settings. Use a new cache prefix or invalidate all definition generations when deploying changed source logic or switching consistency modes.

`snapshot_cache` deliberately defaults to `false` to retain the previous live authorization semantics until the host explicitly accepts the distributed-cache consistency requirements. It still uses the new single-query collector. Set it to `true` with `cache.consistency=revision` or `eventual` for persistent snapshots. Strict mode never serves them. Revision mode validates cached values against the primary revision; see [production hardening](operations-and-migrations.md). `request_snapshot` defaults to `false`: repeated checks read shared generation tokens but reuse the decoded snapshot locally. Set it to `true` for request-consistent snapshots (no additional remote cache reads on a valid memoized snapshot); another request's revocation may then be observed only at the next request, expiration or TTL. Container-scoped storage is used instead of static/process-global state.

### Single-query permission collection

The built-in source uses recursive CTEs plus UNION/UNION ALL:

1. Collect scoped role assignments, including future windows, and expand descendant scopes only when explicitly allowed.
2. UNION exact/expanded scoped roles with ordinary direct and group role assignments. Workspace-wide roles have `unit_id = NULL`.
3. Recursively expand the role inheritance DAG, preserving each assignment's unit and validity window. Soft-deleted roles break inheritance paths.
4. Join effective roles to permissions; UNION with direct user permissions and direct group permissions.
5. UNION registered application grant sources and valid workspace unit markers. A live-subject predicate protects cold/live resolution from deleted identities. All sources must share the same connection and return unexecuted query builders. The final query uses the primary connection to avoid stale replica results.

The normalized grant projection is:

```text
name | unit_id | starts_at | expires_at
```

`NULL unit_id` is workspace-wide; `NULL name` is reserved internally for valid-unit markers. The recursive steps use UNION distinct to suppress duplicate graph paths. Outer grant sources use UNION ALL; the compiler deduplicates using hash sets. Exact or expanded unit scopes are never flattened into unscoped grants.

The implementation uses recursive CTEs, not closure tables. It works with the existing schema/indexes and avoids maintaining another transactional copy of the graph. The database engine must support recursive CTEs (SQLite, MySQL 8+, compatible MariaDB, PostgreSQL). Engine-specific syntax and query plans still require integration verification. SQL Server is not supported by this organization collector. Large role/scope expansions, database recursion limits and the returned-row count must be profiled before introducing closure tables. Graph writes must use the validated APIs; SQL UNION prevents unbounded repetition but does not validate corrupted cyclic graph data. Serialize concurrent unit moves as required by the existing organization model.

### Snapshot and lookup

The compiler consumes grant rows and unit markers, filters expired/not-yet-active grants, tracks the next time boundary and builds this immutable snapshot:

```php
[
    'format' => 3,
    'denied' => [],
    'denied_scopes' => [3 => ['payment.approve' => true]],
    'compiled_at' => 1796558400,
    'valid_until' => 1796562000,
    'permissions' => ['dashboard.view' => true],
    'units' => [2 => true, 3 => true, 4 => true],
    'scopes' => [
        2 => ['payment.approve' => true],
        4 => ['payment.approve' => true],
    ],
]
```

`hasPermission()` checks only the workspace permission set. `hasPermissionAt()` validates the unit's workspace and connection, verifies the unit exists in the snapshot and checks the workspace and selected scope hash sets. `allPermissionNamesAt()` enumerates their union. The lookup is average O(1) after loading and validating the snapshot; listing permissions remains O(number of names). Cache retrieval, serialization and compilation are not O(1) in snapshot size. The compiler scans input rows once, followed by scope-key validation. Materializing descendant scopes has potentially large memory and SQL-output costs; shared permission sets and bitsets are future, benchmark-driven optimizations.

The effective interval is `[starts_at, expires_at)`. Future grants are returned by SQL so the earliest activation is known, even when no currently active grant exists. At each activation/expiration boundary, the snapshot becomes invalid and is rebuilt on demand. No scheduled expiry job is necessary. Persistent and request-local validity are capped by normal cache TTL and the next grant transition. The same permission can have multiple grant paths; losing one grant does not remove it while another active applicable grant remains, unless an effective matching restriction denies it. Position-derived grants and restrictions participate in the same collector; the final compiler input adds an `effect` field when position authorization is enabled. See [position authorization](organization.md).

#### Timestamp memoization

The compiler uses a compilation-local associative array keyed by validated UTC timestamp strings. Repeated `starts_at` and `expires_at` values reuse the same parsed integer, including when a value appears in both fields. Null values and `DateTimeInterface` objects follow the original conversion path; mutable objects are never memoized. Invalid timestamp strings still throw. The local index is discarded after compilation, including when compilation fails; it is not a persistent cache or request-global cache.

For R grant rows and D distinct valid timestamp strings, the compiler performs at most D string parses, with O(D) additional temporary storage and average O(R) compilation work (plus scope-key validation). High-cardinality timestamp workloads may have little speed benefit and consume additional memory. Timestamp memoization does not change recursive CTE or UNION semantics. The current snapshot format is 3, including denial hash sets; the original memoization benchmark used format 2. No closure tables or bitsets are used.

Run the standalone regression harness without Laravel dependencies: `php benchmarks/check-compiler.php`. Run the PHPUnit compiler tests with `vendor/bin/phpunit --filter AuthorizationCompilerTest`. The benchmark `php benchmarks/compiler.php /path/to/previous/src/Cache/AuthorizationCompiler.php [optional-fixture.json]` compares the previous and current compiler in the same process, verifying payload equality and reporting median time and individual samples. See `benchmarks/README.md` for methodology and limitations.

### Cache consistency and operational requirements

Snapshot keys include subject, authorization context, grant-source configuration, and generation tokens for definitions, workspace, subject/workspace and subject identity. Package mutations rotate the affected generation; scoped writes, unit moves/deletion, role graph changes and identity lifecycle changes invalidate snapshots. Missing generation keys receive fresh random tokens rather than a fixed reusable zero token. This prevents generation-key eviction from making an older snapshot addressable again. The compiler rechecks generations before publishing a newly built snapshot and retries on a detected change. Inside open database transactions the resolver bypasses the shared cache, preventing uncommitted grants from being published. Mutations also rotate after the outermost commit if a transaction is active. Local memoization is cleared by package invalidation.

**The eventual mode is not a distributed transaction between SQL and Redis.** A database commit and cache rotation are separate operations; a process crash, failed rotation, raw SQL, untracked cascade, missed custom-source invalidation, or a concurrent in-flight decision can expose stale grants. A successful mutation plus reliable version rotation is the normal consistency contract. A cache read failure falls back to a live query, but that cannot repair a previously missed invalidation. Use `cache.consistency=strict` for authoritative reads or qualify the optional `revision` mode with its database trigger migration. A host that cannot tolerate stale approvals should also enforce authorization and its business state inside the relevant transaction/locking protocol. On invalidation failure, stop serving persistent authorization snapshots and rotate/flush their namespace before restoring cache use. Use a shared cache across workers (not independent process-local array stores). Host-owned grant sources and raw/bulk updates must explicitly invalidate affected subjects/workspaces/definitions; model events cannot observe bypassed writes. Do not recycle user identifiers without cleaning the host-owned grant relationships.

### Custom sources and stores

Existing `PermissionGrantSource::query()` sources returning `name` continue to work; they are treated as workspace-wide permanent grants. Implement `StructuredPermissionGrantSource::grants()` to return `name, unit_id, starts_at, expires_at` in that order. Structured timestamps are UTC `Y-m-d H:i:s` at second precision, or equivalent PHP DateTimeInterface values on the compiler path. Return future grants and enforce tenant/user isolation in the source. Unit IDs must match the package's bigint unit IDs. The old `query()` contract still applies when used outside the organization collector. Do not remove the built-in `DatabasePermissionGrantSource` unless you intend to replace all its grants, including scoped assignments.

`AuthorizationSnapshotStore` extends the existing cache contract without breaking old custom stores. Custom stores that do not implement the extension resolve organization permissions live. Custom stores that implement it must supply generation tokens that never revert to old values, atomic initialization and reliable invalidation. Host replacements of `PermissionNameResolver` retain their legacy behavior when position authorization is off; position authorization requires the built-in compiled resolver.

Acting-role sessions intentionally retain live role validation and their existing replace/merge semantics; their extra queries are outside the normal permission budget. `hasRole`, `hasGroup`, membership/reporting queries, and other non-permission APIs keep their existing resolution behavior. Role/group membership checks are not permission decisions and do not themselves enforce permission restrictions. Delegation and restriction checks are part of the compiled permission collector when their respective features are enabled.

### Verification and targets

```bash
composer install
vendor/bin/phpunit --filter 'CompiledAuthorizationTest|ScopedAuthorizationTest|GlobalOrganizationTest|OrganizationDisabledTest|PermissionCacheTest'
composer check
```

For an ordinary persisted subject, valid unit model, default resolver, same database connection, no acting role and a cache store not backed by the authorization database:

- Cold permission collection: one SQL statement in the steady, uncontended case.
- Warm permission lookup: zero authorization SQL statements when the snapshot is valid and cache enabled.
- Repeated permission lookup: average O(1) hash membership; default generation read still incurs cache I/O. Request-consistent mode avoids that I/O.
- Temporary expiry: O(1) snapshot boundary comparison; one SQL collection on a rebuild.

These are acceptance targets, not production benchmark results. Authentication, host workspace lookup, loading protected resources, cache-version queries for a database-backed cache, acting roles, concurrency retries and business transactions may add work. Tests use `DatabaseMigrations` rather than a wrapping `RefreshDatabase` transaction for warm-cache assertions. Do not deploy before running the full Laravel and production database matrix, concurrency tests and load benchmarks.

## Permission caching and grant sources

Kinship resolves effective permission names from configured `PermissionGrantSource` query providers and unions them into one database query. The built-in source combines workspace-scoped direct user grants, user-role grants, direct group grants, and group-role grants. All four branches are composed into one SQL `UNION`, so multiple group memberships do not introduce N+1 authorization queries.

Each cache entry is isolated by subject model/key and immutable workspace context. In explicit `eventual` mode Kinship uses rotating version keys (including subject identity):

- definition version: permission definition changes;
- workspace-scope version: role definition/grant changes and group role/permission changes that may affect many subjects;
- subject/scope version: subject-specific role, permission, or group-membership changes.

Rotating a version makes older permission entries unreachable without wildcard deletion. Cache read failures fall back to a database query. Failed invalidation after commit is a separate consistency hazard. Legacy and compiled caches now bypass transactions. Default `strict` mode avoids cached decisions; optional `revision` mode uses database-trigger generations. See [production hardening](operations-and-migrations.md) for guarantees and qualification.

In eventual mode, package mutation APIs and custom pivot models rotate versions. Direct SQL bypasses Eloquent events. Revision mode captures supported DML on installed watched tables with database triggers.

Custom grant sources implement `PermissionGrantSource` and return a query selecting one string column aliased as `name`. All query sources must use the same database connection so Kinship can compose them efficiently with SQL `UNION`.


### Group invalidation

Adding or removing a subject from a group rotates only that subject/workspace generation. Changing a group role or direct group permission rotates the workspace generation because the change may affect every member. Kinship does not enumerate group members or scan cache keys; each affected subject rebuilds lazily on its next authorization check.

Effective role names/tokens use a separate cached value but the same workspace and subject generations, so role middleware and `hasRole()` remain warm-cache operations too.
