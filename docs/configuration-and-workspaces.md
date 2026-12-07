# Configuration and workspaces

## Configuration and schema

### Core configuration

Kinship owns role/permission authorization only. It does not derive authorization from Laravel guard names. Authentication must establish the subject before Kinship middleware runs.

```php
'models' => [
    'role' => Role::class,
    'permission' => Permission::class,
    'group' => Group::class,
    'workspace' => App\Models\Workspace::class,
    'user' => null,
],

'tables' => [
    'roles' => 'roles',
    'permissions' => 'permissions',
    'role_user' => 'role_user',
    'permission_user' => 'permission_user',
    'permission_role' => 'permission_role',
    'groups' => 'groups',
    'group_user' => 'group_user',
    'group_role' => 'group_role',
    'group_permission' => 'group_permission',
],

'columns' => [
    'role_foreign_key' => 'role_id',
    'permission_foreign_key' => 'permission_id',
    'user_foreign_key' => 'user_id',
    'group_foreign_key' => 'group_id',
],
```

The supplied migrations use unsigned big integer subject/role/permission keys. Applications using UUID/ULID keys should publish and adapt the migrations, then set `migrations.load=false`. Workspace identifiers are stored canonically as strings and may be integer, UUID, ULID, or string values.

### Workspace

```php
'workspace' => [
    'enabled' => null,
    'resolver' => Tetranyble\Kinship\Workspace\ModelWorkspaceResolver::class,
    'context_resolver' => Tetranyble\Kinship\Workspace\ModelAuthorizationContextResolver::class,
    'subject_foreign_key' => 'workspace_id',
    'role_foreign_key' => 'workspace_id',
    'group_foreign_key' => 'workspace_id',
    'global_scope_value' => '__kinship_global__',
    'mapping' => [
        'relationship' => null,
        'subject_foreign_key' => null,
        'workspace_owner_key' => null,
        'role_foreign_key' => null,
        'group_foreign_key' => null,
    ],
],
```

`models.workspace` is the single configured host tenant model. It must be an Eloquent model implementing `Tetranyble\Kinship\Contracts\Workspace`; the optional `IsWorkspace` trait supplies the conventional identifier and inverse relationships. `role_foreign_key` and `group_foreign_key` are intentionally separate so an existing role table and an existing team/access-group table do not have to share a physical tenant column name. `enabled=null` auto-detects `WorkspaceSubject`, a mapping override, or a configured user model implementing the subject contract. A workspace-aware subject without an identifier fails closed.


### Host-owned group model

The default `Tetranyble\Kinship\Models\Group` is optional. A host application may configure any Eloquent model implementing `Tetranyble\Kinship\Contracts\Group`:

```php
'models' => [
    'group' => App\Models\Team::class,
],

'group' => [
    'lookup_columns' => ['code'],
],
```

`Tetranyble\Kinship\Concerns\IsGroup` supplies the conventional relationships, mutation helpers, scope immutability, and cache invalidation. The contract requires only a persisted group identifier and workspace identifier. Group `name`, `label`, `description`, `is_system`, soft deletes, timestamps, and BIGINT identifiers are defaults of the package-owned schema, not package-wide requirements.

When using an existing group table or UUID/ULID identifiers, the application should own/adapt the migrations and set `kinship.migrations.load=false` so the package does not also create its conventional schema.

### Cache

```php
'cache' => [
    'consistency' => 'strict', // strict, revision, eventual
    'enabled' => true,
    'store' => null,
    'prefix' => 'kinship',
    'ttl' => 3600,
],
```

Strict mode reads the primary database. Revision mode uses a transactional database revision; eventual mode uses cache generations. See [production hardening](operations-and-migrations.md) for installation and guarantees.

### Permission catalog

The catalog is disabled by default and never runs automatically. Enable it explicitly, then use:

```bash
php artisan kinship:seed --dry-run
php artisan kinship:seed
php artisan kinship:seed --workspace=<id>
php artisan kinship:seed --global
php artisan kinship:seed --sync
```

There is no guard option because authentication strategy is not part of authorization identity.

### Schema

#### roles

- unsigned bigint `id`
- `name`, optional `label`, optional `description`
- integer `order`
- boolean `is_system`
- indexed non-null workspace scope column
- timestamps and `deleted_at`
- unique `(name, workspace_scope_column)`

#### permissions

- unsigned bigint `id`
- unique `name`
- optional `label`, optional indexed `group`
- timestamps and `deleted_at`

#### role_user

- subject key + role key
- composite primary key
- timestamps

#### permission_role

- permission key + role key
- composite primary key
- timestamps

#### permission_user

- permission key + subject key + workspace scope
- composite primary key over all three columns
- subject/scope index
- timestamps

#### groups (default package migration)

- unsigned bigint `id`
- `name`, optional `label`, optional `description`
- boolean `is_system` metadata
- indexed non-null configured group workspace scope column
- timestamps and `deleted_at`
- unique `(name, workspace_scope_column)`

