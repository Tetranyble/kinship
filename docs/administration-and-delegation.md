# Administration and delegation

## Kinship management permissions

Management is an optional vocabulary for protecting host-owned administrative endpoints. It does not register controllers or public routes, provision an administrator automatically, or turn a trusted repository into an actor-authorized mutation service.

```php
'management' => [
    'enabled' => true,
    'prefix' => 'kinship',
    'permissions' => [
        // Optional per-action override:
        // 'roles.create' => 'airvend.access.roles.create',
    ],
],
'catalog' => [
    'enabled' => true,
    // Retain other application catalog configuration.
],
```

Run `php artisan kinship:seed --global` for single-workspace mode or `php artisan kinship:seed --workspace=...` for workspace mode. The management catalog is included even with a custom PermissionCatalog source. All 78 action names are seeded when management is enabled; individual features still require their own configuration. The existing `delegations.permission` and `administration.permission` controls remain separate and continue to be seeded when their features are enabled.

`ManagementPermissions::names()` returns an action-to-permission map. `ManagementPermissions::name('roles.create')` resolves a configured name. Prefix changes and exact overrides do not migrate existing permission grants; treat names as stable once deployed. All names must be unique, including the two existing controls. Disabling management does not remove old database rows or grants.

### Grant explicit permissions

All management permission names are reserved while the feature is enabled. Catalog wildcard patterns (including `*` and `kinship.*`) cannot grant them; list each desired name explicitly in a catalog role. No default role receives the new permissions. A trusted deployment/seeding process must bootstrap the initial access administrator. Existing explicit grants are not silently revoked by additive seeding. Do not expose permission definition writes or grant operations to untrusted callers without additional target-level authority checks.

Delegation issuance and SQL resolution exclude reserved management permissions; scoped role administration also rejects control-bearing roles. This does not prohibit trusted provisioning or direct role grants. Custom grant sources must independently honor these boundaries; do not use them to synthesize delegated administrative grants.

### HTTP edge

```php
Route::post('/roles', [RoleController::class, 'store'])
    ->middleware(['auth:api', 'kinship.manage:roles.create']);
Route::post('/roles/{role}/permissions', GrantRolePermissionController::class)
    ->middleware(['auth:api', 'kinship.manage:roles.grant_permission']);
```

The action key is stable even when a canonical name changes. The middleware denies disabled management, unknown action keys, missing authenticated principals, missing workspace-wide permission, acting-role sessions and recognized Kinship impersonation contexts. Place it after authentication, workspace resolution, binding and applicable impersonation validation. A stateless impersonation broker must first validate and mark its request using the existing middleware. It does not replace host-owned tenant/resource policies; especially ensure target role, subject, group and workspace are verified before any mutation.

`kinship.permission:<canonical-name>` remains available; it does not include the extra management session restrictions. For local scoped grants, continue using actor-authorized `assignRoleToAt`/`revokeRoleFromAt`, which require the configured `administration.permission` and independent permanent authority. For delegation, continue using `delegatePermissionAt` and its independent authority checks. A management endpoint permission does not bypass these services or the existing impersonation Gate/authorizer. `impersonation.start` is a route permission, not a replacement for that Gate. No management permission is required to terminate an impersonation session safely.

Activities expose index/view/export only, not update or delete. No audit retrieval endpoint is installed by this feature. Permission definition edits and global user/role/group grant methods remain trusted APIs; comprehensive actor-authorized administration for these paths is future work. The catalog is not a security boundary on its own. A generic management route that invokes a trusted mutation without checking target privilege can enable escalation.

### Verification

`php benchmarks/check-management.php` tests naming, opt-in behavior, definitions and reservation. `python3 benchmarks/check-delegations.py` tests the actual SQL emitted by the grant query, including the expanded exclusion list. `vendor/bin/phpunit --filter ManagementPermissionsTest` covers catalog and route integration when Laravel dependencies are available.

## Actor-authorized administration

`ManagementService` is the public actor-authorized mutation API. `BaseRepository`, model grant helpers, catalog seeders and factories are still trusted provisioning APIs. Do not pass a request body into those APIs from management controllers. Use authentication and `kinship.manage:<action>` at the HTTP edge, and the service inside the controller/service boundary.

