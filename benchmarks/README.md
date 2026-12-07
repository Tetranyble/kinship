# Regression harnesses and historical compiler benchmarks

The compiler comparison below describes the historical format-2 implementation. Reproduce it using the archived format-2 source, not the current format-3 compiler, whose payload includes restrictions. These timings are not a current end-to-end benchmark. For release qualification, see [production readiness](../docs/operations-and-migrations.md).

Run `php benchmarks/check-compiler.php` for dependency-free smoke checks. For the full unit tests, install Composer dependencies and run `vendor/bin/phpunit --filter AuthorizationCompilerTest`.

To compare the production compiler with the previous implementation, extract its archived source and run:

```sh
php benchmarks/compiler.php /path/to/previous/src/Cache/AuthorizationCompiler.php
```

An optional second argument supplies a JSON array of structured grant records. Without it, the script generates 48,300 rows with repeated dates. To reproduce the included `compiler-results.json` exactly in terms of input, supply `compiler_rows.json` from the earlier Kinship benchmark suite (47,512 records). The baseline compiler source used in the recorded run was verified byte-for-byte against its archive. Only use trusted PHP baseline source; the script executes it under a renamed class.

The script verifies exact payload equality at three times before alternating execution order across nine samples for each compiler. Times are measured with `hrtime`, excluding fixture creation and baseline loading. Results measure compilation, not database, Redis, network or Laravel performance. Synthetic repeated-date workloads favor memoization; workloads with mostly distinct dates may see less benefit and increased temporary memory. No PHPUnit, Pint or PHPStan results are implied by standalone checks.

`php benchmarks/check-duties.php` runs standalone temporal conflict, maker/checker and control-configuration checks. `python3 benchmarks/check-delegations.py` also verifies configurable control names against the real emitted SQL.

### HTTP resource middleware smoke checks

Run `php benchmarks/check-resource-middleware.php` to exercise the actual middleware classes with minimal framework/actor doubles. This verifies routing argument handling, fail-closed binding, scope/history forwarding and input isolation. It does not execute Laravel authentication, routing or the database-backed duty guard; use `ResourceMiddlewareTest` for that.

`php benchmarks/check-uuidable.php` verifies the supplied trait against a lightweight model double. Real Eloquent lifecycle coverage is in `PublicUuidRepositoryTest`.

## Consolidated migrations and lifecycle events

Run `python3 benchmarks/check-migration-layout.py` for source-level migration contracts, `php benchmarks/check-event-dispatch.php` for the dispatch helper with transaction doubles, and `vendor/bin/phpunit --filter 'ConsolidatedMigrationTest|AuthorizationLifecycleEventTest'` for actual Laravel integration.
