# Unit leadership

Unit leadership is an organizational designation, not another permission source. Enable `kinship.organization.enabled` and run the new `unit_leadership` creation migration. Position authorization is independent and may remain disabled. No group leadership changes are included in this update.

## Upgrade from the uploaded 3.0.0 schema

This change adds a single table and does not alter existing tables or migrate existing positions by name. Review the migration and take a backup, then run `php artisan migrate` using the same migration registration strategy as your installation (publish the new organization migration if you manage published migrations). Do not use `migrate:fresh` on retained data. If you enabled managed administration, reseed the permission catalog (`php artisan kinship:seed --global` or `--workspace=...`) and explicitly authorize the new actions. The `kinship.tables.unit_leadership` config key defaults to `unit_leadership` even if omitted from an older published config.

## Designate a substantive head

Use the managed service for operations initiated by authenticated administrators:

```php
use Tetranyble\Kinship\Administration\ManagementService;

$management = app(ManagementService::class);
$management->setHeadPosition(actor: $administrator, unit: $finance, position: $headOfFinance);

$appointment = $management->createMembership(
    actor: $administrator,
    subject: $sarah,
    unit: $finance,
    position: $headOfFinance,
    attributes: ['status' => 'active', 'starts_at' => now()],
);
```

The unit and position must already exist, share a workspace and the position must belong to that exact unit. The occupant of its effective membership becomes the substantive head. The designation can precede an appointment; a vacant unit returns `null`. Only one current or future overlapping active appointment is allowed; adjacent intervals are valid, expired records are retained and do not block succession. Suspended appointments do not confer leadership, and reactivation must pass the overlap check. Membership identity remains immutable. End the incumbent's membership and create the successor with a non-overlapping start. No automatic reporting-line update is performed.

```php
$finance->headPosition();     // Position|null (also $finance->headPosition)
$finance->headMembership();   // Membership|null
$finance->head();             // configured user model|null
$finance->hasHead();          // bool
$sarah->isHeadOf($finance);    // substantive head, exact unit
$sarah->headedUnits();        // Collection of substantive units in her workspace
$sarah->isUnitHead();         // bool
```

Add `HasMemberships` to the configured host user model for the user-side methods. Reads use the primary database and revalidate membership and user workspace. Ambiguous substantive appointments fail closed (return null); do not treat null as an authorization grant. `headedUnits()` is intended for individual employee views, not bulk org chart queries. These read helpers are trusted application APIs; authorize access to the unit and returned employee data at the HTTP edge.

For trusted provisioning only:

```php
$finance->setHeadPosition($headOfFinance);
$finance->setHeadPosition(null); // clear the designation, not the position or membership
```

Managed clearance uses `setHeadPosition(..., position: null)`; it does not clear an acting appointment.

## Acting head

An acting head must have exactly one matching active-status membership in the unit covering the entire requested time interval. Multiple matching memberships are rejected rather than selecting one implicitly. The appointment uses UTC seconds, inclusive start and exclusive end, with a mandatory future expiry. Only one pending/current acting appointment per unit is stored; clear it explicitly before replacing it. An expired window may be replaced. A suspended or ended acting membership ceases to resolve; if reactivated within the original window, the acting designation can resolve again. Acting leadership does not require the substantive head to be absent.

```php
$management->appointActingHead(
    actor: $administrator,
    unit: $finance,
    subject: $peter,
    startsAt: now(),
    expiresAt: now()->addDays(14),
);

$finance->actingHeadMembership(); // Membership|null
$finance->actingHead();           // acting user|null
$finance->effectiveHead();        // acting user, otherwise substantive user, otherwise null

$management->clearActingHead(actor: $administrator, unit: $finance);
```

Trusted counterparts: `$finance->appointActingHead($peter, now(), now()->addDays(14))` and `$finance->clearActingHead()`. No cron task is required for expiry. `head()` always means substantive head. Parent heads do not automatically head descendant units. Joint heads, deputies and multiple queued acting windows are not included. The single current designation row is not a temporal history table; enable audit persistence for change history.

## Security and administration

The new configurable management actions are `units.set_head_position`, `units.appoint_acting_head`, `units.clear_acting_head` (default canonical prefix `kinship.`). The managed service uses its existing independent workspace authority, transaction/management lock, host policy, and self-management restrictions. It checks affected substantive occupants before designation. Model helpers are trusted provisioning and must not be exposed directly to request-controlled mutation routes. The mapping and membership writes serialize on the unit row; database foreign keys enforce unit/position/workspace links and same-workspace acting membership. The service checks the acting member's exact unit (the existing membership foreign key is workspace/id). Raw SQL and bulk/event-bypassing updates are unsupported for leadership writes and can violate overlap rules; application read resolution fails closed for ambiguous heads and ignores foreign acting memberships. Clear references before deleting the designated position or acting membership, even after acting expiry. An empty mapping cascades when its unit is deleted.

Leadership does not modify the authorization compiler, role assignments, restrictions or delegation. If the substantive head has position roles, they work as before. Acting authority must be granted separately through existing scoped roles or delegation, and may still be restricted. Never approve a financial resource merely because the actor is `effectiveHead()`; require scoped permission and any duty checks. Revalidate workflow state inside the business transaction.

When auditing is enabled, designation/acting changes record a unit activity (actor attributed via managed methods). Head-related membership lifecycle changes also record a unit activity; the existing managed membership operation separately records the administrator actor. Natural expiry is a read-time transition, not a persisted activity. Audit/outbox settings and existing limitations apply.

## Verification

The supplied public archive excluded its original development test harness. Overlay `tests/Feature/UnitLeadershipTest.php` and the changed source on the full checkout (which has `WorkspacePackageTestCase`, `MigratesPackageDatabase` and fixture models). Run `vendor/bin/phpunit --filter UnitLeadershipTest`, then `composer check` in that checkout. Standalone checks are `php benchmarks/check-unit-head-intervals.php` and `python3 benchmarks/check-unit-leadership-schema.py`. The SQLite check is a relational equivalent of the migration, not an execution of Laravel's schema builder. Runtime tests and production qualification of this new feature remain required.
