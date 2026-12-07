<?php

namespace Tetranyble\Kinship\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/** Date values in authorization intervals are stored as UTC, second precision. */
final class UtcTimestamp
{
    public static function date(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        return ($value instanceof DateTimeInterface ? Carbon::instance($value) : Carbon::parse($value, 'UTC'))->utc();
    }

    public static function storage(mixed $value): ?string
    {
        return self::date($value)?->format('Y-m-d H:i:s');
    }
}
