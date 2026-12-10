<?php

use Tetranyble\Kinship\Leadership\HeadIntervals;

require __DIR__.'/../src/Leadership/HeadIntervals.php';

function interval(string $start, ?string $end): object
{
    return (object) ['starts_at' => $start, 'ends_at' => $end];
}

function checkIntervals(string $name, array $intervals, bool $expected): void
{
    try {
        HeadIntervals::assertDisjoint($intervals);
        $actual = true;
    } catch (RuntimeException) {
        $actual = false;
    }
    if ($actual !== $expected) {
        throw new RuntimeException($name);
    }
    echo "PASS: $name\n";
}

checkIntervals('vacant', [], true);
checkIntervals('single indefinite appointment', [interval('2026-12-10', null)], true);
checkIntervals('adjacent succession', [interval('2026-12-10', '2026-12-11'), interval('2026-12-11', null)], true);
checkIntervals('future gap', [interval('2026-12-10', '2026-12-11'), interval('2026-12-12', null)], true);
checkIntervals('overlapping successor', [interval('2026-12-10', '2026-12-12'), interval('2026-12-11', null)], false);
checkIntervals('indefinite incumbent blocks future successor', [interval('2026-12-10', null), interval('2026-12-11', null)], false);
checkIntervals('identical start is not joint leadership', [interval('2026-12-10', '2026-12-11'), interval('2026-12-10', '2026-12-12')], false);
checkIntervals('overlap in second transition', [interval('2026-12-10', '2026-12-11'), interval('2026-12-11', '2026-12-13'), interval('2026-12-12', null)], false);
