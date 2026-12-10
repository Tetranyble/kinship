<?php

namespace Tetranyble\Kinship\Support;

use RuntimeException;
use Tetranyble\Kinship\Catalog\PermissionDefinition;

/** Stable action keys, configurable canonical permission names. */
final class ManagementPermissions
{
    private const ACTIONS = [
        'permissions' => ['index', 'view', 'create', 'update', 'delete', 'restore', 'force_delete'],
        'roles' => ['index', 'view', 'create', 'update', 'delete', 'restore', 'force_delete', 'grant_permission', 'revoke_permission', 'inherit', 'remove_inheritance'],
        'groups' => ['index', 'view', 'create', 'update', 'delete', 'restore', 'force_delete', 'add_member', 'remove_member', 'assign_role', 'revoke_role', 'grant_permission', 'revoke_permission'],
        'users' => ['view_access', 'assign_role', 'revoke_role', 'grant_permission', 'revoke_permission'],
        'unit_types' => ['index', 'view', 'create', 'update', 'delete'],
        'units' => ['index', 'view', 'create', 'update', 'delete', 'move', 'set_head_position', 'appoint_acting_head', 'clear_acting_head'],
        'positions' => ['index', 'view', 'create', 'update', 'delete', 'assign_role', 'revoke_role'],
        'permission_restrictions' => ['index', 'view', 'create', 'lift'],
        'memberships' => ['index', 'view', 'create', 'update', 'delete'],
        'role_assignments' => ['index', 'view', 'assign', 'revoke'],
        'delegations' => ['index', 'view', 'create', 'revoke'],
        'activities' => ['index', 'view', 'export'],
        'impersonation' => ['start'],
    ];

    public static function enabled(): bool
    {
        return (bool) config('kinship.management.enabled', false);
    }

    /** @return array<string, string> action key => canonical name */
    public static function names(): array
    {
        $prefix = config('kinship.management.prefix', 'kinship');
        $overrides = config('kinship.management.permissions', []);
        if (! is_string($prefix) || $prefix === '' || str_contains($prefix, '*') || preg_match('/[\x00-\x20\x7f]/', $prefix) || ! is_array($overrides)) {
            throw new RuntimeException('Invalid Kinship management permission configuration.');
        }
        $names = [];
        foreach (self::ACTIONS as $resource => $actions) {
            foreach ($actions as $action) {
                $key = $resource.'.'.$action;
                $name = array_key_exists($key, $overrides) ? $overrides[$key] : $prefix.'.'.$key;
                if (! is_string($name) || $name === '' || strlen($name) > 191 || str_contains($name, '*') || preg_match('/[\x00-\x20\x7f]/', $name)) {
                    throw new RuntimeException("Invalid Kinship management permission name for [$key].");
                }
                $names[$key] = $name;
            }
        }
        if (array_diff_key($overrides, $names) !== []) {
            throw new RuntimeException('Unknown Kinship management permission override.');
        }
        if (count(array_unique(array_map('strtolower', $names))) !== count($names)) {
            throw new RuntimeException('Kinship management permission names must be distinct.');
        }

        return $names;
    }

    public static function name(string $action): string
    {
        return self::names()[$action] ?? throw new RuntimeException("Unknown Kinship management action [$action].");
    }

    /** @return list<PermissionDefinition> */
    public static function definitions(): array
    {
        $definitions = [];
        foreach (self::names() as $key => $name) {
            [$resource, $action] = explode('.', $key, 2);
            $definitions[] = new PermissionDefinition($name, ucfirst(str_replace('_', ' ', $action)).' '.str_replace('_', ' ', $resource), 'kinship.'.$resource);
        }

        return $definitions;
    }
}
