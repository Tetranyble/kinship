<?php

namespace Tetranyble\Kinship\Cache;

/** Immutable, already materialized effective grants. Unit membership is not a grant. */
final readonly class AuthorizationSnapshot
{
    /**
     * @param  array<string, true>  $permissions
     * @param  array<int|string, array<string, true>>  $scopes
     * @param  array<int|string, true>  $units
     * @param  array<string, true>  $denied
     * @param  array<int|string, array<string, true>>  $deniedScopes
     */
    public function __construct(
        public array $permissions,
        public array $scopes,
        public array $units,
        public int $compiledAt,
        public ?int $validUntil,
        public array $denied = [],
        public array $deniedScopes = [],
    ) {}

    public function fresh(int $now): bool
    {
        return $now >= $this->compiledAt && ($this->validUntil === null || $now < $this->validUntil);
    }

    public function has(string $name, int|string|null $unit = null): bool
    {
        if ($this->denies($name, $unit)) {
            return false;
        }
        if ($unit === null) {
            return isset($this->permissions[$name]);
        }

        return isset($this->units[$unit]) && (isset($this->permissions[$name]) || isset($this->scopes[$unit][$name]));
    }

    public function denies(string $name, int|string|null $unit = null): bool
    {
        return isset($this->denied[$name]) || ($unit !== null && isset($this->deniedScopes[$unit][$name]));
    }

    /** @return list<string> */
    public function names(int|string|null $unit = null): array
    {
        $set = $unit === null ? $this->permissions : (isset($this->units[$unit]) ? $this->permissions + ($this->scopes[$unit] ?? []) : []);

        return array_map('strval', array_keys(array_diff_key($set, $this->denied, $unit === null ? [] : ($this->deniedScopes[$unit] ?? []))));
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return ['format' => 3, 'denied' => $this->denied, 'denied_scopes' => $this->deniedScopes, 'permissions' => $this->permissions, 'scopes' => $this->scopes, 'units' => $this->units,
            'compiled_at' => $this->compiledAt, 'valid_until' => $this->validUntil];
    }

    public static function restore(mixed $value): ?self
    {
        if (! is_array($value) || ($value['format'] ?? null) !== 3 || ! is_int($value['compiled_at'] ?? null)
            || ! array_key_exists('valid_until', $value) || ($value['valid_until'] !== null && ! is_int($value['valid_until']))
            || ($value['valid_until'] !== null && $value['valid_until'] <= $value['compiled_at'])
            || ! self::isSet($value['denied'] ?? null) || ! is_array($value['denied_scopes'] ?? null)
            || ! self::isSet($value['permissions'] ?? null) || ! self::isSet($value['units'] ?? null) || ! is_array($value['scopes'] ?? null)) {
            return null;
        }
        foreach ($value['scopes'] as $unit => $set) {
            if (! isset($value['units'][$unit]) || ! self::isSet($set)) {
                return null;
            }
        }

        foreach ($value['denied_scopes'] as $unit => $set) {
            if (! isset($value['units'][$unit]) || ! self::isSet($set)) {
                return null;
            }
        }

        return new self(array_diff_key($value['permissions'], $value['denied']), $value['scopes'], $value['units'], $value['compiled_at'], $value['valid_until'], $value['denied'], $value['denied_scopes']);
    }

    private static function isSet(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $flag) {
            if ($flag !== true) {
                return false;
            }
        }

        return true;
    }
}
