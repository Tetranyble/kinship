<?php

use App\Models\Workspace;
use Tetranyble\Kinship\Catalog\ConfigPermissionCatalog;
use Tetranyble\Kinship\Http\Middleware\DutyMiddleware;
use Tetranyble\Kinship\Http\Middleware\ManagementMiddleware;
use Tetranyble\Kinship\Http\Middleware\PermissionMiddleware;
use Tetranyble\Kinship\Http\Middleware\RoleMiddleware;
use Tetranyble\Kinship\Http\Middleware\ScopedPermissionMiddleware;
use Tetranyble\Kinship\Http\Middleware\ValidateImpersonationSession;
use Tetranyble\Kinship\Http\Middleware\ValidateStatelessImpersonation;
use Tetranyble\Kinship\Impersonation\GateImpersonationAuthorizer;
use Tetranyble\Kinship\Models\Group;
use Tetranyble\Kinship\Models\Permission;
use Tetranyble\Kinship\Models\Role;
use Tetranyble\Kinship\Permissions\DatabasePermissionGrantSource;
use Tetranyble\Kinship\Workspace\ModelAuthorizationContextResolver;
use Tetranyble\Kinship\Workspace\ModelWorkspaceResolver;

return [
    'models' => [
        'role' => Role::class,
        'permission' => Permission::class,
        'group' => Group::class,
        // Host-owned tenant model. It must implement Contracts\Workspace;
        // Concerns\IsWorkspace provides the conventional implementation.
        'workspace' => Workspace::class,
        'user' => null,
    ],

    // Opt-in organizational modeling, scoped assignments and role inheritance.
    // Membership grants scoped position roles only when position_authorization is enabled.
    'organization' => [
        // Appointment-derived scoped roles and explicit user permission restrictions.
        'position_authorization' => false,
        'enabled' => false,
        // Requires a shared, reliable versioned cache and package-managed writes.
        // Disable for authoritative live single-query checks.
        'snapshot_cache' => false,
        // Opt in to request-consistent snapshots: no remote version reads after
        // the first check, but external revocations are observed next request.
        'request_snapshot' => false,
        // Starter organizational matrix. Explicitly seed after enabling both flags.
        'catalog' => [
            'enabled' => false,
            // Optional unit => position => role => include_descendants mapping.
            'position_roles' => [],
            'unit_types' => [
                'directorate' => 'Directorate',
                'division' => 'Division',
                'department' => 'Department',
                'region' => 'Region',
                'branch' => 'Branch',
                'team' => 'Team',
                'section' => 'Section',
                'committee' => 'Committee',
            ],
            'units' => [
                'head-office' => ['name' => 'Head Office', 'type' => 'branch', 'parent' => null],
                'finance' => ['name' => 'Finance', 'type' => 'department', 'parent' => 'head-office'],
                'compliance' => ['name' => 'Compliance', 'type' => 'department', 'parent' => 'head-office'],
                'technology' => ['name' => 'Technology', 'type' => 'department', 'parent' => 'head-office'],
                'lagos-region' => ['name' => 'Lagos Region', 'type' => 'region', 'parent' => null],
                'ikeja-branch' => ['name' => 'Ikeja Branch', 'type' => 'branch', 'parent' => 'lagos-region'],
                'lekki-branch' => ['name' => 'Lekki Branch', 'type' => 'branch', 'parent' => 'lagos-region'],
                'accounts' => ['name' => 'Accounts', 'type' => 'section', 'parent' => 'finance'],
                'treasury' => ['name' => 'Treasury', 'type' => 'team', 'parent' => 'finance'],
            ],
            'positions' => [
                'finance' => [
                    'head-of-finance' => 'Head of Finance',
                    'finance-officer' => 'Finance Officer',
                ],
                'compliance' => [
                    'head-of-compliance' => 'Head of Compliance',
                    'compliance-officer' => 'Compliance Officer',
                ],
                'ikeja-branch' => [
                    'branch-manager' => 'Branch Manager',
                    'branch-operations-officer' => 'Branch Operations Officer',
                ],
                'lekki-branch' => [
                    'branch-manager' => 'Branch Manager',
                    'branch-operations-officer' => 'Branch Operations Officer',
                ],
                'treasury' => [
                    'treasury-team-lead' => 'Treasury Team Lead',
                ],
            ],
        ],
    ],

    // Explicit, non-transitive, exact-unit permission delegation.
    'delegations' => [
        'enabled' => false,
        'permission' => 'kinship.delegate',
        // Optional class implementing Contracts\DelegationPolicy.
        'policy' => null,
    ],

    // Actor-authorized administration of allowlisted scoped roles.
    'administration' => [
        'enabled' => false,
        'permission' => 'kinship.roles.manage',
        'roles' => [], // Exact role names; empty denies all.
        'policy' => null, // Optional Contracts\ScopedAdministrationPolicy.
    ],

    // Optional management vocabulary. Seeded explicitly via kinship:seed.
    // These permissions are reserved from wildcard grants and delegated authority.
    'management' => [
        'enabled' => false,
        'prefix' => 'kinship',
        'permissions' => [], // e.g. 'roles.create' => 'airvend.access.roles.create'
        'policy' => null, // Optional ManagementPolicy implementation.
    ],

    // Explicit duty checks and prospective conflict checks on managed grants.
    'segregation' => [
        'enabled' => false,
        'conflicts' => [], // e.g. ['payment.create', 'payment.approve']
        'duties' => [], // e.g. 'payment.approve' => ['distinct_from' => ['created']]
    ],

    'audit' => [
        'enabled' => false,
        // Independent delivery channels. Event-only mode requires no activity table.
        'persist' => true,
        'dispatch_events' => true,
        // immediate (legacy) or outbox (durable, requires a scheduled drain worker).
        'delivery' => 'immediate',
        // Fresh-install DB triggers reject ordinary activity UPDATE/DELETE.
        'protect_storage' => false,
        // Stable installation identity; do not rotate after audit records exist.
        'namespace' => 'kinship',
        // Explicit guard name for model activity attribution; null means system/unknown.
        'actor_guard' => null,
        // off, denied, or all; only resource middleware decisions in this increment.
        'decisions' => 'off',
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
        'units' => 'units',
        'unit_types' => 'unit_types',
        'positions' => 'positions',
        'memberships' => 'memberships',
        'unit_leadership' => 'unit_leadership',
        'role_assignments' => 'role_assignments',
        'position_role' => 'position_role',
        'permission_restrictions' => 'permission_restrictions',
        'role_inheritance' => 'role_inheritance',
        'delegations' => 'delegations',
        'activities' => 'activities',
        'activity_outbox' => 'activity_outbox',
        'authorization_revision' => 'authorization_revision',
    ],

    'columns' => [
        'role_foreign_key' => 'role_id',
        'permission_foreign_key' => 'permission_id',
        'user_foreign_key' => 'user_id',
        'group_foreign_key' => 'group_id',
    ],

    'workspace' => [
        // null auto-detects the WorkspaceSubject contract or a mapping override.
        // Set false to force single-workspace mode or true for a custom resolver.
        'enabled' => null,
        'resolver' => ModelWorkspaceResolver::class,
        'context_resolver' => ModelAuthorizationContextResolver::class,
        'subject_foreign_key' => 'workspace_id',
        'role_foreign_key' => 'workspace_id',
        'group_foreign_key' => 'workspace_id',
        'global_scope_value' => '__kinship_global__',
        'mapping' => [
            // The model comes from kinship.models.workspace. Only override
            // relationship/key names here when the host schema is non-standard.
            'relationship' => null,
            'subject_foreign_key' => null,
            'workspace_owner_key' => null,
            'role_foreign_key' => null,
            'group_foreign_key' => null,
        ],
    ],

    'group' => [
        // Scalar group lookup is optional convenience. Model instances always work.
        // Existing applications may map this to ['code'], ['slug'], etc.
        'lookup_columns' => ['name', 'label'],
    ],

    'acting_roles' => [
        'enabled' => true,
        // replace evaluates only the assumed role; merge adds it to normal grants.
        'mode' => 'replace',
        'allow_unassigned' => false,
        'session_prefix' => 'kinship.acting_role',
    ],

    'impersonation' => [
        // User impersonation is independent of acting/assumed roles and must
        // be deliberately enabled by the host application.
        'enabled' => false,
        'authorizer' => GateImpersonationAuthorizer::class,
        'ability' => 'kinship.impersonate',
        'require_reason' => true,
        'max_reason_length' => 1000,
        'require_same_user_type' => true,
        'ttl' => 1800,
        'session_key' => 'kinship.impersonation',
        // Create a new subclass for application-owned MFA/account checks;
        // existing application middleware does not need to be modified.
        'middleware' => ValidateImpersonationSession::class,
        // Configure an application token broker to opt into stateless support.
        'stateless_broker' => null,
        // May be replaced by a subclass for application-owned conditions.
        'stateless_middleware' => ValidateStatelessImpersonation::class,
        // Explicit route/group placement is the secure default. Set true only
        // when the host intentionally wants Kinship on an entire group.
        'auto_middleware' => false,
        'middleware_group' => 'web',
    ],

    'cache' => [
        // strict: primary reads; revision: DB-trigger generations; eventual: TTL-only safety.
        'consistency' => 'strict',
        // Uses Laravel's configured cache store when null. Switching the host
        // application to Redis requires no Kinship-specific integration.
        'enabled' => true,
        'store' => null,
        'prefix' => 'kinship',
        'ttl' => 3600,
    ],

    // Applications can append PermissionGrantSource implementations for
    // teams, groups, subscriptions, or another domain-owned grant source.
    'permission_sources' => [
        DatabasePermissionGrantSource::class,
    ],

    'catalog' => [
        // Catalog seeding never runs automatically. Enable it explicitly and
        // execute `php artisan kinship:seed` for the desired scope.
        'enabled' => false,
        'source' => ConfigPermissionCatalog::class,
        'separator' => '.',

        // Compatibility adapter for applications that derive permissions from
        // Eloquent model class names. Scanning occurs only during kinship:seed.
        'discovery' => [
            'enabled' => false,
            'path' => 'Models',
            'namespace' => null,
        ],

        'abilities' => [
            'index' => 'View All',
            'view' => 'Read',
            'create' => 'Create',
            'update' => 'Update',
            'delete' => 'Delete',
            'restore' => 'Restore',
            'force_delete' => 'Permanently Delete',
        ],

        'resources' => [
            'user' => ['label' => 'User'],
            'role' => ['label' => 'Role'],
            'permission' => ['label' => 'Permission'],
        ],

        'permissions' => [],

        'roles' => [
            'viewer' => [
                'label' => 'Viewer',
                'description' => 'Read-only access to catalog resources',
                'order' => 40,
                'is_system' => true,
                'permissions' => ['*.index', '*.view'],
            ],
            'contributor' => [
                'label' => 'Contributor',
                'description' => 'Read, create, and update catalog resources',
                'order' => 30,
                'is_system' => true,
                'permissions' => ['*.index', '*.view', '*.create', '*.update'],
            ],
            'manager' => [
                'label' => 'Manager',
                'description' => 'Manage catalog resources except permanent deletion',
                'order' => 20,
                'is_system' => true,
                'permissions' => ['*.index', '*.view', '*.create', '*.update', '*.delete', '*.restore'],
            ],
            'owner' => [
                'label' => 'Owner',
                'description' => 'Full access to every catalog permission',
                'order' => 10,
                'is_system' => true,
                'permissions' => ['*'],
            ],
        ],
    ],

    'middleware' => [
        'register_aliases' => true,
        'aliases' => [
            'kinship.role' => RoleMiddleware::class,
            'kinship.permission' => PermissionMiddleware::class,
            'kinship.permission.at' => ScopedPermissionMiddleware::class,
            'kinship.duty' => DutyMiddleware::class,
            'kinship.manage' => ManagementMiddleware::class,
            'kinship.impersonation.valid' => ValidateImpersonationSession::class,
        ],
        // Exact Eloquent model class => Contracts\ResourceAuthorizationResolver implementation.
        // Resolvers derive scope and history from trusted persisted data, never request input.
        'resources' => [],
        // Raw route parameter (or explicit middleware alias) => Eloquent model,
        // ['model' => Model::class, 'key' => 'id'], or Contracts\RouteResourceResolver.
        // Optional parent: ['parameter' => 'parent', 'model' => ParentModel::class,
        // 'relationship' => 'children', 'key' => 'id' (optional)].
        // Nested resolution validates the relationship even for already-bound children.
        // Optional: a model class may also be passed as the third middleware argument.
        // Empty by default: no guessed model classes or identifier columns.
        'route_resources' => [],
        'unauthorized_message' => 'This action is unauthorized.',
    ],

    // Existing applications can disable this while their original migration
    // files remain in the host application's migration directory.
    'migrations' => [
        'load' => true,
    ],
];
