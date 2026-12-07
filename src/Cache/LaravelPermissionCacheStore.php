<?php

namespace Tetranyble\Kinship\Cache;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizationSnapshotStore;

final class LaravelPermissionCacheStore implements AuthorizationSnapshotStore
{
    public function __construct(private readonly Factory $cache) {}

    public function permissions(string $key): ?array
    {
        $value = $this->repository()->get($key);

        if (! is_array($value) || ($value['format'] ?? null) !== 1 || ! is_array($value['names'] ?? null)) {
            return null;
        }

        $names = [];
        foreach ($value['names'] as $name) {
            if (! is_string($name) || $name === '') {
                return null;
            }

            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    public function putPermissions(string $key, array $permissions, int $seconds): void
    {
        $this->repository()->put($key, [
            'format' => 1,
            'names' => array_values($permissions),
        ], $seconds);
    }

    public function snapshot(string $key): ?AuthorizationSnapshot
    {
        $snapshot = AuthorizationSnapshot::restore($this->repository()->get($key));

        return $snapshot !== null && $snapshot->validUntil !== null ? $snapshot : null;
    }

    public function putSnapshot(string $key, AuthorizationSnapshot $snapshot, int $seconds): void
    {
        if (! $this->repository()->put($key, $snapshot->payload(), $seconds)) {
            throw new RuntimeException('Kinship could not store the authorization snapshot.');
        }
    }

    public function versions(array $keys): array
    {
        $repository = $this->repository();
        $values = $repository->getMultiple($keys);
        $versions = [];
        foreach ($keys as $key) {
            $value = $values[$key] ?? null;
            // Never reuse a fixed zero generation after independent key eviction.
            // add() is atomic on supported shared cache stores (e.g. Redis).
            if (! is_string($value) || $value === '') {
                $candidate = bin2hex(random_bytes(16));
                if ($repository->add($key, $candidate, 315360000)) {
                    $value = $candidate;
                } else {
                    $value = $repository->get($key);
                }
            }
            if (! is_string($value) || $value === '') {
                throw new RuntimeException('Kinship could not initialize an authorization generation.');
            }
            $versions[$key] = $value;
        }

        return $versions;
    }

    public function rotate(string $key): void
    {
        if (! $this->repository()->forever($key, bin2hex(random_bytes(16)))) {
            throw new RuntimeException('Kinship could not invalidate the authorization generation.');
        }
    }

    private function repository(): Repository
    {
        $store = config('kinship.cache.store');

        return $this->cache->store(is_string($store) && $store !== '' ? $store : null);
    }
}
