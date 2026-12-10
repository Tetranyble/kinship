# Organization, positions and scoped authority

## Organizational structure

Kinship provides an opt-in organizational model alongside its existing workspace RBAC. A unit describes where a person belongs; a position describes their appointment; a membership associates a user with a unit and optional position. Groups remain access groups. By default organizational records do not grant authority. Opt into [position authorization](organization.md) to derive scoped roles from active memberships; independent [scoped assignments and inheritance](authorization-and-caching.md) remain available.

### Enable and migrate

Merge the new config into the application's published `config/kinship.php` (do not overwrite existing settings):

```php
'organization' => ['enabled' => true],
```

Then run `php artisan config:clear` and `php artisan migrate`. When `kinship.migrations.load` is false, publish the optional migration first using `php artisan vendor:publish --tag=kinship-organization-migrations`. Do not publish and auto-load duplicate copies. The optional migrations live in `database/organization-migrations` so migrating with the feature disabled does not mark them as already run. The directory contains nine creation files in the current baseline; see [migration ownership](models-data-and-audit.md). Enable before running migrations, and keep the flag enabled when rolling back the optional migration. Disabling the feature does not delete data.

All four structural table names may be configured under `kinship.tables` before migration. Internal structural columns use `workspace_id`, independent of the host's workspace column mapping. The value comes from Kinship's existing workspace identifier convention (string, max 191 bytes). The configured user foreign key is reused; user IDs use the existing Kinship unsigned-big-integer convention. Host-owned users and workspaces are not modified and receive no new foreign keys. In single-workspace mode, structural models default to the existing global sentinel; in workspace mode a workspace identifier must be provided explicitly.

### Relationship graph

```text
Workspace (host-owned identifier)
 ├──< UnitType
 └──< Unit
       ├── belongs to UnitType
       ├── belongs to Unit (parent, optional)
       ├──< Unit (children)
       ├──< Position
       └──< Membership
             ├── belongs to User (host-owned)
             ├── belongs to Position (optional, same unit)
             └── belongs to Membership (supervisor, optional)
```

Composite foreign keys enforce workspace consistency and prevent a position from being used in another unit. Types and unit slugs are unique per workspace; position slugs are unique per unit. Structural records cannot change workspace through model saves. Position unit and membership user/unit/position are immutable through model saves; transfers and promotions should end the previous appointment and create a new membership. Referential constraints restrict deleting referenced structural records; end memberships rather than deleting employment history.

### Example

```php
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\Position;

// Use a trusted workspace identifier resolved by the host application.
$scope = $workspace->getWorkspaceIdentifier();

$department = UnitType::create([
    'workspace_id' => $scope,
    'name' => 'Department',
    'slug' => 'department',
]);
$team = UnitType::create([
    'workspace_id' => $scope,
    'name' => 'Team',
    'slug' => 'team',
]);
$finance = Unit::create([
    'workspace_id' => $scope,
    'unit_type_id' => $department->id,
    'name' => 'Finance',
    'slug' => 'finance',
]);
$treasury = Unit::create([
    'workspace_id' => $scope,
    'unit_type_id' => $team->id,
    'parent_id' => $finance->id,
    'name' => 'Treasury',
    'slug' => 'treasury',
]);
$head = Position::create([
    'workspace_id' => $scope,
    'unit_id' => $finance->id,
    'name' => 'Head of Finance',
    'slug' => 'head-of-finance',
]);
```

Add `Tetranyble\Kinship\Concerns\HasMemberships` to the host user model alongside `HasRolesAndPermissions`. In the workspace context, create the appointments:

```php
$supervisor = $manager->memberships()->create([
    'workspace_id' => $scope,
    'unit_id' => $finance->id,
    'position_id' => $head->id,
    'is_primary' => true,
]);

$appointment = $employee->memberships()->create([
    'workspace_id' => $scope,
    'unit_id' => $treasury->id,
    'reports_to_id' => $supervisor->id,
    'is_primary' => true,
    'starts_at' => now(),
]);

$finance->descendants(); // Collection, breadth-first
$treasury->ancestors();  // Collection, nearest first
$appointment->supervisor; // Membership, not a role
$employee->activeMemberships()->with('unit', 'position')->get();
$employee->primaryMembership(); // nullable Membership
```