```php
use Tetranyble\Kinship\Administration\ManagementService;

$management->assignRole($request->user(), $targetUser, $role);
$management->grantPermission($request->user(), $targetUser, $permission);
$management->addGroupMember($request->user(), $group, $targetUser);
```

Enable `kinship.management.enabled`, enable the catalog, and run `kinship:seed` before using management APIs. The catalog row for `roles.create` is a shared serialization lock, not a permission every administrator must possess. Existing actor-authorized scoped role and delegation mutations acquire the same lock when management is enabled. The lock is global because the permission catalog is shared. This is intentionally conservative; not a performance optimization. Managed mutations require their own outer transaction to avoid authorization reads in a previously established repeatable-read snapshot. Existing scoped and delegated APIs can still be called within an outer transaction; avoid doing so with stale snapshots. Do not perform concurrently with trusted provisioning or raw writes, which do not participate in this lock protocol. Concurrent database behavior has not been integration-tested.

### API and permission keys

| Method | Action |
|---|---|
| `assignRole`, `revokeRole` | `users.assign_role`, `users.revoke_role` |
| `grantPermission`, `revokePermission` | `users.grant_permission`, `users.revoke_permission` |
| `addGroupMember`, `removeGroupMember` | `groups.add_member`, `groups.remove_member` |
| `grantRolePermission`, `revokeRolePermission` | `roles.grant_permission`, `roles.revoke_permission` |
| `inheritRole`, `removeRoleInheritance` | `roles.inherit`, `roles.remove_inheritance` |
| `assignGroupRole`, `revokeGroupRole` | `groups.assign_role`, `groups.revoke_role` |
| `grantGroupPermission`, `revokeGroupPermission` | `groups.grant_permission`, `groups.revoke_permission` |
| `createRole`, `updateRole`, `deleteRole`, `restoreRole`, `forceDeleteRole` | corresponding `roles.*` |
| `createGroup`, `updateGroup`, `deleteGroup`, `restoreGroup`, `forceDeleteGroup` | corresponding `groups.*` |
| `createPermission`, `updatePermission`, `deletePermission`, `restorePermission`, `forceDeletePermission` | corresponding `permissions.*` |

All take the actor as first argument. User grants take the recipient then the persisted role or permission model. Group membership takes the group then the recipient. Group/role definition mutations take the target definition then the permission or role to attach/detach. Create takes attributes; update takes the target model and attributes. Delete/restore/force-delete take the target model. Resolve public UUIDs using the existing workspace-aware repositories, not client-supplied actor or workspace IDs. For HTTP, use the authenticated actor; trusted jobs/CLI must supply a verified actor explicitly. A configured host `ManagementPolicy` can further restrict actions, targets and attributes, but cannot authorize a built-in denial.

### Security rules and deliberately limited operations

- The service resolves its own workspace from live users, and only accepts the configured built-in database source and permission resolver. It does not trust cached permission names, scoped or temporary grants, delegated authority, or active acting-role/recognized impersonation sessions.
- The action permission alone does not authorize a transfer. Every effective permission in a target role or group (including inherited permissions) must independently be held permanently at workspace scope by the actor. Reserved control and management names are never transferable through this service. Self-directed membership or user grant mutations are prohibited. System roles/groups are excluded. Host-specific semantics based on role/group names need an additional host policy.
- Changes to role definitions are denied if they have inbound references from users, groups, scoped assignments or other roles. Changes to groups are denied while any membership exists. These checks include inactive/deleted records in raw relationship tables. This deliberately avoids modifying the effective access of existing users, including the actor, via indirect paths. For a live definition, create a replacement, review it, and migrate assignments through managed APIs. Restoration of deleted roles/groups with outbound grant links is denied. No full impact-analysis engine is implemented.
- The permission catalog is global, so its CRUD is limited to global installations; workspace installations must use trusted platform-level provisioning. Existing referenced permissions and reserved names cannot be changed through the service. Creation/update whitelists do not allow caller-supplied `uuid`, `is_system`, `workspace_id`, `id`, or arbitrary attributes.
- When enabled, segregation-of-duties checks validate the actor's current compatible authority and the recipient's prospective current/future grants. A conflict rolls back the mutation. Existing actor-authorized scoped administration and delegation still use their existing separate control permissions. Organisation CRUD, impersonation governance, delegated authority and scoped assignments are not reimplemented by this service.
- Existing model/pivot events remain the grant lifecycle notification mechanism. The managed service records successful commands (including accepted idempotent commands) with actor and related identities through `AuditLog` when enabled; database persistence/event-only delivery follow the configured channels. Rejected attempts are not logged by this service. Definition CRUD uses the normal Eloquent events, which are not themselves after-commit events. Activity notifications are dispatched after commit. Transactional outbox delivery is not implemented.
- This is a security-oriented starting point, not a complete guarantee against raw queries, trusted provisioning, custom models with unexpected behavior, externally updated user status, or all concurrency races. Test on the supported Laravel/database versions before deployment.

