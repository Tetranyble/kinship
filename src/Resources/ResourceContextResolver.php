<?php

namespace Tetranyble\Kinship\Resources;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Contracts\AuthorizableResource;
use Tetranyble\Kinship\Contracts\ResourceAuthorizationResolver;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

/** Shared resource adapter for HTTP and non-HTTP authorization. */
final class ResourceContextResolver
{
    public function resolve(Model $resource): ?ResourceAuthorizationContext
    {
        if (! (bool) config('kinship.organization.enabled', false) || ! $resource->exists || $resource->getKey() === null) {
            return null;
        }
        $resolvers = config('kinship.middleware.resources', []);
        if (! is_array($resolvers)) {
            throw new RuntimeException('Kinship middleware.resources must be a model-to-resolver map.');
        }

        // Exact model-class overrides take precedence, including explicit denial.
        if (array_key_exists($resource::class, $resolvers)) {
            $resolver = $resolvers[$resource::class];
            if (! is_string($resolver) || ! is_a($resolver, ResourceAuthorizationResolver::class, true)) {
                throw new RuntimeException('Kinship resource resolvers must implement '.ResourceAuthorizationResolver::class.'.');
            }
            $context = app($resolver)->resolve($resource);
        } elseif ($resource instanceof AuthorizableResource) {
            $context = $resource->authorizationContext();
        } elseif ($resource instanceof Unit) {
            $context = new ResourceAuthorizationContext($resource);
        } else {
            return null;
        }

        if ($context === null || ! $context->scope->exists || $context->scope->getKey() === null) {
            return null;
        }

        return $context;
    }
}