`memberships()` is an unscoped persistence relation, including history; it must not be used for access decisions. `membershipsInContext()` restricts reads to the subject's resolved current workspace. `activeMemberships()` additionally restricts by status and effective dates. New memberships require an existing user whose current authorization context matches the supplied workspace. With a custom context resolver, provision in the target context. `Unit::forWorkspace($workspaceId)` and equivalent model scopes are available for explicit tenant-filtered administrative reads. Model queries are not implicitly tenant-filtered; the host must enforce access to administrative reads and writes.

### Appointment lifecycle

`status` accepts `active`, `suspended`, or `ended`. `starts_at` defaults to now; `ends_at` is exclusive. Ended memberships cannot be reopened. Primary designation uses true or NULL (not false), with a unique index permitting at most one designated primary per user/workspace on SQLite, MySQL and PostgreSQL. Suspension or ending clears the designation. A future or expired designated primary reserves that slot until explicitly cleared; `primaryMembership()` nevertheless returns only an effective membership. Clear an existing designation before assigning a replacement inside a transaction.

```php
$appointment->update(['status' => 'ended', 'ends_at' => now()]);
```

The database migration targets SQLite, MySQL and PostgreSQL conventions. SQL Server's nullable unique-index semantics require a filtered unique index and separate compatibility work; it is not supported for this optional feature yet.

### Integrity and boundaries

Model saves reject self-reporting and circular unit/reporting hierarchies. Database composite foreign keys protect scope and appointment consistency even if model events are bypassed. Cycle checks, membership user existence/context, status and immutability checks are model-level, not database triggers. Do not perform raw or bulk graph mutations; serialize concurrent hierarchy changes per workspace in the host application. Concurrent reparenting can otherwise race the cycle checks. Reassign reports explicitly when a supervisor's appointment ends. Host applications must also clean up or end memberships when users are deleted or moved. These structural queries are not an authorization decision engine.

Organizational records do not replace scoped roles, group grants, role inheritance, delegation, or existing workspace authorization. The package does not provide closure tables, HR workflows, organization audit events, or automatic mappings between positions and roles. Existing role/permission resolution, middleware, grant caches and workspace contracts remain unchanged unless position authorization is explicitly enabled. Validate cross-workspace and revocation behavior against the complete test suite before deployment.

### Verification

Run `composer install` (or `composer update` to test other supported framework versions), then `composer test` and `composer check`. Tests cover disabled mode, global mode, workspace hierarchies, membership dates, primary uniqueness, cycles, cross-workspace references and non-escalation. Complete runtime validation before release.

## Starter organization catalog

`config/kinship.php` contains the opt-in `organization.catalog` with eight unit types, nine units and seven distinct position titles (nine unit-specific position records). These are starter examples, not mandatory organizational semantics. Head Office is a branch; Finance, Compliance and Technology are its departments; Accounts is a section and Treasury is a team within Finance; Ikeja and Lekki branches are under Lagos Region. Both branches receive the same two position titles. These hierarchy mappings are implementation assumptions; adjust them before seeding.

Enable `organization.enabled` before running the organization migrations, and set `organization.catalog.enabled` to true. Existing published configuration must be updated to include the new catalog. Run:

```
php artisan kinship:seed --only=organization --global --dry-run
php artisan kinship:seed --only=organization --global
php artisan kinship:seed --only=organization --workspace=bank
```