### Verification

Run `php benchmarks/check-management-authority.php` for framework-independent authority selection and transfer rules. The integration suites `ManagementServiceTest` and `WorkspaceManagementServiceTest` require Composer/Testbench/PDO SQLite. Use DatabaseMigrations rather than RefreshDatabase to avoid an ambient transaction. The original compiler, query and activity regression scripts should also be run.

### Managed organizational resources and audit reads

The service now includes unit type, unit, position and membership CRUD, organization list/view, and authorized activity list/view/export pagination. See [production hardening](operations-and-migrations.md) for exact signatures, permission checks and intentionally conservative move/delete constraints. Existing referenced role/group edit restrictions remain in effect.

## Trusted console provisioning

`kinship:admin`, `kinship:grant` and `kinship:revoke` are operator/test fixture commands, not HTTP actor-authorized management services. Restrict shell/Artisan access; all three require `--force` in the production environment. Do not expose them through a web endpoint. They deliberately permit explicit grants of reserved control permissions; ordinary catalog wildcard restrictions remain unchanged. They do not add a superuser bypass, create users or create missing permissions, roles or groups.

### Full access for an existing user

```bash
php artisan kinship:seed --sync
php artisan kinship:admin 42
php artisan kinship:admin admin@example.test --user-key=email
php artisan kinship:admin 01JQY5G4X3V9M8N2B7K6C1D0EF --user-key=uuid
```

The default user selector is the configured user model's primary key. `--user-key=route` uses its route key; `uuid` and `email` require those columns to exist. Model global scopes are honored. Exact matching and ambiguous/missing-target checks apply. No password or identity is created or changed.

Admin attaches all currently active permission records **directly to the user in the selected workspace**, including any explicitly seeded management controls. It does not modify a shared role, and re-running is additive/idempotent. New permissions require re-running the command. Soft-deleted permissions are excluded. `kinship:seed --sync` only synchronizes catalog roles, not the direct admin grants. Route middleware does not automatically create permission rows: seed/define the actual application permission names first, e.g. `role.index`. Enable `kinship.management.enabled` before seeding if you use its separate management catalog. Enable other feature catalogs as required.

Full access means the user receives the ordinary permission grants, not that other policy, resource, impersonation, session or maker/checker checks are bypassed. Because all permissions can include conflicting duties, an admin may still be denied by the SoD guard. These are trusted provisioning operations, not actor-authorized delegation or SoD-safe assignment of all possible combinations. Scoped role operations retain the existing scoped SoD validation.

### General grants and revocations

```bash
php artisan kinship:grant user 42 role manager reviewer
php artisan kinship:revoke user 42 role reviewer
php artisan kinship:grant user 42 permission role.index role.view
php artisan kinship:revoke user 42 permission role.view
php artisan kinship:grant user 42 group finance
php artisan kinship:revoke user 42 group finance
php artisan kinship:grant role manager permission role.create role.update
php artisan kinship:revoke role manager permission role.update
php artisan kinship:grant group finance role reviewer
php artisan kinship:revoke group finance role reviewer
php artisan kinship:grant group finance permission role.view
php artisan kinship:revoke group finance permission role.view
```

Role, group and permission selectors are exact names, not labels or wildcard patterns. A custom group model needs a `name` column and the relevant Kinship mutation methods. All requested names must resolve before any mutation. Multiple grants are handled in one transaction on the package database connection. Commands require host user and related models to use the same connection.

