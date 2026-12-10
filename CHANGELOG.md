# Changelog

All notable changes to Kinship will be documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and releases use [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [3.1.0] - 2026-12-10

- Explicit unit head position designation and live membership-based substantive head resolution.
- Time-bounded acting head resolution, managed leadership operations and audit activities.
- Transactional unit locking and overlap validation for substantive head membership changes.
- Additive `unit_leadership` creation migration; no changes to existing table definitions or permission compiler.
- Standalone interval/schema regressions and development-checkout integration tests.

This release is an additive upgrade from the supplied 3.0.0 schema, not a data-preserving upgrade path for older migration histories. Leadership-specific real-engine qualification remains outstanding; do not infer it from the 3.0.0 baseline qualification.

## [3.0.0] - 2026-12-07

Stable release qualified with MySQL and isolated Redis. PostgreSQL, MariaDB,
production-scale concurrency/load testing, and independent security review are
not claimed; see [release assessment](docs/operations-and-migrations.md).

### Added

- Actor-authorized organizational CRUD and scoped administrative reads, including activities.
- Optional transactional activity outbox with leases, retries, typed payloads and optional database DML guards.
- Appointment-derived position roles, exact-unit and workspace permission restrictions, issuer-delegation window splitting, snapshot format 3, supporting factories/repository and actor-authorized administration. Includes create-only migrations and an updated position composite key; rebuild the development schema. See `docs/organization.md`.
- Trusted operator commands `kinship:admin`, `kinship:grant` and `kinship:revoke` for full-access grants, targeted role/permission/group changes, scoped roles and inheritance. Explicit workspace matching, exact names, transactions, production `--force` and optional console activities; see `docs/administration-and-delegation.md`.
- Resource middleware support for explicit model classes, scalar route-resource lookup, declarative parent-constrained resolution and reusable custom resolver helpers. Public route keys remain explicit; see `docs/resource-security.md`.
- An opt-in starter organization matrix and additive organization-only seeding with validated parent ordering. See `docs/organization.md`.
- Configurable management permissions, explicit catalog grants, reservation against wildcard seeding and delegation, and workspace-level `kinship.manage` middleware. See `docs/administration-and-delegation.md`.
- Create-only schema migrations with public ULIDs and final activity fields, typed grant/inheritance/delegation lifecycle events and connection-aware after-commit dispatch. See `docs/models-data-and-audit.md`.
- Public ULIDs for standalone entities and revocable delegations, UUID route keys, model repositories and specialized delegation access. See `docs/models-data-and-audit.md`.
- Complete factory coverage for concrete models, including workspace/relationship and temporal states, service-backed Activity factory persistence and fixture helpers. See `docs/models-data-and-audit.md`.
- Opt-in audit storage, stable resource references, model timeline traits, managed mutation logging and optional resource middleware decisions.
- `Auditable`, default Kinship workspace resolution, optional explicit actor guard, virtual `audit_ref`, manual `recordActivity()` and an Eloquent `Activity` read model.
- Independent activity persistence and after-commit `ActivityOccurred` dispatch, including event-only mode without package activity migrations.
- A resource model contract, optional trait, shared resource-context resolution and multi-actor duty histories with fail-closed validation.
- Optional scoped role administration, prospective permission conflict checks and explicit `allowsDuty` / `authorizeDuty` APIs. See `docs/administration-and-delegation.md`.
- Exact-unit, bounded permission delegation with issuer authority checks, non-transitive grants, host issuance policy and temporal intersection. Adds the `delegations` table. See `docs/administration-and-delegation.md`.
- Organizational units, positions and memberships with workspace-bound foreign keys, hierarchy validation, appointment history and context-aware membership queries. Memberships do not grant permissions.
- Scoped role assignment and inheritance tables/APIs with workspace-bound keys, exact/descendant scope checks, validity windows and revocation.

### Changed

- Strict authoritative primary reads are the default; optional revision-based caching, transaction bypass and generation rechecks are available.
- Memoize validated UTC grant timestamps once per authorization compilation without changing scope isolation, temporal semantics, recursive SQL collection or snapshot format.
- Organization-enabled permission collection uses a single recursive CTE/UNION statement across compatible workspace and scoped grants, with optional compiled snapshots and expiry-aware invalidation.
- Generation keys no longer fall back to a reusable zero token after eviction. Scoped assignment, unit and identity lifecycle changes rotate generations, including after-commit invalidation.
- Rename `audit_logs` to configurable `activities`; use the event ULID as `uuid` and the model-derived `reference` for resource identity. Historical hash-only actor records cannot recover original actor keys.
- Consolidated migrations replace historical upgrade files. Existing populated installations require a separate reviewed migration plan.
- Format and lint the standalone Python probes, share the delegation fixture without dynamic execution, and add a safe release-test environment template.

### Fixed

- Transaction-sensitive tests now own explicit migration and rollback paths, preventing partial Testbench rollbacks.
- SQLite rollback of populated self-referencing units and memberships detaches internal links transactionally without disabling foreign keys; add rollback integration and standalone probe coverage.
- Address PHPStan diagnostics in console calls, models, builders, closures and repository callbacks. The configured analysis level remains unchanged.
- Permission-to-role changes invalidate affected scopes; custom pivot models invalidate caches for Eloquent `attach`, `detach` and `sync` operations.

### Documentation

- Update the README, usage guide and documentation index; document release gates, cache consistency risks and migration limitations. No runtime authorization behavior changed.

## [2.0.1] - 2026-10-03

### Added

- Package-owned factories for the default Role, Permission and Group models, including workspace and system states.

## [2.0.0] - 2026-10-01

### Added

- Tenant-scoped IAM groups. Users may belong to multiple groups and inherit group roles and direct group permissions inside the active workspace.
- Cached effective-role resolution, group membership/grant audit events and tenant-isolation checks for group-role assignments.
- The `Group` contract and optional `IsGroup` trait for host-owned group models.
- Configurable group workspace keys and scalar lookup columns for existing schemas.
- Regression coverage for schema contracts, workspace behavior, tenant isolation, cache invalidation and warm-cache zero-query authorization.

### Changed

- Workspace integration now uses the host-owned `kinship.models.workspace` model as its single source of truth.
- Group integration is contract-driven; `kinship.models.group` accepts Eloquent models implementing the `Group` contract.
- Workspace role and group storage columns can be configured independently.
- Group scalar lookup is configurable through `kinship.group.lookup_columns`.
- Authorization no longer depends on Laravel guard names or `web`/`api` authentication strategy.
- Direct user permissions are workspace-scoped on the `permission_user` pivot.
- Middleware trusts only the request principal established by host authentication middleware.
- Ambiguous string role, permission and group references fail instead of matching multiple records.
- Subject role/permission changes rotate only the affected subject/workspace generation; group changes rotate the workspace generation.

### Fixed

- Permission-to-role mutations invalidate all affected authorization scopes.
- Custom pivot models invalidate caches for Eloquent `attach`, `detach` and `sync` mutations.
- An upgrade migration refuses to remove legacy guard scoping while duplicate definitions remain.
- Host-owned group models no longer need SoftDeletes for hard-delete support.

### Breaking

- Remove `GuardResolver`, `ApplicationGuardResolver`, `guard_name` authorization columns, `Role::forGuard()`, `Permission::forGuard()`, `kinship.guard` and the catalog `--guard` option.
- Existing legacy direct permission grants migrate to the global sentinel scope; applications must explicitly map tenant-specific grants.

## [1.1.0] - 2026-08-21

### Added

- Laravel 13 compatibility with Testbench 11 and PHPUnit 12 coverage.

## [1.0.0] - 2026-08-21

### Added

- Guard-aware roles and permissions for Laravel 9 through 12.
- Workspace-scoped authorization with contract, trait, configured-model and resolver-based integration paths.
- Direct, role-derived and application-defined permission grant sources.
- Laravel cache-backed permission resolution with scoped version invalidation.
- `actAs*` and `assumeRole*` APIs with safe replacement and opt-in merge modes.
- Opt-in user impersonation with Gate authorization, required reasons, expiry, audit events, route middleware, isolated session handling and stateless grants.
- Permission catalog seeding, custom definitions, legacy model scanning and configurable starter roles.
- Artisan installation/seeding commands, Testbench coverage, static analysis, formatting checks and a PHP compatibility matrix.
