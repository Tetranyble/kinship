<?php

require __DIR__.'/../src/Cache/AuthorizationSnapshot.php';
require __DIR__.'/../src/Cache/AuthorizationCompiler.php';

use Tetranyble\Kinship\Cache\AuthorizationCompiler;
use Tetranyble\Kinship\Cache\AuthorizationSnapshot;

function row(?string $name, ?int $unit, string $effect = 'allow', ?string $start = null, ?string $end = null): object
{
    return (object) ['name' => $name, 'unit_id' => $unit, 'starts_at' => $start, 'expires_at' => $end, 'effect' => $effect];
}
$count = 0;
function check(bool $ok, string $name): void
{
    global $count;
    if (! $ok) {
        throw new LogicException($name);
    } $count++;
    echo "PASS: $name\n";
}
$c = new AuthorizationCompiler;
$start = '2026-12-07 10:00:00';
$end = '2026-12-08 10:00:00';
$time = strtotime($start.' UTC');
$expiry = strtotime($end.' UTC');
$rows = [row(null, 1), row(null, 2), row('payment.create', 1), row('payment.create', 1), row('payment.create', null), row('payment.view', 1), row('payment.create', 1, 'deny', $start, $end)];
$before = $c->compile($rows, $time - 1);
check($before->has('payment.create', 1) && $before->validUntil === $time, 'future denial sets cache transition');
$during = $c->compile($rows, $time);
check(! $during->has('payment.create', 1), 'deny overrides duplicate scoped and workspace grants');
check($during->has('payment.create', 2) && $during->has('payment.create'), 'exact unit denial does not affect other units or workspace checks');
check($during->has('payment.view', 1), 'unrelated permission preserved');
check(! in_array('payment.create', $during->names(1), true), 'listing respects scoped denial');
check($during->validUntil === $expiry, 'denial expiry is cache boundary');
$restored = AuthorizationSnapshot::restore($during->payload());
check($restored !== null && ! $restored->has('payment.create', 1) && $restored->has('payment.create', 2), 'cache serialization preserves scoped denials');
check($c->compile($rows, $expiry)->has('payment.create', 1), 'expiry automatically restores existing authority');
$global = $c->compile([...$rows, row('payment.create', null, 'deny', $start)], $time);
check(! $global->has('payment.create') && ! $global->has('payment.create', 1) && ! $global->has('payment.create', 2), 'workspace denial overrides all scopes');
check(! isset($global->permissions['payment.create']), 'workspace hash-set excludes denied names');
check($global->names(1) === ['payment.view'], 'workspace denial applied to scope listings');
check(! $c->compile([row(null, 1), row('payment.create', 1, 'deny', $start)], $time)->has('payment.create', 1), 'deny without grant never grants');
check($c->compile([...$rows, row('payment.view', 3, 'deny', $start)], $time)->has('payment.view', 1), 'foreign denial does not affect valid unit');
check(AuthorizationSnapshot::restore(array_replace($during->payload(), ['format' => 2])) === null, 'old snapshot format invalidated');
check(AuthorizationSnapshot::restore(array_replace($during->payload(), ['denied_scopes' => [99 => ['payment.create' => true]]])) === null, 'invalid denial scope payload rejected');
echo "$count restriction assertions passed\n";
