<?php

namespace Illuminate\Auth\Access {
    class AuthorizationException extends \RuntimeException {}
}

namespace {
    require __DIR__.'/../src/Administration/ManagementAuthority.php';
    use Illuminate\Auth\Access\AuthorizationException;
    use Tetranyble\Kinship\Administration\ManagementAuthority as Authority;

    $n = 0;
    $check = function (bool $ok, string $message) use (&$n): void {
        if (! $ok) {
            throw new RuntimeException($message);
        }
        $n++;
    };
    $row = fn ($name, $scope = null, $start = null, $end = null) => (object) ['name' => $name, 'unit_id' => $scope, 'starts_at' => $start, 'expires_at' => $end];
    $now = '2026-12-07 00:00:00';
    $set = Authority::permanentWorkspaceGrants([
        $row('payment.view'), $row('payment.view'), $row('payment.create', 1),
        $row('payment.approve', null, null, '2026-12-08 00:00:00'),
        $row('future', null, '2026-12-08 00:00:00'), $row('boundary', null, $now),
        $row('expired', null, null, $now), $row(null, 1), $row(''),
    ], $now);
    $check($set === ['payment.view' => true, 'boundary' => true], 'Permanent global filter or temporal boundary failed');
    $check(count(Authority::permanentWorkspaceGrants([], $now)) === 0, 'Empty authority');
    Authority::assertGrantable(['payment.view', 'payment.view'], $set, ['kinship.delegate']);
    $check(true, 'Duplicate held permissions');
    Authority::assertGrantable([], [], ['kinship.delegate']);
    $check(true, 'Empty role');
    foreach (['payment.create', 'payment.approve', 'future', 'expired', 'PAYMENT.VIEW'] as $permission) {
        try {
            Authority::assertGrantable([$permission], $set, []);
            $check(false, 'Unexpected permission');
        } catch (AuthorizationException) {
            $check(true, 'Denied');
        }
    }
    foreach (['kinship.delegate', 'KINSHIP.DELEGATE', 'airvend.roles.create'] as $permission) {
        try {
            Authority::assertGrantable([$permission], [$permission => true], ['kinship.delegate', 'airvend.roles.create']);
            $check(false, 'Reserved permission escaped');
        } catch (AuthorizationException) {
            $check(true, 'Reserved denied');
        }
    }
    try {
        Authority::assertGrantable(['payment.view', 'payment.approve'], $set, []);
        $check(false, 'Incomplete role coverage');
    } catch (AuthorizationException) {
        $check(true, 'Partial coverage denied');
    }
    echo "Management authority: $n/$n checks passed\n";
}
