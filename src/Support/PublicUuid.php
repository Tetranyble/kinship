<?php

namespace Tetranyble\Kinship\Support;

use InvalidArgumentException;

final class PublicUuid
{
    public static function valid(mixed $uuid): bool
    {
        return is_string($uuid)
            && preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $uuid) === 1;
    }

    public static function validate(mixed $uuid): void
    {
        if (! self::valid($uuid)) {
            throw new InvalidArgumentException('The uuid must be a canonical uppercase ULID.');
        }
    }
}
