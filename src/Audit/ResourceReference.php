<?php

namespace Tetranyble\Kinship\Audit;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/** Versioned identity; the namespace and morph aliases must remain stable. */
final class ResourceReference
{
    public static function for(Model $resource, ?string $workspace): string
    {
        return self::fromIdentity($workspace, $resource->getMorphClass(), $resource->getKey());
    }

    public static function fromIdentity(?string $workspace, string $type, mixed $key): string
    {
        $namespace = config('kinship.audit.namespace', 'kinship');
        // Preserve the pre-5.6 hash for global activities.
        $workspace ??= self::globalScope();
        if (! is_string($namespace) || $namespace === '' || $workspace === '' || $type === ''
            || (! is_int($key) && ! is_string($key)) || (string) $key === '') {
            throw new InvalidArgumentException('Kinship requires a complete audit resource identity.');
        }

        // JSON tuple avoids delimiter ambiguity; primary key normalization matches Eloquent identifiers.
        return 'kr_'.hash('sha256', json_encode([1, $namespace, $workspace, $type, (string) $key], JSON_THROW_ON_ERROR));
    }

    public static function globalScope(): string
    {
        return (string) config('kinship.workspace.global_scope_value', '__kinship_global__');
    }

    public static function storageWorkspace(?string $workspace): ?string
    {
        return $workspace === self::globalScope() ? null : $workspace;
    }

    public static function valid(string $reference): bool
    {
        return preg_match('/\Akr_[a-f0-9]{64}\z/', $reference) === 1;
    }
}
