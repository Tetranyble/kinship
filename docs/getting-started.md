# Installation and practical usage

## 1. Install and configure

Use a published version when available, or add a local Composer path repository while developing:

```json
{
  "repositories": [
    {"type": "path", "url": "packages/Tetranyble/Kinship", "options": {"symlink": true}}
  ]
}
```

```bash
composer require tetranyble/kinship:@dev
php artisan vendor:publish --tag=kinship-config
```

For a published version use a pinned version constraint appropriate to your application's compatibility policy. The current development schema has no automatic data-preserving upgrade from previous Kinship migration histories. See [schema baseline](models-data-and-audit.md).

Use a conventional integer-key authenticatable model, or adapt the package migrations for your host-owned identifier types. Add the core concern:

```php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Tetranyble\Kinship\Concerns\HasRolesAndPermissions;
use Tetranyble\Kinship\Concerns\HasMemberships;

class User extends Authenticatable
{
    use HasRolesAndPermissions;
    use HasMemberships; // optional: organization support
}
```

In the published config set `models.user` to `App\Models\User::class` if auth provider discovery is not appropriate. Edit the individual keys, retaining other defaults. For a new single-workspace app requiring organizational access, management and audit:

| Configuration path | Example value |
| --- | --- |
| `workspace.enabled` | `false` (only for a genuinely single-workspace app) |
| `catalog.enabled` | `true` |
| `organization.enabled` | `true` |
| `organization.catalog.enabled` | `true` |
| `organization.position_authorization` | `true` if required |
| `management.enabled` | `true` if required |
| `audit.enabled` | `true` if required |
| `audit.persist` / `audit.dispatch_events` | `true` / `true` |
| `audit.namespace` | a stable, installation-specific string |
| `audit.actor_guard` | your actual guard, e.g. `api` |
| `cache.consistency` | `strict` (default) |
| `cache.enabled` | `true` (strict mode ignores cached grants) |
| `organization.snapshot_cache` / `organization.request_snapshot` | `false` / `false` |

For multi-tenancy use the [workspace contract or resolver](configuration-and-workspaces.md) rather than forcing global mode. For simple RBAC leave organization and optional features disabled. Configure UTC database sessions, synchronized clocks and compatible column types before enabling time-bounded features.

```bash
php artisan config:clear
php artisan migrate
php artisan kinship:seed --dry-run
php artisan kinship:seed --sync
php artisan kinship:seed --only=organization --global
```

The final command is only for an enabled organization catalog. In tenant mode specify `--workspace=42` for each catalog instead of omitting scope or using global. The default organization catalog creates eight unit types, nine units and nine positions. It creates no users, memberships or position role mappings. Seed management permissions before using participating position mutations when management is enabled.

## 2. Define permissions and reusable roles

Edit the published catalog, preserving the starter resources if you want them. Example custom entries:

```php
'permissions' => [
    'payment.view',
    'payment.create',
    'payment.approve',
],
'roles' => [
    'transaction-maker' => [
        'label' => 'Transaction Maker',
        'permissions' => ['payment.view', 'payment.create'],
    ],
    'transaction-approver' => [
        'label' => 'Transaction Approver',
        'permissions' => ['payment.view', 'payment.approve'],
    ],
],
```

This is a partial catalog example, not a replacement for the complete configuration. Explicitly retain any starter roles your application needs. `--sync` reconciles permissions of configured roles; without it grants are additive. Reserved management/control permissions require explicit assignment, not wildcard expansion. Role inheritance is managed through `inherits()` / `stopsInheriting()` or the CLI; it is not automatically inferred from job titles.

```bash
php artisan kinship:seed --sync
php artisan kinship:grant user 42 role transaction-maker
php artisan kinship:grant user 42 permission payment.view
php artisan kinship:revoke user 42 role transaction-maker
```

The last operation does not remove the independent direct permission. Groups offer another independent grant path: `assignGroups`, group `assignRoles`, `givePermissionTo` and `addMembers`. See [groups](authorization-and-caching.md).

## 3. Assign scoped and appointment-derived roles

Assuming the same-workspace `$finance`, `$financeOfficer`, `$peter` and `$james` models exist, a trusted provisioning operation can do the following:

```php
$james->assignRoleAt('transaction-maker', $finance);
$financeOfficer->assignRole('transaction-maker');
$peter->memberships()->create([
    'workspace_id' => $finance->workspace_id,
    'unit_id' => $finance->getKey(),
    'position_id' => $financeOfficer->getKey(),
    'status' => 'active',
]);
$peter->hasPermissionAt('payment.create', $finance); // true if not restricted

$restriction = $peter->restrictPermission(
    'payment.create',
    scope: $finance,
    expiresAt: now()->addDays(3),
    reason: 'Access review',
);
$peter->hasPermissionAt('payment.create', $finance); // false
$james->hasPermissionAt('payment.create', $finance); // unaffected
$peter->liftPermissionRestriction($restriction->uuid);
```

