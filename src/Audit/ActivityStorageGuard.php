<?php

namespace Tetranyble\Kinship\Audit;

use Illuminate\Database\Connection;
use RuntimeException;

/** Optional database-level protection against ordinary UPDATE/DELETE. Privileged DDL remains trusted. */
final class ActivityStorageGuard
{
    /**
     * @return list<string>
     */
    public static function statements(string $driver, string $table, string $name, callable $quote): array
    {
        $message = 'Kinship activities are append-only';
        if ($driver === 'pgsql') {
            $fn = $quote($name.'_fn');

            return ["CREATE FUNCTION $fn() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION '$message'; END; \$\$", 'CREATE TRIGGER '.$quote($name)." BEFORE UPDATE OR DELETE OR TRUNCATE ON $table FOR EACH STATEMENT EXECUTE FUNCTION $fn()"];
        }
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Unsupported activity storage guard database.');
        }
        $body = $driver === 'sqlite' ? "BEGIN SELECT RAISE(ABORT, '$message'); END" : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'";

        return ['CREATE TRIGGER '.$quote($name.'_u')." BEFORE UPDATE ON $table FOR EACH ROW $body", 'CREATE TRIGGER '.$quote($name.'_d')." BEFORE DELETE ON $table FOR EACH ROW $body"];
    }

    public static function install(Connection $db, string $table): void
    {
        $grammar = $db->getQueryGrammar();
        $name = self::name($db, $table);
        foreach (self::statements($db->getDriverName(), $grammar->wrapTable($table), $name, fn ($value) => $grammar->wrap($value)) as $sql) {
            $db->unprepared($sql);
        }
    }

    public static function remove(Connection $db, string $table): void
    {
        // Dropping a table drops its triggers; PostgreSQL functions require explicit cleanup.
        if ($db->getDriverName() === 'pgsql' && $db->getSchemaBuilder()->hasTable($table)) {
            $grammar = $db->getQueryGrammar();
            $name = self::name($db, $table);
            $db->unprepared('DROP TRIGGER IF EXISTS '.$grammar->wrap($name).' ON '.$grammar->wrapTable($table));
            $db->unprepared('DROP FUNCTION IF EXISTS '.$grammar->wrap($name.'_fn').'()');
        }
    }

    private static function name(Connection $db, string $table): string
    {
        return 'ks_activity_guard_'.substr(hash('sha256', $db->getTablePrefix().$table), 0, 20);
    }
}