Use global mode only if workspace support is disabled. The default `kinship:seed` continues to seed authorization only. Dry-run validates the configured graph without database reads or writes; it does not verify conflicts with existing records. The organization seeder inserts missing rows using the repositories in a transaction, preserves existing names and identifiers, and rejects existing units with a different type or parent rather than moving them. It never deletes records. Configuration slugs are stable keys, not public URLs. No memberships or user role assignments are seeded by this command. Optional `position_roles` mappings can now be seeded when position authorization is enabled; see [Position authorization](organization.md). `--sync` is unsupported for organizations. Use trusted provisioning during development/setup; concurrent edits to organizational structures are not covered by this seeding workflow.

## Position authorization and individual restrictions

Enable `kinship.organization.enabled` and `kinship.organization.position_authorization`. The latter is false by default. Do not disable it in a deployment relying on restrictions: doing so removes both appointment grants and restriction enforcement. Use the built-in compiled permission resolver. Use UTC for database sessions and interval storage. Existing non-UTC membership timestamps must be corrected before using them as authorization intervals.

### Positions are role templates, not roles themselves

```php
$financeOfficer->assignRole('officer', includeDescendants: false);
$financeOfficer->assignRoles('reviewer', 'report-viewer');
$financeOfficer->removeRoles('reviewer');
$financeOfficer->syncRoles(['officer', 'report-viewer']);
$financeOfficer->hasRole('officer');
$financeOfficer->getAllPermissions(); // effective template permission names, not user entitlement
```

Plain `assignRoles` and `syncRoles` preserve descendant flags on retained mappings. `assignRole` explicitly sets the flag. The position belongs to one unit, so each active membership in that position grants its roles only at that unit, optionally including descendants. No grant is copied into `role_assignments`. Primary and secondary memberships are treated alike. Future memberships are included in compilation for cache transitions; suspended/ended/expired memberships do not grant. The user can retain independently assigned roles after suspension or transfer. Use ordinary membership model/repository saves; do not bulk update these tables if you require events and cache invalidation.

### Individual restrictions

```php
// Workspace-wide restriction: deny this exact permission at every unit and for unscoped checks.
$restriction = $peter->restrictPermission(
    permission: 'payment.create',
    expiresAt: now()->addDays(3),
    reason: 'Temporary payment access review',
);
// Lift this specific record before expiry. Does not lift any other overlapping restrictions.
$peter->liftPermissionRestriction($restriction->uuid);

// Exact-unit restriction only. Other units and unscoped checks are unaffected.
$peter->restrictPermission('payment.create', scope: $finance, startsAt: now()->addHour(), expiresAt: now()->addDays(3));
```

The null scope means the subject's current workspace, not all tenants. A unit restriction does not implicitly include descendants. Use workspace-wide restriction to disable a payment permission everywhere, or separate restrictions for specific units. A workspace-wide permission check does not know which unit is being accessed; use `kinship.permission.at` for unit-specific routes. `expiresAt: null` represents an indefinite restriction. Multiple restrictions may coexist; any effective matching restriction wins. Permission names are exact, not wildcard patterns. Lifting/expiry restores only still-existing grants. The restriction model has a ULID, repository, factory and relationships to user, permission and unit. The position-role pivot has a factory but no public UUID or standalone repository.

### Management and trust

`ManagementService::assignPositionRole`, `revokePositionRole`, `restrictPermission`, and `liftPermissionRestriction` enforce actor-level administration, target workspace, independent permanent authority and the host policy. The management action keys are `positions.assign_role`, `positions.revoke_role`, `permission_restrictions.index`, `permission_restrictions.view`, `permission_restrictions.create`, `permission_restrictions.lift`. Rerun authorization catalog seeding; seed management permissions before position provisioning when management is enabled. Managed administrators cannot assign reserved permissions or modify their own appointments. Restrictions of reserved controls require trusted provisioning. The model methods and repositories are trusted provisioning APIs, not HTTP authorization endpoints. Actor-authorized membership CRUD is not available. Use the management service for untrusted administrative input.