Position authorization must be enabled. Scope omitted means workspace-wide deny; explicit unit means exact-unit deny. Use one permission per restriction. A restriction never grants a permission, and expiry restores only valid underlying grants. Transfer an employee by ending the old membership and creating another inside a transaction. Independent grants require separate review. See [position authority](organization.md) and [organization lifecycle](organization.md).

## 4. Protect HTTP routes

For general workspace-wide permission checks:

```php
Route::get('roles', [RoleController::class, 'index'])
    ->middleware(['auth:api', 'kinship.permission:role.index']);
```

If your app already uses `permission:role.index`, map `permission` to `Tetranyble\Kinship\Http\Middleware\PermissionMiddleware` in the host's middleware aliases. Do not overwrite another authorization package's alias accidentally.

For scoped resources, integrate the model:

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Tetranyble\Kinship\Concerns\HasAuthorizationContext;
use Tetranyble\Kinship\Contracts\AuthorizableResource;
use Tetranyble\Kinship\Models\Unit;

class Request extends Model implements AuthorizableResource
{
    use HasAuthorizationContext;

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function authorizationActors(): array
    {
        return ['requested' => $this->user_id];
    }
}
```

The host owns the request schema, including UUID generation, `unit_id` and history. Adapt `authorizationScope()` when a resource derives scope from a branch or parent. The contract expects persisted trusted state, not a request payload. Example without mandatory global resource mapping:

```php
Route::get('requests/{request}', [RequestController::class, 'show'])
    ->middleware([
        'auth:api',
        'kinship.permission.at:request.view,request,'.\App\Models\Request::class,
    ]);
```

Both `show(HttpRequest $http, string $request)` and a model-bound `show(HttpRequest $http, Request $request)` are supported. The locator uses the configured key (no automatic fallback from a UUID to an integer). For nested paths enforce parent-child constraints in a configured nested alias or custom resolver and in the domain repository. An explicit class alone is not parent validation. Do not combine unscoped permission middleware with scoped middleware unless both grants are deliberately required. For list endpoints filter the query to the actor's authorized resources; resource middleware does not filter collections. Use `kinship.duty` for historical actors and recheck persisted state under the transaction lock before approval.

## 5. Manage access through trusted commands or managed services

`kinship:admin` grants current active definitions, not a bypass. A reusable test helper in your host test suite:

```php
protected function makeAdmin(string $name = 'Test Administrator'): User
{
    $user = $this->makeUser($name);

    $this->artisan('kinship:admin', [
        'user' => $user->getKey(),
    ])->assertExitCode(0);

    return $user;
}

protected function setUp(): void
{
    parent::setUp();
    $this->artisan('kinship:seed --sync')->assertExitCode(0);
    $this->user = $this->makeAdmin();
}
```

Use this for positive endpoint behavior/pagination tests. For authorization tests, create narrowly entitled users and test explicit denial, wrong tenant and restriction cases. Use workspace options when needed. If testing a role-dependent endpoint, grant the required role as well; direct permission grants are not role membership.

For actor-authorized administration use the `ManagementService` and the appropriate route management permission. Example:

```php
$management->assignRole(actor: $administrator, subject: $employee, role: $role);
```

This requires the administrator to independently hold the relevant permanent workspace-wide control and target permissions, satisfy host policy, and meet the service's target restrictions. Reserved grants, trusted provisioning and referenced-definition rules are described in [managed administration](administration-and-delegation.md). Do not expose `assignRoles()`, repository mutations or console provisioning directly through public controllers. There is no full administrative HTTP API shipped by Kinship.

## 6. Read/write data and activities

```php
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;

$role = app(RoleRepository::class)->findByUuidAtOrFail($uuid, $trustedWorkspace);
```

For a global application use the configured global scope value for structural/role repositories, not `null` as a tenant wildcard. Activity global scope is SQL null. Public Eloquent IDs are `uuid` ULIDs; protect the fillable UUID field against client edits and keep it stable. Use explicit Laravel API resources rather than returning all fillable attributes or relations.

For a business resource using `HasAuditTimeline`, call `recordActivity()` and retrieve `activityTimeline()` only after authorizing that resource. With `LogsAuditChanges`, implement `Auditable` and return an explicit safe field allowlist. Store no secrets, tokens or unfiltered request bodies. If durable delivery or legal immutability is required, implement an outbox and independent protected storage before relying on the event/audit layer.

## 7. Validate before release

Follow [production readiness](operations-and-migrations.md) and [releasing](operations-and-migrations.md). In particular, keep strict consistency mode until revision/other cache qualification passes, verify the actual database engine and deploy only a tested schema. Optional features have dependencies; disabling a security feature is not a safe substitute for a migration or policy fix.

For managed organization CRUD, authorized audit retrieval, durable delivery and the optional transactionally versioned cache, see [Production hardening](operations-and-migrations.md).

## Designating a unit head

Use `ManagementService::setHeadPosition()` and create the head’s membership through the existing managed appointment API. For acting appointments, succession and permission checks see [unit leadership](unit-leadership.md).