`--all` is an explicit selector for active permission records only (including reserved controls). Examples:

```bash
php artisan kinship:grant role manager permission --all
php artisan kinship:grant user 42 permission --all
php artisan kinship:revoke user 42 permission --all
```

The first changes a shared role, affecting its existing and future holders. `--all` on a revoke removes direct links to currently active permission records only; it does not remove other permission sources, or links to soft-deleted permission definitions. It is not an undo command: pre-existing direct grants may also be removed. Use named revocation for narrow changes. Catalog sync may subsequently reconcile catalog-managed roles.

### Organisation

```bash
php artisan kinship:grant user 42 role manager --unit=ikeja-branch --descendants
php artisan kinship:revoke user 42 role manager --unit=ikeja-branch
php artisan kinship:grant role manager inherits reviewer
php artisan kinship:revoke role manager inherits reviewer
```

These require organisation support and existing units/roles. Scoped assignment is an indefinite assignment (no starts/expires options in this release); reassigning the same user/role/unit replaces the previous time window through the existing service. Revocation is exact-unit only. Role inheritance reuses cycle checks.

### Workspaces

```bash
php artisan kinship:seed --sync --workspace=42
php artisan kinship:admin 17 --workspace=42
php artisan kinship:grant user 17 role manager --workspace=42
```

Workspace installations require `--workspace` or explicit `--global`. The user must resolve to that exact scope under the configured authorization context resolver. This does not provide access to every tenant or switch the user's current workspace. The workspace selector is the internal configured workspace identifier, not necessarily its public ULID. Global roles/groups can be maintained explicitly with `--global` but tenant users cannot be provisioned into global scope by this flag.

### PHPUnit

```php
protected function setUp(): void
{
    parent::setUp();
    $this->artisan('kinship:seed --sync')->assertExitCode(0);
    $this->user = $this->makeUser('Ekenekiso Ugbanawaji');
    $this->artisan('kinship:admin', [
        'user' => $this->user->getKey(),
    ])->assertExitCode(0);
}
```

For positive CRUD tests this removes the repeated permission list. For authorization tests use a user with only the permission under test and explicitly test denied access with it absent. Admin access can mask missing authorization controls. If a test requires a role object, create it separately and grant only the permissions needed (or explicitly use `--all` on that role).

### Lifecycle and limitations

The commands use the existing package mutation APIs, not raw pivot inserts. They preserve their cache invalidation and event behavior. When the audit subsystem is enabled, the command also records a `console.grant` or `console.revoke` activity with no actor model and the requested names in metadata. This records a successful request, not the exact changed-row count, including idempotent calls. CLI privileges are controlled by the host, and no human operator identity is inferred. As with trusted provisioning generally, do not run concurrent administrative definition changes outside a coordinated maintenance/provisioning process: the commands are not a replacement for the managed-administration lock protocol. Listener failures after commit may be reported even though the database transaction has already committed.

## Scoped administration and segregation of duties

This optional increment preserves the four-column grant result, recursive CTEs,
compiler, hash sets and existing migrations. It adds actor-authorized administration,
prospective conflicts, and an explicit contextual duty guard. It does not add tables.

### Enablement and control permission catalog

```php
'organization' => ['enabled' => true, 'snapshot_cache' => false, 'request_snapshot' => false],
'delegations' => [
    'enabled' => true,
    'permission' => 'airvend.delegate',
    'policy' => null,
],
'administration' => [
    'enabled' => true,
    'permission' => 'airvend.roles.manage',
    'roles' => ['officer', 'reviewer', 'approver'],
    'policy' => null,
],
'segregation' => [
    'enabled' => true,
    'conflicts' => [
        ['payment.create', 'payment.approve'],
    ],
    'duties' => [
        'payment.approve' => ['distinct_from' => ['created', 'reviewed']],
    ],
],
```

