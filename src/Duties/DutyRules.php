<?php

namespace Tetranyble\Kinship\Duties;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RuntimeException;

/** Pure segregation rules. No I/O, session state or application workflow assumptions. */
final class DutyRules
{
    /** @var list<array{string, string}> */
    private array $pairs = [];

    /** @var array<string, list<string>> */
    private array $history = [];

    /**
     * @param  array<array-key, mixed>  $conflicts
     * @param  array<array-key, mixed>  $duties
     */
    public function __construct(array $conflicts, array $duties)
    {
        foreach ($conflicts as $pair) {
            if (! is_array($pair) || ! array_is_list($pair) || count($pair) !== 2
                || ! self::validName($pair[0]) || ! self::validName($pair[1]) || $pair[0] === $pair[1]) {
                throw new RuntimeException('Kinship segregation.conflicts requires pairs of distinct canonical permission names.');
            }
            $this->pairs[] = $pair;
        }
        foreach ($duties as $permission => $rule) {
            if (! self::validName($permission) || ! is_array($rule) || array_diff(array_keys($rule), ['distinct_from']) !== []
                || ! is_array($rule['distinct_from'] ?? null) || ! array_is_list($rule['distinct_from'])) {
                throw new RuntimeException('Kinship segregation.duties requires permission keys and distinct_from lists.');
            }
            foreach ($rule['distinct_from'] as $key) {
                if (! self::validName($key)) {
                    throw new RuntimeException('Kinship duty history keys must be non-empty exact identifiers.');
                }
            }
            $this->history[$permission] = $rule['distinct_from'];
        }
    }

    public static function configured(): self
    {
        $conflicts = config('kinship.segregation.conflicts', []);
        $duties = config('kinship.segregation.duties', []);
        if (! is_array($conflicts) || ! is_array($duties)) {
            throw new RuntimeException('Kinship segregation rules must be arrays.');
        }

        return new self($conflicts, $duties);
    }

    public function hasConflicts(): bool
    {
        return $this->pairs !== [];
    }

    /** @param array<string, true> $permissions */
    public function compatible(string $permission, array $permissions): bool
    {
        foreach ($this->pairs as [$a, $b]) {
            if (($permission === $a && isset($permissions[$b])) || ($permission === $b && isset($permissions[$a]))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, int|string|list<int|string>|null> $performedBy Trusted resource history, not request input. */
    public function distinct(string $permission, int|string $actor, array $performedBy): bool
    {
        foreach ($this->history[$permission] ?? [] as $key) {
            $previous = $performedBy[$key] ?? null;
            $actors = is_array($previous) ? $previous : [$previous];
            // A required duty must have at least one well-formed actor identity.
            if ($actors === [] || ! array_is_list($actors)) {
                return false;
            }
            foreach ($actors as $id) {
                if ((! is_int($id) && ! is_string($id)) || trim((string) $id) === ''
                    || trim((string) $id) !== (string) $id || (string) $id === (string) $actor) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Reject any overlapping current/future incompatible grants at the same effective unit.
     * Workspace grants cover every unit; half-open intervals permit sequential duties.
     *
     * @param  iterable<object>  $rows  Standardized grant rows and unit markers.
     */
    public function assertCompatible(iterable $rows, int $now): void
    {
        if (! $this->hasConflicts()) {
            return;
        }
        $relevant = [];
        foreach ($this->pairs as [$a, $b]) {
            $relevant[$a] = $relevant[$b] = true;
        }
        $global = $scopes = $units = $timestamps = [];
        foreach ($rows as $row) {
            $unit = $row->unit_id;
            if ($row->name === null) {
                if ($unit !== null) {
                    $units[$unit] = true;
                }

                continue;
            }
            if (! isset($relevant[$row->name])) {
                continue;
            }
            $start = max($now, $this->timestamp($row->starts_at, $timestamps) ?? PHP_INT_MIN);
            $end = $this->timestamp($row->expires_at, $timestamps) ?? PHP_INT_MAX;
            if ($start >= $end) {
                continue;
            }
            if ($unit === null) {
                $global[$row->name][] = [$start, $end];
            } else {
                $scopes[$unit][$row->name][] = [$start, $end];
            }
        }
        foreach ($this->pairs as [$a, $b]) {
            $ga = $this->merge($global[$a] ?? []);
            $gb = $this->merge($global[$b] ?? []);
            if ($this->overlaps($ga, $gb)) {
                throw new RuntimeException("Kinship conflicting duties [$a] and [$b] overlap at workspace scope.");
            }
            foreach (array_intersect_key($scopes, $units) as $unit => $set) {
                $sa = $this->merge($set[$a] ?? []);
                $sb = $this->merge($set[$b] ?? []);
                if ($this->overlaps($sa, $sb) || $this->overlaps($ga, $sb) || $this->overlaps($sa, $gb)) {
                    throw new RuntimeException("Kinship conflicting duties [$a] and [$b] overlap at unit [$unit].");
                }
            }
        }
    }

    /**
     * @param  list<array{int,int}>  $intervals
     * @return list<array{int,int}>
     */
    private function merge(array $intervals): array
    {
        sort($intervals);
        $merged = [];
        foreach ($intervals as [$start, $end]) {
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }

    /**
     * @param  list<array{int,int}>  $a
     * @param  list<array{int,int}>  $b
     */
    private function overlaps(array $a, array $b): bool
    {
        $i = $j = 0;
        while (isset($a[$i], $b[$j])) {
            if (max($a[$i][0], $b[$j][0]) < min($a[$i][1], $b[$j][1])) {
                return true;
            }
            if ($a[$i][1] <= $b[$j][1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return false;
    }

    /** @param array<string,int> $memo */
    private function timestamp(mixed $value, array &$memo): ?int
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (! is_string($value)) {
            throw new RuntimeException('Kinship duty grant timestamps must be UTC strings.');
        }
        if (! isset($memo[$value])) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
            if ($date === false || $date->format('Y-m-d H:i:s') !== $value) {
                throw new RuntimeException('Kinship rejected an invalid duty grant timestamp.');
            }
            $memo[$value] = $date->getTimestamp();
        }

        return $memo[$value];
    }

    private static function validName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && trim($name) === $name && ! str_contains($name, '*');
    }
}
