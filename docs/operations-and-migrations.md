# Operations, migrations and releases

## Production readiness assessment

**Assessment: 2026-12-07 — Kinship 3.0.0 qualified for MySQL and isolated Redis.**

The 3.0.0 release scope is limited to the tested MySQL and isolated Redis profile. This assessment is not an independent security audit or production certification. PostgreSQL and MariaDB are unqualified; production-scale concurrency/load testing and independent security review were not performed. High-value financial authorization should not depend on this package as its sole control.

### Evidence

| Verification | Observed result |
| --- | --- |
| PHP lint (PHP 8.4.24) | 302/302 PHP files passed |
| Standalone PHP/Python regression scripts | 20/20 scripts exited successfully |
| Position/delegation SQL checks | 17 assertions passed with Python SQLite |
| Earlier delegation SQL checks | 21 assertions passed with Python SQLite |
| Compiler restriction checks | 15 assertions passed with framework doubles |
| Resource middleware checks | 65 assertions passed with framework doubles |
| Factory source mapping | 16/16 |
| Non-pivot Eloquent repository mapping | 9/9; service-managed delegation repository also present |
| Schema layout | 19 base + 2 optional infrastructure creation files, one per table |
| PHPUnit inventory | 271 named test methods across 45 test classes (source count, not executed test cases) |
| PHPUnit, Pint, PHPStan, Composer validation | PASS (`composer check`, 2026-12-07) |
| Focused MySQL + isolated Redis integration | PASS (13 tests, 84 assertions; 2026-12-07) |
| PostgreSQL and MariaDB integration | NOT RUN |
| Production-scale concurrency/load testing | NOT RUN |
| Independent security review | NOT PERFORMED |
| Coverage, mutation testing, load/soak tests | NOT MEASURED |

The full `composer check` passed on 2026-12-07 with the hardening suite configured for the disposable MySQL database and isolated Redis. It passed Composer validation, formatting, PHPStan and all 272 PHPUnit tests (1,403 assertions). This does not qualify PostgreSQL or MariaDB, production-scale concurrency/load, or independent security review. The bundled SQL probes use SQLite and framework doubles for some behaviors. CI configuration exists, but no successful remote compatibility matrix is available as evidence. Composer constraints describe intended compatibility, not tested support.

### What the implementation already does well

- The grant collector keeps workspace-wide and unit-scoped authority separate; the compiled path uses the write connection and a live-subject predicate. Recursive CTEs, inherited roles and appointment grants feed a single collector. Deny hash sets and future transitions are included in snapshot format 3.
- Bound and scalar routes converge on the same persisted-resource context. Public identifier lookup does not automatically fall back to integer IDs. Parent validation is explicit. The host still owns resource-level and collection authorization.
- Management operations distinguish trusted provisioning from actor-authorized mutation, require permanent independent authority, and restrict referenced role/group definitions. Reserved control grants are not implicitly assigned by catalog wildcards or position authority.
- The schema uses internal integer identifiers and public ULIDs, and preserves independent audit identity. Factories, repositories and typed events provide a consistent integration surface.

### Remaining limitations and deployment risks

Priorities indicate release significance, not a verified exploit severity. The code findings below require targeted tests; no runtime exploit or concurrency failure has been reproduced in Laravel here.

