<?php

namespace Tetranyble\Kinship\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Resources\ResourceContextResolver;
use Tetranyble\Kinship\Resources\RouteResourceLocator;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Authorization only: authentication and resource lookup rules are owned by the host. */
abstract class ResourceAuthorizationMiddleware
{
    use ResolvesAuthenticatedUser;

    /** Route arguments: canonical permission, resource parameter name, optional lookup alias or model class. */
    final public function handle(Request $request, Closure $next, string ...$arguments): mixed
    {
        $actor = $this->resolveAuthenticatedUser($request);
        if (! $actor instanceof Model || ! $actor->exists || $actor->getKey() === null
            || ! (bool) config('kinship.organization.enabled', false)) {
            return $this->unauthorized($request);
        }

        $userClass = KinshipModels::user();
        if (! $actor instanceof $userClass || ! in_array(count($arguments), [2, 3], true)) {
            return $this->unauthorized($request);
        }

        [$permission, $parameter] = $arguments;
        $alias = $arguments[2] ?? null;
        if ($permission === '' || trim($permission) !== $permission || str_contains($permission, '*')
            || $parameter === '' || trim($parameter) !== $parameter
            || ($alias !== null && ($alias === '' || trim($alias) !== $alias))) {
            return $this->unauthorized($request);
        }

        // Resolve only the declared route parameter; never fall back to request input.
        $resource = app(RouteResourceLocator::class)->resolve($request, $actor, $parameter, $alias);
        if ($resource === null) {
            return $this->unauthorized($request);
        }

        $context = app(ResourceContextResolver::class)->resolve($resource);
        if ($context === null || ! $context->scope->exists || $context->scope->getKey() === null) {
            return $this->unauthorized($request);
        }
        $allowed = $this->allows($actor, $permission, $context);
        if (AuditLog::enabled()) {
            $mode = config('kinship.audit.decisions', 'off');
            if ($mode === 'all' || ($mode === 'denied' && ! $allowed)) {
                $workspace = app(AuthorizationContextResolver::class)->resolve($actor)
                    ->workspaceScope(app(WorkspaceConfiguration::class));
                // Never write a foreign resource's identity into the caller's timeline.
                if ($workspace !== null && $workspace === (string) $context->scope->getAttribute('workspace_id')) {
                    app(AuditLog::class)->record($resource, $workspace, 'authorization.resource', $actor,
                        meta: ['permission' => $permission, 'middleware' => static::class],
                        unitId: $context->scope->getKey(), outcome: $allowed ? 'allowed' : 'denied');
                }
            }
        }
        if (! $allowed) {
            return $this->unauthorized($request);
        }

        return $next($request);
    }

    abstract protected function allows(Model $actor, string $permission, ResourceAuthorizationContext $context): bool;
}
