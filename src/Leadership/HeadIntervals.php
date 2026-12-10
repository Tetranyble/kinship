<?php

namespace Tetranyble\Kinship\Leadership;

use RuntimeException;

/** Half-open UTC intervals, already ordered by start time. */
final class HeadIntervals
{
    /** @param iterable<object{starts_at: string, ends_at: ?string}> $intervals */
    public static function assertDisjoint(iterable $intervals): void
    {
        $seen = false;
        $end = null;
        foreach ($intervals as $interval) {
            if ($seen && ($end === null || $interval->starts_at < $end)) {
                throw new RuntimeException('Kinship unit head appointments must not overlap.');
            }
            $seen = true;
            $end = $interval->ends_at;
        }
    }
}