| ID | Priority | Finding and evidence | Required action / release gate |
| --- | --- | --- | --- |
| R1 | Critical | `tests/PackageTestCase.php` forces SQLite `:memory:` and array cache. `.github/workflows/tests.yml` selects framework versions but does not run a production-engine/Redis matrix. | Run full `composer check` and framework compatibility jobs. Add actual MySQL/PostgreSQL (and any claimed MariaDB version) migration, query, locking, rollback and Redis integration tests. Publish run evidence. |
| R2 | Critical | **Source correction implemented:** legacy role/permission resolvers bypass shared caches in transactions, recheck generations, and use live-subject/primary grant queries. | Run `StrictCacheTest` and the full framework suite, including same-transaction mutation/rollback, user deletion and tenant changes. |
| R3 | Critical | **Source mitigation implemented:** strict primary reads are the default; optional transactional revision triggers address the separate SQL/Redis invalidation gap for watched tables. SQLite generated trigger SQL passed two-connection commit/rollback tests. Eventual mode retains its stale-cache window. | Qualify revision triggers on the actual engine, test Redis failures and schema/cascade coverage, benchmark global revision contention. Keep strict mode for unqualified configurations. |
| R4 | Critical | `PositionAuthority::lock()` uses the shared `ManagementLock` only when management is enabled. `ConsoleProvisioning` and legacy trusted writes do not consistently participate in that protocol. Position and role graph changes, concurrent SoD mutations and actor authority checks therefore do not share a universally enforced serialization boundary. | Establish and test a single documented locking protocol for all supported security mutations, including concurrent role edits, membership activation, delegation creation/revocation, restriction lift and hierarchy changes. Until then serialize trusted provisioning outside live management. |
| R5 | Critical for scoped applications | Resource middleware checks before controller execution; domain state may change before the protected write. A workspace-wide check does not enforce exact-unit restrictions. Role membership checks do not themselves implement permission restrictions. | Host must authorize the specific resource, constrain list/nested queries, and re-read/re-authorize mutable workflow history within the business transaction. Test role-only routes, restricted unit access, forged parents, concurrent maker/checker approvals and deleted resources. |
| R6 | High / critical for regulated audit | **Source correction implemented:** optional transactional activity outbox, recoverable worker leases, retries, same-UUID payloads and optional database append-only DML guards. | Run outbox/guard integration, crash and duplicate-delivery tests. Configure idempotent consumers, retention, monitoring and least-privilege database access. Audit coverage is not exhaustive; no exactly-once or privileged-DBA tamper guarantee. |
| R7 | Critical for existing installations | Consolidated migrations replaced historical upgrade files. No upgrade path is supplied for populated earlier schemas. A migration with a new filename may conflict with an existing table. | Fresh disposable install only until a reviewed data-preserving migration, mapping, backup/restore and rollback rehearsal is available. Validate all applicable tables, configured names, foreign keys, indexes and public ULID backfill on the real database. Never run `migrate:fresh` against retained data. |
| R8 | High | **Source extension implemented:** actor-authorized organization CRUD/list/view and workspace activity list/view/export. Existing referenced definition restrictions remain deliberately conservative. | Run organization management tests, host policy checks and concurrency tests. Do not expose raw repository mutations as administrative endpoints or claim unrestricted live definition editing. |
| R9 | High | `Uuidable` makes `uuid` fillable; validates format but permits valid replacements. Generic repository reads can be unscoped. The database schema uses host user IDs without universal foreign-key cleanup. | Allowlist public payloads, forbid client UUID/tenant changes, enforce workspace-scoped repository reads, define identity retirement and no ID reuse. Test host custom models and key/connection compatibility. |
| R10 | High | Single-query collection does not bound graph expansion or result size. Snapshot hash checks are average O(1) only after materialization; there is no current end-to-end load evidence for the new position/restriction/delegation paths. | Benchmark realistic cardinalities, recursion depth, restriction overlap, cold/warm latency, query plans, cache size, memory and write contention. Record p50/p95/p99 and query/latency budgets. |

### Additional qualification beyond 3.0.0

- **G1 — Framework and schema:** full test suite, Composer validation, Pint, PHPStan and dependency audit pass on every advertised PHP/Laravel combination; run fresh migrate, rollback/recreate and optional-feature combinations, including custom schema/table mapping. Document versions actually qualified.
- **G2 — Security and concurrency:** verify R2–R5 and R8–R9 with real concurrent connections and workers. Exercise every grant path, overlapping denies, future intervals, acting roles, delegation issuer/grantee revocation, workspace boundaries, reserved controls, SoD, soft deletes and identity lifecycle. Obtain independent security review of the intended release scope.
- **G3 — Reliability:** prove cache invalidation and failure handling for the selected consistency mode. Audit delivery/retention must meet the intended deployment requirements. Set operational alerts and emergency revocation procedures; exercise backup/restore.
- **G4 — Performance:** record production-like measurements for representative tenants and role graphs, not just synthetic compiler speed. Define and test query budgets; measure cold compilation, warm lookup and administrative mutations independently.
- **G5 — Distribution:** confirm public docs/examples against executed integration tests; clean distribution archive; install the exact release artifact in a new host app; record package checksum, release notes, support policy and known limitations. Never represent the unexecuted CI matrix as green.

The MySQL and isolated Redis release gate for 3.0.0 passed. Items above remain open for broader database support, production-scale claims, independent review, and expanded deployment qualification. No numeric coverage percentage or security certification is claimed. Use strict cache consistency unless revision mode has been separately qualified.

