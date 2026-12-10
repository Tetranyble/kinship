<?php

use Tetranyble\Kinship\Duties\DutyRules;
use Tetranyble\Kinship\Support\ControlPermissions;

require __DIR__.'/../src/Duties/DutyRules.php';
require __DIR__.'/../src/Support/ManagementPermissions.php';
require __DIR__.'/../src/Support/ControlPermissions.php';
require __DIR__.'/../src/Catalog/PermissionDefinition.php';

$GLOBALS['settings'] = [];
function config($key, $default = null)
{
    return $GLOBALS['settings'][$key] ?? $default;
}
function check(string $label, bool $result): void
{
    if (! $result) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}
function row(?string $name, ?int $unit = null, ?string $start = null, ?string $end = null): object
{
    return (object) ['name' => $name, 'unit_id' => $unit, 'starts_at' => $start, 'expires_at' => $end];
}
function rejected(DutyRules $rules, array $rows, int $now): bool
{
    try {
        $rules->assertCompatible($rows, $now);

        return false;
    } catch (RuntimeException) {
        return true;
    }
}
$rules = new DutyRules([['payment.create', 'payment.approve']], ['payment.approve' => ['distinct_from' => ['created', 'reviewed']]]);
$now = strtotime('2026-12-06T00:00:00Z');
$a = 'payment.create';
$b = 'payment.approve';
$units = [row(null, 1), row(null, 2)];
check('same unit conflicts', rejected($rules, [...$units, row($a, 1), row($b, 1)], $now));
check('different units independent', ! rejected($rules, [...$units, row($a, 1), row($b, 2)], $now));
check('workspace grant conflicts with scoped grant', rejected($rules, [...$units, row($a), row($b, 2)], $now));
check('workspace conflict without units', rejected($rules, [row($a), row($b)], $now));
check('future overlapping grants rejected', rejected($rules, [...$units, row($a, 1, null, '2026-12-20 00:00:00'), row($b, 1, '2026-12-10 00:00:00')], $now));
check('adjacent half-open windows accepted', ! rejected($rules, [...$units, row($a, 1, null, '2026-12-10 00:00:00'), row($b, 1, '2026-12-10 00:00:00')], $now));
check('expired grants ignored', ! rejected($rules, [...$units, row($a, 1, null, '2026-12-06 00:00:00'), row($b, 1)], $now));
check('multiple disjoint intervals correctly compared', rejected($rules, [...$units, row($a, 1, '2026-12-07 00:00:00', '2026-12-08 00:00:00'), row($a, 1, '2026-12-10 00:00:00', '2026-12-12 00:00:00'), row($b, 1, '2026-12-11 00:00:00', '2026-12-13 00:00:00')], $now));
check('foreign markers do not confer entitlement', ! rejected($rules, [...$units, row($a, 3), row($b, 3)], $now));
check('conflict direction symmetric', ! $rules->compatible($a, [$b => true]) && ! $rules->compatible($b, [$a => true]));
check('maker cannot approve', ! $rules->distinct($b, 5, ['created' => '5', 'reviewed' => 6]));
check('reviewer cannot approve', ! $rules->distinct($b, 6, ['created' => 5, 'reviewed' => '6']));
check('missing history fails closed', ! $rules->distinct($b, 7, ['created' => 5]));
check('different actor accepted', $rules->distinct($b, 7, ['created' => 5, 'reviewed' => 6]));
$GLOBALS['settings'] = ['kinship.organization.enabled' => true, 'kinship.delegations.enabled' => true, 'kinship.administration.enabled' => true, 'kinship.delegations.permission' => 'airvend.delegate', 'kinship.administration.permission' => 'airvend.roles.manage'];
check('configured control definitions', array_map(fn ($p) => $p->name, ControlPermissions::definitions()) === ['airvend.delegate', 'airvend.roles.manage']);
$GLOBALS['settings']['kinship.administration.permission'] = 'airvend.delegate';
try {
    ControlPermissions::reserved();
    $collision = false;
} catch (RuntimeException) {
    $collision = true;
}
check('duplicate control identities rejected', $collision);
$multi = new DutyRules([], ['payment.approve' => ['distinct_from' => ['requested', 'reviewed', 'verified']]]);
$history = ['requested' => 501, 'reviewed' => [502, 504, 506], 'verified' => [507, 508]];
check('unrelated actor allowed', $multi->distinct($b, 503, $history));
foreach ([501, 502, 504, 506, 507, 508, '506'] as $id) {
    check('participant denied '.(string) $id, ! $multi->distinct($b, $id, $history));
}
foreach ([[], null, [null], [true], [1.2], [''], ['  '], [' 503'], [[]], ['user' => 502]] as $i => $invalid) {
    check('invalid actor list denied '.$i, ! $multi->distinct($b, 503, array_replace($history, ['reviewed' => $invalid])));
}
check('duplicate actor identities harmless', $multi->distinct($b, 503, array_replace($history, ['reviewed' => [502, '502', 502]])));
echo "35 duty and configuration assertions passed\n";
