<?php

namespace Tetranyble\Kinship\Cache;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RuntimeException;

final class AuthorizationCompiler
{
    /** @param iterable<object> $rows Null name is reserved for valid-unit markers. */
    public function compile(iterable $rows, int $now): AuthorizationSnapshot
    {
        $permissions = $scopes = $units = $denied = $deniedScopes = [];
        $boundary = null;
        // Only immutable, validated UTC strings are memoized, for this compilation.
        $timestamps = [];
        foreach ($rows as $row) {
            $unit = $row->unit_id;
            if ($row->name === null) {
                if ($unit !== null) {
                    $units[$unit] = true;
                }

                continue;
            }
            if (! is_string($row->name) || $row->name === '') {
                continue;
            }
            $start = is_string($row->starts_at)
                ? ($timestamps[$row->starts_at] ??= $this->timestamp($row->starts_at))
                : $this->timestamp($row->starts_at);
            $end = is_string($row->expires_at)
                ? ($timestamps[$row->expires_at] ??= $this->timestamp($row->expires_at))
                : $this->timestamp($row->expires_at);
            if (($end !== null && $end <= $now) || ($start !== null && $end !== null && $start >= $end)) {
                continue;
            }
            foreach ([$start, $end] as $transition) {
                if ($transition !== null && $transition > $now && ($boundary === null || $transition < $boundary)) {
                    $boundary = $transition;
                }
            }
            if ($start !== null && $start > $now) {
                continue;
            }
            if (($row->effect ?? 'allow') === 'deny') {
                if ($unit === null) {
                    $denied[$row->name] = true;
                } else {
                    $deniedScopes[$unit][$row->name] = true;
                }

                continue;
            }
            if ($unit === null) {
                $permissions[$row->name] = true;
            } else {
                $scopes[$unit][$row->name] = true;
            }
        }
        // Custom sources cannot grant permissions at a nonexistent or foreign unit.
        $scopes = array_intersect_key($scopes, $units);

        return new AuthorizationSnapshot(array_diff_key($permissions, $denied), $scopes, $units, $now, $boundary, $denied, array_intersect_key($deniedScopes, $units));
    }

    private function timestamp(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            throw new RuntimeException('Kinship grant dates must be UTC timestamps at second precision.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
            throw new RuntimeException('Kinship rejected an invalid grant timestamp.');
        }

        return $date->getTimestamp();
    }
}