### Reproduce available checks

From the package root (PHP and Python 3 required for standalone harnesses):

```bash
find src database config tests benchmarks -name '*.php' -print0 | xargs -0 -n1 php -l
for f in benchmarks/check-*.php; do php "$f" || exit 1; done
for f in benchmarks/check-*.py; do python3 "$f" || exit 1; done
```

From a clean dependency-enabled checkout:

```bash
composer update --prefer-dist --no-interaction
composer check
composer audit
```

Collect the actual results, not only exit codes from standalone probes. See [releasing](operations-and-migrations.md) for the release process.

See [production hardening](operations-and-migrations.md) for updated usage, test infrastructure and residual limitations.

## Production hardening and verification

This guide covers actor-authorized organizational administration, activity durability and authorization-cache consistency. These features require qualification on the host's supported database and cache infrastructure. Keep the default strict consistency mode until real-engine tests pass. All managed mutations still require trusted host authentication and resource policies; these APIs do not expose HTTP endpoints.

### 1. Actor-authorized organization administration

Enable and seed the management catalog and organization support:

```php
'management' => ['enabled' => true, 'prefix' => 'kinship', 'permissions' => []],
'organization' => [
    'enabled' => true,
    'position_authorization' => true,
],
```

Retain all other settings in your published config. Run `php artisan kinship:seed --workspace=1` (or `--global` for single-workspace mode). If the organization catalog is enabled, optionally seed it with `--only=organization`. The management catalog must be seeded, including `roles.create`, for the shared management lock. Assign the necessary management permissions explicitly through trusted provisioning.

```php
use Tetranyble\Kinship\Administration\ManagementService;

$management = app(ManagementService::class);
$type = $management->createUnitType($actor, [
    'name' => 'Department', 'slug' => 'department',
]);
$finance = $management->createUnit($actor, $type, [
    'name' => 'Finance', 'slug' => 'finance',
]);
$officer = $management->createPosition($actor, $finance, [
    'name' => 'Finance Officer', 'slug' => 'finance-officer',
]);
$management->assignPositionRole($actor, $officer, $makerRole);
$membership = $management->createMembership($actor, $employee, $finance, $officer, [
    'status' => 'active', 'starts_at' => now(),
]);
$management->updateMembership($actor, $membership, ['status' => 'suspended']);
$management->updateMembership($actor, $membership, ['status' => 'ended', 'ends_at' => now()]);
```

`createMembership` also accepts a null position. `updateMembership` permits only status, primary flag, start/end dates and reporting membership. Appointment identity is immutable: end and recreate a membership to transfer someone. Resolve public ULIDs to authorized models before calling these APIs. The optional `reports_to_id` attribute is an internal key, not a public URL identifier.

The corresponding `updateUnitType`, `deleteUnitType`, `updateUnit`, `moveUnit`, `deleteUnit`, `updatePosition`, `deletePosition`, and `deleteMembership` methods are available. Updates to names, slugs and descriptions are separate from moving a unit. Moves are conservatively denied while descendant grants exist in the workspace. Deleting referenced resources is rejected rather than silently cascading authority changes. End memberships instead of deleting history where possible. Existing assigned role/group definition edits remain deliberately restricted; this is not an unrestricted live entitlement-graph editing service.

All mutations reuse the existing repository, model validation, management transaction/lock, policy and audit pathways. The actor must hold the configured permanent workspace management permission and, for an appointment, permanent independent authority over its effective business permissions. The recipient must be a different active user in the same workspace. Position and membership changes retain the existing prospective SoD safeguards. Raw model/repository operations remain trusted provisioning. The CLI joins the management lock when management is enabled. Not every legacy/raw mutation participates in this lock; keep trusted provisioning serialized separately until concurrency qualification is complete.

Workspace-level collection and resource reads:

```php
$page = $management->listOrganization($actor, 'memberships', perPage: 20);
$unit = $management->viewOrganization($actor, 'units', $unitUuid);
$activities = $management->listActivities($actor, perPage: 50);
$activity = $management->viewActivity($actor, $activityUuid);
$exportPage = $management->exportActivities($actor, perPage: 100);
```

