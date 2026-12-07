<?php

require __DIR__.'/../src/Audit/ResourceReference.php';
use Tetranyble\Kinship\Audit\ResourceReference as Ref;

function config($key, $default = null)
{
    return $key === 'kinship.audit.namespace' ? ($GLOBALS['namespace'] ?? $default) : $default;
}
function verify($name, $value)
{
    if (! $value) {
        throw new RuntimeException($name);
    } echo "PASS: $name\n";
}
$base = Ref::fromIdentity('bank', 'requisition', 101);
verify('stable reference', $base === Ref::fromIdentity('bank', 'requisition', 101));
verify('integer/string equivalence', $base === Ref::fromIdentity('bank', 'requisition', '101'));
verify('different model', $base !== Ref::fromIdentity('bank', 'transaction', 101));
verify('different workspace', $base !== Ref::fromIdentity('other', 'requisition', 101));
verify('UUID and ULID supported', Ref::valid(Ref::fromIdentity('bank', 'resource', 'e12c6b5e-a321-458c-b013-5508cecf4359')) && Ref::valid(Ref::fromIdentity('bank', 'resource', '01ARZ3NDEKTSV4RRFFQ69G5FAV')));
verify('no delimiter ambiguity', Ref::fromIdentity('a:b', 'c', 'd') !== Ref::fromIdentity('a', 'b:c', 'd'));
verify('format validation', Ref::valid($base) && ! Ref::valid('kr_123'));
$GLOBALS['namespace'] = 'different-installation';
verify('installation isolation', $base !== Ref::fromIdentity('bank', 'requisition', 101));
try {
    Ref::fromIdentity('bank', 'resource', null);
    throw new LogicException('expected exception');
} catch (InvalidArgumentException) {
    verify('missing key rejected', true);
}

verify('null workspace preserves legacy global hash', Ref::fromIdentity(null, 'resource', 101) === Ref::fromIdentity('__kinship_global__', 'resource', 101));
verify('global and tenant references differ', Ref::fromIdentity(null, 'resource', 101) !== Ref::fromIdentity('bank', 'resource', 101));