These are conventional defaults for `Tetranyble\Kinship\Models\Group`. Host-owned models may use different fields, table names, primary-key types, deletion behavior, and workspace column names as long as their contract/configuration supplies the required authorization semantics.

#### group_user

- group key + subject key
- composite primary key
- reverse lookup index
- timestamps

The membership pivot deliberately has no workspace column: the tenant is defined by the group. One identity may therefore have memberships in groups belonging to several tenants, while authorization activates only the current workspace.

#### group_role / group_permission

- group + role or group + permission composite primary key
- timestamps
- role/group workspace equality is enforced by Kinship mutations, and authorization queries independently require both principals to match the current workspace

The workspace column on `permission_user` is intentional: direct grants are workspace-local instead of silently applying to every workspace belonging to the same subject.

### Existing installations

The consolidated baseline does not ship the historical upgrade migration. Older schemas with `guard_name` or unscoped direct grants need an explicit, reviewed data-preserving migration. Never guess tenant assignment or reset retained data. See [legacy migration planning](operations-and-migrations.md).

### Extension points

Kinship exposes `PermissionCacheStore`, `PermissionNameResolver`, `EffectiveRoleResolver`, `WorkspaceResolver`, `AuthorizationContextResolver`, `PermissionCatalog`, and `PermissionGrantSource`. Authentication guard resolution is deliberately not an extension point because it is outside RBAC semantics.

## Workspace integration

Workspace authorization is an optional capability layered over Kinship's RBAC core. A non-workspace application uses the same package, tables, and APIs without implementing any workspace type.

### Activation rules

`kinship.workspace.enabled` accepts three values:

| Value | Behavior |
| --- | --- |
| `false` | Force global authorization, even if models implement workspace contracts |
| `true` | Force workspace authorization; normally paired with a custom resolver or mapping |
| `null` | Enable for a `WorkspaceSubject`, a configured user model implementing that contract, or a mapping override |

The database shape never depends on this decision. The roles table always has a non-null string scope column. Global applications use the configured sentinel; workspace applications store a canonical string representation of their integer, UUID, ULID, or string identifier.

This separates two concerns:

- model/configuration capabilities decide runtime authorization behavior;
- a stable schema prevents configuration changes from creating missing-column failures.

### Identity contracts

The workspace marker is deliberately small:

```php
interface Workspace
{
    public function getWorkspaceIdentifier(): int|string;
}
```

The user/actor marker is equally small:

```php
interface WorkspaceSubject
{
    public function getWorkspaceIdentifier(): int|string|null;
}
```

Neither contract requires an Eloquent relationship. This allows domain-selected workspaces, session state, subdomain context, aggregate roots, and custom persistence arrangements without pretending every application has the same relationship topology.

The host tenant model is configured once at `kinship.models.workspace`:

```php
'models' => [
    'workspace' => App\Models\Workspace::class,
],
```

Kinship does not ship or own a workspace table/model. The host `Workspace` model must extend Eloquent `Model` and implement the workspace contract. `IsWorkspace` is an optional convenience trait, not a base class requirement.

An active workspace subject returning `null` fails closed: role queries intentionally return no results. Global roles are not an implicit fallback.

### Direct foreign-key integration

For the conventional user-belongs-to-workspace design:

```php
// config/kinship.php
'models' => [
    'workspace' => App\Models\Workspace::class,
],

'workspace' => [
    'enabled' => null,
    'subject_foreign_key' => 'workspace_id',
    'role_foreign_key' => 'workspace_id',
    'group_foreign_key' => 'workspace_id',
],
```

```php
use Tetranyble\Kinship\Concerns\BelongsToWorkspace;
use Tetranyble\Kinship\Concerns\HasRolesAndPermissions;
use Tetranyble\Kinship\Contracts\WorkspaceSubject;

class User extends Authenticatable implements WorkspaceSubject
{
    use HasRolesAndPermissions;
    use BelongsToWorkspace;
}
```

`BelongsToWorkspace` supplies:

- `getWorkspaceIdentifier()` from the configured subject foreign key;
- `kinshipWorkspace()` as a `BelongsTo` relation;
- relationship fallback when the foreign key is absent but a workspace model is loaded.

The configured `models.workspace` model must implement the workspace marker:

```php
use Tetranyble\Kinship\Concerns\IsWorkspace;
use Tetranyble\Kinship\Contracts\Workspace as WorkspaceContract;

class Workspace extends Model implements WorkspaceContract
{
    use IsWorkspace;
}
```

`IsWorkspace` supplies the identifier and optional `kinshipUsers()`, `kinshipRoles()`, and `kinshipGroups()` inverse relationships.

