# Kinship

Workspace-aware roles, permissions and organizational access for Laravel. Kinship owns authorization models and APIs; the host application owns authentication, users, workspaces and domain-specific resource policies.

**Release status: stable 3.1.0.** This release adds unit leadership to the 3.0.0 baseline. The supplied 3.0.0 baseline documents MySQL and isolated Redis qualification; the new leadership paths still require their own real-engine runtime qualification. PostgreSQL, MariaDB, production-scale concurrency/load testing, and independent security review are not claimed. The schema is a fresh-install baseline, not an automatic upgrade for existing installations. Review the [migration and operations guide](docs/operations-and-migrations.md) before deployment. Do not run `migrate:fresh` against data you need.

## Features

- Workspace-aware RBAC with access groups and optional role inheritance.
- Organizational units, positions and memberships, with opt-in position-derived roles and permission restrictions.
- Substantive and time-bounded acting unit leadership, independent of permission grants. See [unit leadership](docs/unit-leadership.md).
- Optional temporary delegation, scoped administration and segregation-of-duties checks.
- Resource-aware middleware, impersonation, activity tracking and durable event delivery.
- Factories, repositories, lifecycle events and configurable permission catalogs.

## Install

```bash
composer require tetranyble/kinship
php artisan vendor:publish --tag=kinship-config
php artisan config:clear
php artisan migrate
```

Enable optional features in the published `config/kinship.php` before migrating. Existing databases require a separately reviewed, data-preserving migration plan.

## Quick start

Add the concern to the application's authenticatable user model:

```php
use Tetranyble\Kinship\Concerns\HasRolesAndPermissions;

class User extends Authenticatable
{
    use HasRolesAndPermissions;
}
```

Seed the configured catalog, then use the model API:

```php
$user->assignRoles('manager');
$user->hasPermission('invoice.approve');
```

Authentication and route policies remain the host application's responsibility. Protect routes with Laravel authentication before Kinship authorization middleware.

## Documentation

Start with [installation and practical usage](docs/getting-started.md), then browse the [documentation index](docs/README.md). The detailed guides cover [configuration and workspaces](docs/configuration-and-workspaces.md), [authorization and caching](docs/authorization-and-caching.md), [organization and scoped authority](docs/organization.md), [administration and delegation](docs/administration-and-delegation.md), [resource security](docs/resource-security.md), [models, data and audit](docs/models-data-and-audit.md), and [operations and migrations](docs/operations-and-migrations.md).

## Checks

```bash
composer check
```

See the [operations guide](docs/operations-and-migrations.md) for database-specific qualification and release requirements.

## License

MIT