Enable `kinship.catalog.enabled` and run `php artisan kinship:seed --workspace=bank`
(or `--global` for global mode). Enabled control permissions are appended to the
existing catalog, including custom catalogs, if not already present. Repeated
seeding is idempotent. Control identities must be non-empty, exact and distinct.
Neither wildcard `*` nor `airvend.*` implicitly grants a reserved control permission:
list the exact permission in the intended catalog role's permissions array, or
assign it explicitly via trusted provisioning. Existing attachments are not removed
by a non-sync seed. Review old attachments when upgrading. Use `--sync` only with
care: it reconciles existing catalog role permissions. Renaming a control is not a
migration of grants; it switches the required canonical name. Seed the new name,
explicitly assign it, then retire/revoke the old permission as appropriate.
Delegation SQL and issuance use the same configured name; both reserved controls
are non-delegable. The old `DelegationService::CONTROL_PERMISSION` constant is
retained for source compatibility but is deprecated and is only the old default.
Cache keys include the configured control identities. Coordinated configuration
rollout and cache clearing are recommended for existing workers.

### Administration API

```php
$branchAdmin->assignRoleToAt(
    to: $officer,
    role: 'reviewer',
    scope: $ikejaBranch,
    startsAt: now(),
    expiresAt: now()->addDays(14),
);

$branchAdmin->revokeRoleFromAt(
    from: $officer,
    role: 'reviewer',
    scope: $ikejaBranch,
);
```

`assignRoleAt` / `removeRoleAt` remain trusted provisioning methods. Do not expose
them directly to untrusted requests. Bind `$branchAdmin` to the authenticated
actor and derive the unit from a trustworthy resource. Enforce impersonation and
application-level access policies at the host boundary.

The new API requires live, distinct users in the same workspace and connection,
valid scope, exact allowlisted active role, independently held permanent management
control and all effective permissions of the role (including inherited permissions).
An active grant with no expiry qualifies as permanent. Delegated/acting-only or
finite authority does not qualify. Roles containing reserved controls cannot be
administered by this API. Descendant grants (and replacing/revoking an existing
broad assignment) require permanent workspace-wide coverage for all required
permissions, not simply current subtree coverage. Local admins cannot create or
remove an unscoped role or edit role definitions. The feature is opt-in and an
empty role allowlist denies every managed operation. Administration in an active
acting-role session is rejected. Optional `ScopedAdministrationPolicy` provides
additional host rules. Control names and allowlists are trusted config.

A role assignment is a durable administrative mutation, not a delegation. It does
not automatically disappear when the administrator leaves. Trusted role definition
edits can change an existing assignment's capabilities, and must be governed
separately. The service does not provide temporary administrator support,
fine-grained subtree management, or role-definition management.

### Static conflicts (incompatible entitlements)

`segregation.conflicts` contains pairs of exact permission identities. Both scoped
assignment APIs and delegation issuance validate the recipient's resulting grants
inside the mutation transaction, including grants obtained via roles, groups,
inheritance, direct permissions and registered structured sources. The check uses
all active and future intervals, not only the currently effective snapshot. A
workspace-wide grant overlaps every matching local scope; sibling units are
independent. Adjacent half-open intervals do not overlap. Conflicting assignments
roll back. The check conservatively rejects a new grant when another conflict
already exists in that recipient's workspace. Revocations remain available.
Managed mutations lock affected user rows, in deterministic order for multiple
users, on engines with row locks. The administration and delegation issuance
checks also reject relevant current actor entitlement conflicts. Broad administration
conservatively checks current actor conflicts across the workspace.

Other legacy trusted write paths (direct/group role assignment, role definition or
hierarchy edits, raw SQL and external sources) are not made transactional SoD
mutation APIs. They can create conflicts later. The explicit
runtime duty guard below is essential for protected operations. Already issued
delegations remain subject to independent authority and interval checks;
subsequent issuer duty conflicts are not a new live delegation revocation condition.
The recipient's protected operations remain subject to the duty guard. Host must
serialize graph, grant, policy and workflow changes as needed for strict concurrency
semantics. No distributed cache atomicity guarantees are added.

### Dynamic duties (maker/checker)

```php
// Within the application's transaction, lock the payment row, read trustworthy
// creator/reviewer IDs, check workflow state and then execute the approval.
$actor->authorizeDuty(
    permission: 'payment.approve',
    scope: $payment->unit,
    performedBy: [
        'created' => $payment->created_by,
        'reviewed' => $payment->reviewed_by,
    ],
);
```

