<?php

require __DIR__.'/../src/Cache/AuthorizationSnapshot.php';
require __DIR__.'/../src/Cache/AuthorizationCompiler.php';

use Tetranyble\Kinship\Cache\AuthorizationCompiler;

function check(bool $condition, string $description): void
{
    if (! $condition) {
        throw new LogicException($description);
    }
    echo "PASS: $description\n";
}
function grant(?string $name, ?int $unit, mixed $start = null, mixed $end = null): object
{
    return (object) ['name' => $name, 'unit_id' => $unit, 'starts_at' => $start, 'expires_at' => $end];
}

$compiler = new AuthorizationCompiler;
$start = '2026-12-06 12:00:00';
$end = '2026-12-20 12:00:00';
$now = strtotime($start.' UTC');
$expiry = strtotime($end.' UTC');
$rows = [grant(null, 1), grant(null, 2), grant('dashboard.view', null),
    grant('payment.approve', 1, $start, $end), grant('payment.approve', 1, $start, $end),
    grant('payment.view', 1, $start, $end), grant('payment.approve', 2),
    grant('audit.view', 2, $end), grant('foreign.view', 3, $start, $end)];
$before = $compiler->compile($rows, $now - 1);
check(! $before->has('payment.approve', 1) && $before->validUntil === $now, 'Future start and validity boundary');
$active = $compiler->compile($rows, $now);
check($active->has('payment.approve', 1) && $active->validUntil === $expiry, 'Inclusive start and next transition');
check(count($active->scopes[1]) === 2, 'Duplicate grants deduplicated');
check(! $active->has('payment.approve') && ! $active->has('payment.view', 2), 'No scope or workspace leakage');
check(! $active->has('dashboard.view', 3) && ! $active->has('foreign.view', 3), 'Foreign units rejected');
check(! $active->has('audit.view', 2), 'Future grants not active early');
$expired = $compiler->compile($rows, $expiry);
check(! $expired->has('payment.approve', 1) && $expired->has('payment.approve', 2), 'Exclusive expiry; independent scope retained');
check($expired->has('audit.view', 2) && $expired->validUntil === null, 'Simultaneous activation and expiration');
$invalid = false;
try {
    $compiler->compile([grant('view', null, $start), grant('approve', null, '2026-02-30 12:00:00')], $now);
} catch (RuntimeException $e) {
    $invalid = true;
}
check($invalid, 'Invalid calendar date rejected');
$mutable = new DateTime($start, new DateTimeZone('UTC'));
$generator = (function () use ($mutable) {
    yield grant('first', null, $mutable);
    $mutable->modify('+1 day');
    yield grant('second', null, $mutable);
})();
$snapshot = $compiler->compile($generator, $now);
check($snapshot->has('first') && ! $snapshot->has('second') && $snapshot->validUntil === $now + 86400, 'Mutable DateTime re-evaluated');
$offset = new DateTimeImmutable('2026-12-06 13:00:00+01:00');
$snapshot = $compiler->compile([grant('string', null, $start), grant('object', null, $offset), grant('invalid.window', null, $offset, $offset), grant('expired', null, null, $offset)], $now);
check($snapshot->names() === ['string', 'object'] && $snapshot->validUntil === null, 'UTC, offset objects and invalid windows');
