<?php

use Tetranyble\Kinship\Catalog\ConfigOrganizationCatalog;

$defaults = require __DIR__.'/../config/kinship.php';
$settings = $defaults['organization']['catalog'];
function config(string $key, mixed $default = null): mixed
{
    global $settings;

    return $settings[substr($key, strlen('kinship.organization.catalog.'))] ?? $default;
}
require __DIR__.'/../src/Catalog/ConfigOrganizationCatalog.php';
$catalog = new ConfigOrganizationCatalog;
$count = 0;
function check(bool $condition): void
{
    global $count;
    if (! $condition) {
        throw new RuntimeException('Catalog assertion failed.');
    }
    $count++;
}
$plan = $catalog->definitions();
check(count($plan['unit_types']) === 8);
check(count($plan['units']) === 9);
check(array_sum(array_map('count', $plan['positions'])) === 9);
check(count(array_unique(array_merge(...array_values(array_map('array_values', $plan['positions']))))) === 7);
check($plan['units']['treasury']['parent'] === 'finance');
$settings['units'] = array_reverse($settings['units'], true);
$plan = $catalog->definitions();
$seen = [];
foreach ($plan['units'] as $slug => $unit) {
    check($unit['parent'] === null || isset($seen[$unit['parent']]));
    $seen[$slug] = true;
}
foreach (['unknown-parent', 'cycle', 'unknown-type', 'unknown-position-unit', 'invalid-slug', 'invalid-name'] as $case) {
    $settings = $defaults['organization']['catalog'];
    match ($case) {
        'unknown-parent' => $settings['units']['finance']['parent'] = 'missing',
        'cycle' => $settings['units']['head-office']['parent'] = 'finance',
        'unknown-type' => $settings['units']['finance']['type'] = 'missing',
        'unknown-position-unit' => $settings['positions']['missing'] = ['officer' => 'Officer'],
        'invalid-slug' => $settings['unit_types']['Invalid Slug'] = 'Invalid',
        'invalid-name' => $settings['unit_types']['branch'] = '',
    };
    $rejected = false;
    try {
        $catalog->definitions();
    } catch (RuntimeException) {
        $rejected = true;
    }
    check($rejected);
}
echo "{$count} organization catalog assertions passed.\n";