Organization reads accept only `unit_types`, `units`, `positions`, `memberships`. They require `.index` or `.view`. Audit reads require distinct `activities.index`, `activities.view`, `activities.export` permissions. Optional reference filters are supported by `listActivities` and `exportActivities`. Export returns a bounded paginator, not a file. Collection methods require workspace-wide administrative authority; the host policy can deny the entire collection or individual records (a denied record rejects the page, not an implicit filtered result). Use resource-specific authorization before exposing a subject's timeline to non-administrators. Serialize allowed fields; do not expose internal keys or sensitive audit metadata automatically. The host remains responsible for public routes, input validation and per-resource business policies. Managed operations own the outer transaction; do not nest them inside a caller-owned transaction.

### 2. Durable activity delivery

```php
'audit' => [
    'enabled' => true,
    'persist' => true,
    'dispatch_events' => true,
    'delivery' => 'outbox',
    'protect_storage' => true, // installed when the activities table is created
    'namespace' => 'your-stable-installation-name',
    'actor_guard' => 'api',
    'decisions' => 'off',
],
```

Run `php artisan migrate` with these options enabled before writing activities. The optional `activity_outbox` table is created by its own migration. If migrations are published rather than auto-loaded, publish `kinship-outbox-migrations` and use the current activity creation migration for fresh installs. Enabling storage protection on an already-created table does not install its triggers; apply a reviewed maintenance change or database grants for existing tables. The existing immediate mode remains the default for backward compatibility.

`AuditLog::record()` atomically appends the activity and its outbox payload using the subject's database connection. When invoked in the same transaction as the domain mutation, all three commit or roll back together. With `persist=false`, the durable event payload is still recorded in the outbox, without requiring an activity row/table. Durable delivery requires a single shared role/subject/actor database connection. A manual call made after the host's domain transaction commits cannot retroactively make the domain mutation atomic. In durable mode, models using `LogsAuditChanges` must be saved/deleted inside an outer database transaction; the trait rejects autocommit model mutations before persistence.

```php
DB::transaction(function () use ($request, $actor) {
    $request->update(['status' => 'approved']);
    // Manual audit only if the model is not already automatically logging this change.
    $request->recordActivity('request.approved', actor: $actor);
});
```

Run a scheduled worker:

```bash
php artisan kinship:outbox:drain --limit=100 --lease=300
```

For example, in a Laravel schedule use `Schedule::command('kinship:outbox:drain --limit=100 --lease=300')->everyMinute()->withoutOverlapping();` with a working scheduler. The worker claims a due row in a short transaction, commits the lease, dispatches the typed event, and acknowledges it only if its lease token still matches. An exception schedules a retry with capped exponential backoff; an expired lease can be reclaimed after a worker crash. Delivered rows are retained for reconciliation; monitor undelivered counts, oldest pending timestamp, attempts and the command exit status. Choose a lease longer than normal listener execution, monitor clock synchronization, and avoid treating the absence of an exception as proof of completion by a queued listener.