The contract does not require a literal `id` or `workspace_id` field. A host model may use UUID/ULID/string owner keys and may implement `getWorkspaceIdentifier()` directly. `kinship.models.workspace` is authoritative; a stale or legacy `workspace.mapping.model` entry is ignored rather than creating a second model source of truth.

### Manual contract implementation

The trait is optional. Implement only the identity method when the application already owns its relationships:

```php
class User extends Authenticatable implements WorkspaceSubject
{
    use HasRolesAndPermissions;

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function getWorkspaceIdentifier(): int|string|null
    {
        return $this->workspace_id;
    }
}
```

The method may return the currently selected membership workspace instead of a persisted user column. That makes many-to-many membership designs first-class.

### Configuration adapter

If the host user model cannot implement package contracts, supply all mapping fields:

```php
'models' => [
    'workspace' => App\Models\Workspace::class,
],

'workspace' => [
    'mapping' => [
        'relationship' => 'workspace',
        'subject_foreign_key' => 'tenant_uuid',
        'workspace_owner_key' => 'uuid',
        'role_foreign_key' => 'tenant_role_uuid',
        'group_foreign_key' => 'tenant_group_uuid',
    ],
],
```

Resolution order is:

1. Read `tenant_uuid` from the subject.
2. If absent, resolve the configured `workspace` relationship.
3. Validate that the related object is the configured `models.workspace` model and implements the workspace contract.
4. Read its workspace identifier.

Mapping fields are optional overrides. Unspecified foreign keys fall back to the top-level workspace keys, and an unspecified owner key falls back to the configured Workspace model's Eloquent primary key. Role and group scope keys are independent so existing tables may use different physical tenant columns without changing the authorization boundary.

### Custom resolver strategy

Use a custom `WorkspaceResolver` when context comes from middleware, a request domain, a session-selected membership, or another package:

```php
final class DomainWorkspaceResolver implements WorkspaceResolver
{
    public function __construct(private CurrentWorkspace $current) {}

    public function resolve(Model $subject): int|string|null
    {
        return $this->current->identifier();
    }
}
```

```php
'workspace' => [
    'enabled' => true,
    'resolver' => App\Authorization\DomainWorkspaceResolver::class,
],
```

The service provider resolves the class through Laravel's container, so constructor dependencies are supported. An application may alternatively bind `WorkspaceResolver::class` before Kinship registers.

For complete context replacement, implement and bind `AuthorizationContextResolver`. It receives the subject and must return an `AuthorizationContext`.

### Identifier rules

Workspace identifiers may be integers or non-empty strings. Internally Kinship compares their canonical string representation strictly. Thus integer `42` and database string `"42"` describe the same persisted scope without PHP loose-equality behavior.

The identifier must not equal `kinship.workspace.global_scope_value`. Keep that sentinel private to Kinship and choose a value that cannot be a real application key.

### Global versus unresolved context

These states are intentionally distinct:

| State | Stored/query scope | Authorization |
| --- | --- | --- |
| Workspace feature disabled | global sentinel | global roles may authorize |
| Workspace enabled with identifier | canonical identifier | only matching workspace roles authorize |
| Workspace enabled without identifier | none | fails closed |

This prevents an incomplete workspace login or resolver failure from inheriting global privileges.

### Context switching

Every permission and acting-role cache entry is keyed by subject and workspace fingerprint. Reusing the same user instance after a workspace switch therefore cannot return permissions from the previous workspace.

`roles()` always scopes queries to the current context. `allRoles()` is intentionally unscoped and exists for persistence/administrative tooling. Never use `allRoles()` to make an authorization decision.

If application code changes external resolver state and has also manually loaded Eloquent relationships, call:

```php
$user->forgetKinshipAuthorizationCache();
```

Kinship's own authorization methods query their scoped relationships and do not trust an old loaded `roles` collection.

### Direct permissions

Permission definitions are global and unique by name. Direct user permissions are stored with the current workspace scope, so they do not cross workspace boundaries.

For workspace-varying grants, attach the permission to a workspace-scoped role instead.

### Catalog seeding by scope

When the optional permission catalog is enabled, workspace applications must name the intended role scope:

```bash
php artisan kinship:seed --workspace=workspace-123
```

Run the command once for each workspace that needs the starter roles. Permission definitions are global and are reused; each command creates or updates the roles only in the named workspace. Use `--global` only when the application intentionally needs global roles:

```bash
php artisan kinship:seed --global
```

Kinship will not infer a current workspace in a console process and will not seed every workspace automatically.

### Security checklist

- Resolve workspace identity from trusted server-side state, not an unchecked request parameter.
- Return `null` when there is no verified workspace; Kinship will deny workspace roles.
- Keep `allow_unassigned` acting roles disabled unless the workflow explicitly requires role preview or assumption.
- Use `roles()`, `hasRole()`, and permission APIs for decisions; reserve `allRoles()` for administration.
- Configure mapping and column names before migrating.
- Test switching between two workspaces on the same authenticated user instance.
