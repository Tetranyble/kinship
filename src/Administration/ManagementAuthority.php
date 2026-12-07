<?php

namespace Tetranyble\Kinship\Administration;

use Illuminate\Auth\Access\AuthorizationException;

/** Pure checks shared by managed mutations and regression tests. */
final class ManagementAuthority
{
    /**
     * @param  iterable<object>  $rows
     * @return array<string, true>
     */
    public static function permanentWorkspaceGrants(iterable $rows, string $now): array
    {
        $authority = [];
        foreach ($rows as $row) {
            if (is_string($row->name) && $row->name !== '' && $row->unit_id === null && $row->expires_at === null
                && ($row->starts_at === null || $row->starts_at <= $now)) {
                $authority[$row->name] = true;
            }
        }

        return $authority;
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $reserved
     */
    public static function assertNotReserved(array $names, array $reserved): void
    {
        if (array_intersect(array_map('strtolower', $names), array_map('strtolower', $reserved)) !== []) {
            throw new AuthorizationException('Kinship: Reserved control permissions require trusted provisioning.');
        }
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, true>  $authority
     * @param  list<string>  $reserved
     */
    public static function assertGrantable(array $names, array $authority, array $reserved): void
    {
        self::assertNotReserved($names, $reserved);
        foreach ($names as $name) {
            if (! isset($authority[$name])) {
                throw new AuthorizationException('Kinship: Actor lacks permanent independent authority over the target permission.');
            }
        }
    }
}
