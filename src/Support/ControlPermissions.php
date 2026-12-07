<?php

namespace Tetranyble\Kinship\Support;

use RuntimeException;
use Tetranyble\Kinship\Catalog\PermissionDefinition;

/** Exact control permission identities, shared by the seeder and grant resolution. */
final class ControlPermissions
{
    public static function delegation(): string
    {
        return self::name('delegations.permission', 'kinship.delegate');
    }

    public static function administration(): string
    {
        return self::name('administration.permission', 'kinship.roles.manage');
    }

    /** @return list<string> Reserved even when a feature is disabled. */
    public static function reserved(): array
    {
        $names = [self::delegation(), self::administration()];
        if (ManagementPermissions::enabled()) {
            $names = [...$names, ...array_values(ManagementPermissions::names())];
        }
        if (count(array_unique(array_map('strtolower', $names))) !== count($names)) {
            throw new RuntimeException('Kinship control permission names must be distinct.');
        }

        return $names;
    }

    /** @return list<PermissionDefinition> */
    public static function definitions(): array
    {
        self::reserved();
        $definitions = [];
        if (config('kinship.organization.enabled', false)) {
            if (config('kinship.delegations.enabled', false)) {
                $definitions[] = new PermissionDefinition(self::delegation(), 'Delegate authority', 'authorization');
            }
            if (config('kinship.administration.enabled', false)) {
                $definitions[] = new PermissionDefinition(self::administration(), 'Manage scoped roles', 'authorization');
            }
        }

        if (ManagementPermissions::enabled()) {
            $definitions = [...$definitions, ...ManagementPermissions::definitions()];
        }

        return $definitions;
    }

    private static function name(string $key, string $default): string
    {
        $name = config('kinship.'.$key, $default);
        if (! is_string($name) || $name === '' || trim($name) !== $name || strlen($name) > 191
            || str_contains($name, '*') || preg_match('/[\x00-\x20\x7f]/', $name)) {
            throw new RuntimeException('Kinship '.$key.' must be an exact, non-empty canonical permission name.');
        }

        return $name;
    }
}