Domain events `PositionRoleChanged`, `MembershipAuthorityChanged`, and `PermissionRestrictionChanged` are dispatched after commit for managed/model mutation paths. The public provisioning services record activities when audit is enabled; actor-authorized operations supply an actor. Natural expiry is a time transition, not a persisted mutation event. Direct Eloquent saves have lifecycle events but not automatic service audit records. Lifting deletes the live restriction row; audit records retain the history when enabled. Restriction UUIDs must not be exposed as credentials.

### Catalog

Existing defaults are unchanged. Add the optional mapping, after defining the roles in the authorization catalog:

```php
'organization' => [
    'enabled' => true,
    'position_authorization' => true,
    'catalog' => [
        'enabled' => true,
        // unit slug => position slug => role name => include_descendants
        'position_roles' => [
            'finance' => [
                'finance-officer' => ['officer' => false],
            ],
            'ikeja-branch' => [
                'branch-manager' => ['manager' => true],
            ],
        ],
        // Retain the existing unit_types, units and positions defaults.
    ],
],
```

Seed authorization before organization. The matrix is additive; existing mismatched descendant scope is rejected rather than changed silently. No automatic role mappings are assumed by default. `--dry-run` validates configuration, not existing role availability. `--sync` remains authorization-only.

### Query and performance

The original recursive scope and inheritance CTE includes a new appointment seed, preserving four-column positive grant output (`name, unit_id, starts_at, expires_at`). Appointment provenance is carried internally through role inheritance so reserved controls are excluded even if a role is later edited. At the final combined query level, an `effect` field distinguishes allow/deny when this feature is enabled; existing custom structured source contracts still return four positive columns. The compiler keeps separate workspace and unit denial hash sets, applies deny precedence even to acting-role permissions, and records future start/expiry boundaries. The snapshot payload is version 3; old snapshots are rejected. Denials are included in the normal cold SQL statement, not a per-check database query. A warm valid snapshot retains O(1) average scoped permission lookup. Full permission-list construction still scales with list size. Position mapping, restriction and membership changes invalidate the workspace generation. For issuer restrictions, delegation windows are split at restriction start/end boundaries and only allowed segments are returned. Recipient restrictions are enforced by the compiler. Delegation chains remain prohibited. Direct raw positive grant queries are not a complete authorization decision; use compiled authorization APIs.

### Safety, testing and deployment

Two new create-only migrations (`position_role`, `permission_restrictions`) and a composite unique key in the existing position creation migration are part of the development baseline. Rebuild a disposable development database (or create a reviewed incremental migration for a populated database). Never run migrate:fresh on data you need. No extra dependencies. Existing host-owned user-key type conventions are unchanged. Do not reuse deleted user IDs while retaining associated authorization records; host provisioning owns identity lifecycle.

Prospective SoD checks evaluate potential grants without subtracting restrictions, so a temporary restriction cannot hide conflicts that will reappear at expiry. Position mapping and membership writes validate affected users and relevant delegation recipients; managed definition edits to referenced roles are blocked. The unit model rejects reparenting while descendant position mappings exist; remove and reapply these mappings under controlled administration to move units. Trusted raw SQL, bulk relationship writes, direct role-definition changes, database cascades, and event-suppressed writes can bypass mutation checks or invalidation. Trusted provisioning must be coordinated with live administration. The existing cache consistency limitations (database/cache non-atomicity) remain; use live compilation for sensitive operations if necessary. Actual MySQL/PostgreSQL/MariaDB concurrency and complete Laravel integration execution have not been verified in this environment.

Run `python3 benchmarks/check-position-authorization.py`, `php benchmarks/check-restrictions.php`, and `vendor/bin/phpunit --filter PositionAuthorizationTest`. The first executes production CTE SQL via a PHP query probe on SQLite; the second tests the real compiler and snapshot classes. The PHPUnit suite includes a cold/warm query-budget assertion, but is not yet executed here.

## Unit leadership

A unit may designate a head position; effective membership determines the substantive head. A time-bounded acting appointment is separate from authorization grants. See [unit leadership and managed appointments](unit-leadership.md).