`allowsDuty(...)` returns a boolean; `authorizeDuty(...)` throws Laravel's
AuthorizationException for denial. Missing required history or same actor denies.
The guard resolves the current full entitlement snapshot from SQL (not a stale
persistent cache) and checks conflicts at the exact requested unit; it also respects
an active acting-role restriction. It checks the authenticated subject's actual
entitlement, not role seniority. The history map must be taken from trusted persisted
application data, never supplied by the client. Kinship does not store workflow
records, lock the host resource, implement monetary limits or execute the operation.
Use it in the same transaction as the business action. The built-in compiled resolver
is required. Actor reload and authoritative permission collection add reads for
this explicit, security-sensitive path.

`hasPermission` / `hasPermissionAt` continue to answer entitlement questions, not
contextual workflow authorization. They do **not** automatically run duty rules.
Every SoD-protected action must use the duty guard or an equivalent host policy;
UI checks and ordinary permission middleware alone are insufficient. This separation
keeps the existing warm-cache lookup and standardized SQL grant contract unchanged.

### Verification

```sh
python3 benchmarks/check-delegations.py
php benchmarks/check-duties.php
php benchmarks/check-compiler.php
vendor/bin/phpunit --filter ScopedAdministrationTest
composer check
```

Standalone SQL/logic checks are runnable without Laravel. Full Laravel integration,
production database and concurrent authorization testing are release gates.

#### HTTP edge enforcement

Use the optional `kinship.duty` and `kinship.permission.at` route middleware after authentication and binding; see [Resource middleware](resource-security.md). The transactional duty recheck remains necessary for mutable business state.

## Delegated authority

Delegation is an optional extension of the organizational permission collector. It is not impersonation, a position change, role assignment, or transfer of ownership. It grants one canonical permission at one exact unit, for a bounded interval. It does not grant a role or any descendant authority. Use separate explicit delegations for additional permissions or units.

### Installation

For a new installation, merge the following keys into the host's published `config/kinship.php`, and run `php artisan config:clear` and `php artisan migrate` before enabling delegation in requests. Existing installations require a reviewed [migration plan](models-data-and-audit.md). The organization migration creates `delegations` even when the delegation feature itself is disabled. Workspace-only installations do not load organization migrations.

```php
'organization' => [
    'enabled' => true,
    'snapshot_cache' => false, // live authoritative checks are the default
    'request_snapshot' => false,
],
'delegations' => [
    'enabled' => true,
    'policy' => null,
],
// Inside the existing tables array:
'delegations' => 'delegations',
```

Configure `kinship.delegations.permission` (default `kinship.delegate`), enable catalog seeding, and run `kinship:seed` for the desired scope. The enabled control permission is created automatically by the catalog seeder. Assign it only to trusted users or appropriate roles, at the applicable scope. See [Scoped administration and duties](administration-and-delegation.md) for renamed controls and explicit grants. It is not automatically granted or delegated. The requested permission and control permission must both be independently held by the issuer. Only the built-in database-backed grants qualify; custom sources and acting-role-only grants do not qualify. A recipient may delegate a permission only if independently entitled to it and to the control permission; delegation chains are not supported.

```php
$id = $financeManager->delegatePermissionAt(
    to: $financeOfficer,
    permission: 'payment.approve',
    scope: $finance,
    expiresAt: now()->addDays(14),
    startsAt: now(),
);

$financeOfficer->hasPermissionAt('payment.approve', $finance);
$financeManager->revokeDelegation($id); // true on first revocation, false thereafter
```

The example assumes the manager independently holds `payment.approve` and `kinship.delegate` at Finance. All other authorization grants remain independent. The method returns a delegation ID, not the recipient. Revocation is issuer-only and records `revoked_at`. This API does not expose administrative revocation on behalf of another issuer.

### Security and domain boundaries