**Delivery is at least once to the Laravel dispatcher**, not exactly once, not guaranteed listener ordering and not durable delivery of every separate domain event. Consumers must use the stable `ActivityOccurred::$uuid` as an idempotency key (for example, a unique key on a consumer's receipt table in the same transaction as its side effect). Configure a durable queue for queued listeners, including retries and failed-job monitoring. A crash after a listener succeeds but before acknowledgement can redeliver it. Pending outbox events should not be deleted; retain delivered records according to a reviewed retention policy.

`protect_storage=true` installs database triggers that reject ordinary `UPDATE` and `DELETE` (also PostgreSQL `TRUNCATE`). Do not grant the application database account DDL, trigger-management, truncate or unrestricted administrative privileges; use only SELECT/INSERT on activities where feasible. SQLite `REPLACE` and database-level DDL or privileged maintenance can circumvent ordinary DML protection. This is not cryptographic tamper evidence, protection from a privileged DBA, or a claim of regulatory compliance. Backups, immutable external retention and audited maintenance are host responsibilities.

### 3. Cache consistency modes

| Mode | Behavior | Warm authorization SQL |
| --- | --- | --- |
| `strict` (default) | Authoritative primary database grants; ignores shared and request snapshots | Full grant query |
| `revision` (opt-in) | Uses a transactionally updated database revision to address cached results | Two lightweight primary revision/identity reads on a warm hit; no grant query |
| `eventual` (explicit opt-in) | Existing Redis/cache generation tokens and TTL | Zero authorization DB queries for a valid warm snapshot, outside a transaction |

Legacy permission and role cache paths now bypass shared caching in transactions and recheck generation tokens on hits and before publishing. The compiled resolver also rechecks generations on hits. Live grant and role queries use the write PDO and validate a persisted subject; default mapped workspace checks include the live tenant column. For custom context resolvers, the live context is re-resolved and the host is responsible for its domain-specific consistency. Persist tenant moves before authorizing a new tenant context.

For production qualification start in `strict`, which no longer depends on Redis to make a decision:

```php
'cache' => ['enabled' => true, 'consistency' => 'strict', 'store' => 'redis', 'prefix' => 'kinship', 'ttl' => 3600],
'organization' => [
    'enabled' => true,
    'position_authorization' => true,
    'snapshot_cache' => false,
    'request_snapshot' => false,
],
```

To qualify the database-revision-backed shared-cache optimization, set `cache.consistency=revision`, `cache.enabled=true`, and `organization.snapshot_cache=true` for organization-aware grants. Run migrations before enabling traffic. If publishing migrations, the optional tag is `kinship-cache-migrations`. The revision table is created after the host user/workspace tables and Kinship grant tables. Use a maintenance window and an application schema account without DDL privileges after migration. The installed triggers watch built-in grant and identity tables; a write and its generation increment commit or roll back together. Redis no longer needs to receive an after-commit invalidation for this mode. A changed revision makes old cache keys unreachable, even if Redis retains old values. A missing/mismatched revision row, unsupported source/context, cache error, or an open transaction causes a live lookup. Request-stable snapshots are ignored in revision mode. Generation validation still requires a database read; it does not preserve the old zero-DB-query cache budget.

Revision mode is for the built-in grant source and default model context resolver on a single primary database, with watched tables and triggers intact. Do not use custom grant sources, host global scopes with untracked authority inputs, untracked cascade paths, MySQL `TRUNCATE`, table replacement, disabled/dropped triggers, or manual revision edits as though these were tracked changes. The workspace identity table must exist when workspace mode is enabled. MySQL foreign-key cascades do not invoke child triggers; ensure any upstream authority-changing parent writes are watched or use strict mode. PostgreSQL/SQLite/MySQL trigger implementations must be tested on your actual engine and permissions. Reinstall the revision baseline during maintenance when watched tables change, and rotate cache prefix after database restore, mode changes or relevant schema/config changes. A global revision simplifies correctness but invalidates all subjects and can create write contention; benchmark it before enabling. Protect Redis from unauthorized writes; neither cache mode is safe with a malicious cache server. Do not enable eventual mode for high-risk permissions where stale access is unacceptable: failed cache rotation, process crashes, and untracked writes can still leave stale allows until TTL. The correct default for those workloads is strict; qualify revision mode if the warm CTE cost is excessive.

Primary reads inside an existing repeatable-read transaction can still reflect its older snapshot. No cache mode makes a middleware authorization check atomic with a subsequent business write. Re-read and lock the protected workflow/resource and authorize inside the business transaction using an appropriate isolation/locking protocol. Role-only middleware does not enforce resource-specific permission restrictions.

### 4. Run the tests

```bash
composer install
composer check
vendor/bin/phpunit --filter 'StrictCacheTest|RevisionCacheTest|ActivityOutboxTest|OrganizationManagementTest'
python3 benchmarks/check-revision-cache.py
python3 benchmarks/check-activity-storage.py
php benchmarks/check-outbox-payload.php
```

The four focused integration suites default to in-memory SQLite and array cache. To verify the same paths with real infrastructure, create an **empty, disposable** database named `kinship_test_mysql` (or `kinship_test_pgsql`). The test suite runs migrations and rollback. Never point this at a retained database. Provide an account with migration/trigger privileges and the matching PDO extension. For example:

```bash
KINSHIP_TEST_ALLOW_DESTRUCTIVE=1 \
KINSHIP_TEST_DB_DRIVER=mysql \
KINSHIP_TEST_DB_DATABASE=kinship_test_mysql \
KINSHIP_TEST_DB_HOST=127.0.0.1 \
KINSHIP_TEST_DB_USERNAME=kinship_test \
KINSHIP_TEST_DB_PASSWORD='<test-password>' \
vendor/bin/phpunit --filter 'StrictCacheTest|RevisionCacheTest|ActivityOutboxTest|OrganizationManagementTest'
```

For PostgreSQL set driver `pgsql`, port `5432`, and the disposable PostgreSQL database name. For a disposable Redis test instance additionally set `KINSHIP_TEST_CACHE_STORE=redis`, `KINSHIP_TEST_REDIS_HOST`, `KINSHIP_TEST_REDIS_PORT`. Ensure the Laravel Redis client is available. Use an isolated Redis instance: test tools may flush caches. Do not run these test processes against the same disposable DB concurrently. Separate real concurrent-process stress testing, cache-server crash/failover, lock contention, and full compatibility jobs are still required for release.

The standalone revision and storage probes execute the actual generated SQLite trigger SQL. The outbox payload probe uses connection doubles. The default Laravel test suite runs against in-memory SQLite; production-engine and distributed-cache behavior still require separate qualification. No stable version has been certified or published.

#### Testbench database lifecycle

Use `Illuminate\Foundation\Testing\RefreshDatabase` for ordinary feature tests. It rolls back the test transaction and is suitable for CRUD, factories, scoped middleware and repository behavior. It is not appropriate for verifying shared-cache hits or real outer-transaction commits: Kinship bypasses shared caches inside transactions and managed administration requires ownership of the outer transaction.

The package's test-only `MigratesPackageDatabase` trait wraps Laravel `DatabaseMigrations` for these transaction-sensitive suites. It supplies explicit absolute paths for the fixture `users` migration, core schema, and enabled optional schema directories to `migrate:fresh` and `migrate:rollback`. It checks fixture creation and restricts destructive external database operations to explicitly authorized disposable `kinship_test_*` databases. This changes the test harness only, not production migration loading. Run the focused Laravel integration suites on each supported Laravel/PHPUnit combination to verify migration setup and teardown.

#### SQLite rollback with self-referencing records

The transaction-sensitive harness owns its migration lifecycle exclusively. SQLite's populated self-referencing `units` and `memberships` tables detach their internal links within a transaction during `down()` before dropping. Foreign keys remain enabled, so an out-of-order drop with dependent rows still fails and the internal links are restored. This is destructive rollback behavior only, not a change to normal authorization mutations. The standalone probe `python3 benchmarks/check-migration-rollback.py` verifies the SQL sequence; `vendor/bin/phpunit --filter ConsolidatedMigrationTest` verifies the Laravel migration lifecycle.

## Releasing Kinship

Kinship 3.0.0 is stable for the qualified MySQL and isolated Redis profile described in the [production assessment](operations-and-migrations.md). Do not claim support for unqualified database engines, production-scale performance, security certification, or a data-preserving upgrade path.

### Prepare the standalone source repository

1. Include only this package's contents. Never copy host application Git history, secrets, environment files, dependencies or generated caches.
2. Preserve package source, configuration, migrations, factories, documentation, license, changelog, CI, tests and PHPStan stubs in the source repository. Exclude dependencies, caches and the development lock file from the public distribution. Verify the Composer archive and Git export exclusions.
3. Confirm repository URL and support links in `composer.json` and the intended license. Do not add a fixed `version` field; Composer derives package versions from tags.
4. Install compatible development dependencies (`composer update --prefer-dist --no-interaction`) and run `composer check`, `composer audit` and all standalone probes. Archive logs, framework versions, dependency versions, coverage and database versions with the release evidence.
5. Run the declared PHP/Laravel compatibility CI jobs. The existing tests use SQLite and an array cache; add real-engine and Redis jobs before claiming production compatibility. Exercise concurrency using independent connections/processes, not only in-memory tests.
6. Fix or explicitly remove unsupported features from the intended public release scope, document the support policy, and have the security-sensitive code reviewed independently.

### Schema and deployment qualification

- Start with a new database: migrate with core only and with each supported optional feature combination, verify indexes/FKs, roll back and recreate. Confirm the package/host migration owner is unique.
- The current migration baseline does not upgrade populated older installations. Provide a reviewed incremental migration and rehearse backup/restore, data mapping and rollback before accepting upgrades. Never reset retained data.
- Test canonical UTC windows, cache invalidation/rollback, delegated authority, restrictions, acting-role sessions, resource tenancy, admin escalation, and audit delivery on the deployment infrastructure.
- Install in a representative host application, test the actual guards, routes, policies, factories, commands and usage examples. Keep default strict consistency until optional revision mode is qualified. Verify outbox scheduling, listener idempotency and database storage guards if enabled.
- Record performance and operational recovery evidence. Review the [release gates](operations-and-migrations.md).

### Publish

1. Complete and date the release assessment. Move entries under `Unreleased` into the appropriate semantic-version section of `CHANGELOG.md`.
2. The 3.0.0 release uses a major version because the consolidated fresh-install schema replaces historical upgrade migrations. Existing installations require a separately reviewed migration plan. Use prerelease versions for future changes whose applicable release gates remain open.
3. Verify distribution contents:

   ```bash
   composer archive --format=tar
   tar -tf tetranyble-kinship-*.tar
   ```

   Check that public README/docs, license, configuration, migrations and factories are included; dependencies, host files, caches and test-only harnesses are excluded. Test installation of the actual distribution. Confirm no secrets are present.
4. Create and push an annotated Git tag. Register/update Packagist and confirm the tag is indexed. Require that exact tag in a disposable host and rerun smoke tests.
5. Publish release notes with supported versions, breaking schema/API changes, operational limits and upgrade instructions. Do not claim security certification, regulator compliance or performance guarantees without supporting evidence.

No tagging, publishing or external release is performed by this documentation update.

Run the focused real-engine suite described in [production hardening](operations-and-migrations.md). The new infrastructure migrations are opt-in; verify them before enabling their modes.

## Legacy migration planning: guard-independent authorization

**Historical API notes, not an executable upgrade path.** The current consolidated development baseline does not ship the old upgrade migrations. Existing deployments require a separate reviewed migration and backup/restore rehearsal.

Kinship 2.x removes Laravel authentication guards from RBAC identity. Authentication still establishes the request principal, but roles and permissions are now resolved only from the subject and workspace scope.

### Before migrating

1. Audit legacy `roles.guard_name` and `permissions.guard_name` values.
2. If more than one distinct authorization guard exists, consolidate those definitions and assignments deliberately. A host migration must refuse to merge distinct legacy guard realms without an explicit mapping.
3. Audit legacy direct user permissions. They previously had no workspace scope. Explicitly map these grants to the intended workspace or the global sentinel; never guess.
4. If a legacy direct grant belongs in a tenant/workspace, write an application migration that copies or moves it to that explicit scope.

### API removals

The following authorization APIs/configuration are removed:

- `GuardResolver`
- `ApplicationGuardResolver`
- `kinship.guard`
- `Role::forGuard()`
- `Permission::forGuard()`
- `kinship:seed --guard=...`
- `guard_name` on roles and permissions

Impersonation still records the Laravel guard it actually switched because restoring a stateful authenticated identity is an authentication concern, not an RBAC boundary.

### Direct permission behavior

`permission_user` now includes the configured workspace scope column. Kinship's relation uses `withPivotValue()`, so direct Eloquent attaches automatically persist the current scope. A direct grant in workspace A does not authorize workspace B.

### Cache behavior

Kinship uses shared versioned caching only. Shared versioned caches have known transactional consistency limitations; keep caching disabled until the [release gates](operations-and-migrations.md) are satisfied. Package pivot models invalidate affected scopes for Eloquent `attach`, `detach`, and `sync` operations. Raw SQL remains outside Eloquent event guarantees and must be paired with explicit cache invalidation.


### Workspace and Group host models

Workspace configuration now has one model source of truth:

```php
'models' => [
    'workspace' => App\Models\Workspace::class,
    'group' => App\Models\Team::class,
],
```

`workspace.mapping.model` is no longer part of the integration contract. `App\Models\Workspace` must implement `Contracts\Workspace`; `IsWorkspace` is the conventional trait. A custom group model must implement `Contracts\Group`; `IsGroup` supplies the standard relationships and mutation behavior.

Applications with an existing group/team table may configure a group workspace column separately from the role workspace column:

```php
'workspace' => [
    'role_foreign_key' => 'workspace_id',
    'group_foreign_key' => 'tenant_id',
],
```

The package-owned migrations remain conventional BIGINT schemas. Existing UUID/ULID/custom tables should be owned by the host application: publish/adapt the migrations and disable package migration loading after ownership is transferred.

## 3.1.0-beta.1 unit-leadership update

The new mapping table is an additive creation migration for the supplied 3.0.0 schema; existing tables are unchanged. This prerelease does not extend the 3.0.0 production qualification to the new writes or reads. See [upgrade and verification](unit-leadership.md).
