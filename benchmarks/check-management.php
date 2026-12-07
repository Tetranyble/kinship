<?php

use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\ManagementPermissions;

require __DIR__.'/../src/Catalog/PermissionDefinition.php';
require __DIR__.'/../src/Support/ManagementPermissions.php';
require __DIR__.'/../src/Support/ControlPermissions.php';
$GLOBALS['settings'] = [];
function config($key, $default = null)
{
    return $GLOBALS['settings'][$key] ?? $default;
}
function check($label, $result)
{
    if (! $result) {
        throw new RuntimeException($label);
    } echo "PASS: $label\n";
}
function rejects(callable $fn): bool
{
    try {
        $fn();

        return false;
    } catch (RuntimeException) {
        return true;
    }
}
check('opt-in default', ! ManagementPermissions::enabled() && count(ControlPermissions::reserved()) === 2);
$GLOBALS['settings']['kinship.management.enabled'] = true;
$names = ManagementPermissions::names();
check('unique canonical names', count($names) === count(array_unique($names)));
check('all enabled names seeded', count(ControlPermissions::definitions()) === count($names));
check('all enabled names reserved', count(ControlPermissions::reserved()) === count($names) + 2);
check('activity read/export only', ! isset($names['activities.delete']) && ! isset($names['activities.update']) && isset($names['activities.export']));
$GLOBALS['settings']['kinship.management.prefix'] = 'airvend';
check('custom prefix', ManagementPermissions::name('roles.create') === 'airvend.roles.create');
$GLOBALS['settings']['kinship.management.permissions'] = ['roles.create' => 'access.roles.new'];
check('exact override', ManagementPermissions::name('roles.create') === 'access.roles.new');
check('unknown action fails', rejects(fn () => ManagementPermissions::name('roles.unknown')));
$GLOBALS['settings']['kinship.management.permissions'] = ['roles.unknown' => 'x'];
check('unknown override fails', rejects(fn () => ManagementPermissions::names()));
$GLOBALS['settings']['kinship.management.permissions'] = ['roles.create' => 'airvend.roles.*'];
check('wildcard name fails', rejects(fn () => ManagementPermissions::names()));
$GLOBALS['settings']['kinship.management.permissions'] = ['roles.create' => 'AIRVEND.ROLES.VIEW'];
check('case-insensitive collision fails', rejects(fn () => ManagementPermissions::names()));
$GLOBALS['settings']['kinship.management.permissions'] = ['roles.create' => 'kinship.delegate'];
check('control collision fails', rejects(fn () => ControlPermissions::reserved()));
$GLOBALS['settings']['kinship.management.permissions'] = [];
check('original control names retained', in_array('kinship.delegate', ControlPermissions::reserved(), true));
echo count($names)." management permissions; 13 checks passed\n";
