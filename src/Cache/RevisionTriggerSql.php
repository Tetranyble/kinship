<?php

namespace Tetranyble\Kinship\Cache;

use RuntimeException;

/** SQL generation isolated so trigger semantics can be tested without Laravel. */
final class RevisionTriggerSql
{
    /**
     * @return list<string>
     */
    public static function names(string $physicalTable, string $revisionTable): array
    {
        $base = 'ks_rev_'.substr(hash('sha256', $revisionTable.'|'.$physicalTable), 0, 20);

        return [$base.'_i', $base.'_u', $base.'_d', $base.'_all'];
    }

    /**
     * @param  callable(string):string  $quote  Identifier quoting for trigger names.
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function create(string $driver, string $table, string $revision, array $names, callable $quote): array
    {
        $bump = "UPDATE $revision SET revision = revision + 1 WHERE id = 1";
        if ($driver === 'pgsql') {
            $fn = $quote($names[3].'_fn');
            $trigger = $quote($names[3]);

            return ["CREATE FUNCTION $fn() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN $bump; RETURN NULL; END; \$\$", "CREATE TRIGGER $trigger AFTER INSERT OR UPDATE OR DELETE OR TRUNCATE ON $table FOR EACH STATEMENT EXECUTE FUNCTION $fn()"];
        }
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('Unsupported revision trigger database.');
        }
        $sql = [];
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $i => $verb) {
            $trigger = $quote($names[$i]);
            $body = $driver === 'sqlite' ? "BEGIN $bump; END" : $bump;
            $sql[] = "CREATE TRIGGER $trigger AFTER $verb ON $table FOR EACH ROW $body";
        }

        return $sql;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function drop(string $driver, string $table, array $names, callable $quote): array
    {
        if ($driver === 'pgsql') {
            return ['DROP TRIGGER IF EXISTS '.$quote($names[3])." ON $table", 'DROP FUNCTION IF EXISTS '.$quote($names[3].'_fn').'()'];
        }

        return array_map(fn ($name) => 'DROP TRIGGER IF EXISTS '.$quote($name), array_slice($names, 0, 3));
    }
}