- Both identities must be persisted, live, and in the same workspace as the target unit. The host's configured user workspace column must be SQL-verifiable; custom context resolvers without such a column are not supported for delegation. Global mode is supported by design but has not been integration-tested.
- The grantor must hold both permissions at issuance; SQL also checks both on every fresh snapshot. Grantor role inheritance and ancestor grants are resolved by the same recursive CTE as other grants.
- A delegation is exact-unit only, never workspace-wide or implicitly inherited by descendants. The grantor's own workspace-wide or descendant authority may qualify, but only the explicitly selected unit is delegated.
- The requested window is bounded, UTC second precision, inclusive start and exclusive expiry. The effective window is the intersection of the delegation, target authority and control authority intervals. No cron or queue is needed. Overlapping independent grants are combined by union semantics.
- A delegation loses effectiveness if the underlying authority is removed or expires. Because authorization is dynamically intersected, an unrevoked delegation can become effective again if qualifying authority is restored before the delegation's own expiry. Explicit revocation is permanent. Package-managed user deletion revokes incoming/outgoing delegations when the feature is enabled. The host must not reuse user identifiers and must manage raw SQL/bulk deletion explicitly.
- This is a trusted application mutation API like `assignRoleAt`. The host **must** authenticate the real issuer and enforce permission-delegation business rules, e.g. deny impersonated issuance, restrict sensitive permissions, and enforce separation of duties. Never accept an arbitrary grantor ID from an untrusted HTTP request. Permission to exercise a business operation still does not imply the right to execute it for every resource, amount or workflow state.
- An optional host policy can reject issuance: implement `Tetranyble\Kinship\Contracts\DelegationPolicy` and set `kinship.delegations.policy` to the class. It receives grantor, grantee, canonical permission, unit, and UTC immutable start/end. It is an issuance-time veto, not a runtime conditional-grant or generalized segregation-of-duties engine. If the policy changes, revoke affected existing delegations explicitly.

### Table and SQL pipeline

`delegations`: id, workspace_id, grantor_id, grantee_id, permission_id, unit_id, starts_at, expires_at, revoked_at, created_at, updated_at. Composite unit/workspace foreign key; permission foreign key. User IDs follow the existing host-owned unsigned-bigint pivot convention. The table name is configurable. Permission identity is its database ID; renaming a permission preserves the grant, like other permission assignments.

The collector selects the recipient and live grantors for unrevoked, unexpired delegations, including future delegations. Both role and unit recursive CTEs carry `subject_id`, preserving separation between grantor and grantee. `kinship_base` contains independent grants for those subjects. The final UNION emits the recipient's own grants and exact-unit delegated grants intersected with both of the grantor's independent permission windows. The outer query still adds valid-unit markers. Output remains `name, unit_id, starts_at, expires_at`; no snapshot format change, no second authorization engine, no closure tables, no new dependency. The compiler's timestamp memoization and independent scoped hash sets remain unchanged. Query count refers to normal compatible database-backed permission collection, not issuance, resource loads, acting roles, or cache validation.

### Cache consistency

Subject grant changes rotate the workspace generation when delegation is enabled, so all recipients depending on that issuer are invalidated without a dependency graph or extra warm lookup. User identity changes rotate the global definitions generation. This is conservative and can increase cache churn in large workspaces; it has not been load-tested. Snapshot caching preserves the transaction and after-commit behavior described in [compiled authorization](authorization-and-caching.md). Request-consistent mode may retain external changes until the next request/validity boundary. The database and external cache are not atomic; raw writes, crashes, invalidation failures and concurrent updates remain limitations. Use live resolution for strict authoritative checks. Clear the Kinship cache namespace on feature toggles/deployments that change authorization semantics, especially before re-enabling delegation; stale snapshots compiled while delegation was previously enabled must not be reused. Do not enable persistent caching with mutable custom global scopes or policies that are not covered by version invalidation.

### Verification

```bash
python3 benchmarks/check-delegations.py
php benchmarks/check-compiler.php
vendor/bin/phpunit --filter DelegationTest
composer check
```

The standalone Python harness executes SQL emitted by the actual PHP query class using minimal builder stubs, not Laravel. It uses a synthetic SQLite schema. The PHPUnit suite covers API issuance, revocation, query budgets, expiry, no re-delegation and the policy veto. Production MySQL/PostgreSQL/MariaDB, Laravel runtime integration, query latency and distributed cache concurrency require further verification. Full scoped administration of roles and generic separation-of-duties policy evaluation are outside the delegation feature.

The three new unit leadership management actions and usage are documented in [unit leadership](unit-leadership.md).
