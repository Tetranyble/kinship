<?php

namespace Tetranyble\Kinship\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Tetranyble\Kinship\Support\ControlPermissions;
use Tetranyble\Kinship\Support\ManagementPermissions;

/** Workspace-level edge check; mutation services still enforce target authority. */
final class ManagementMiddleware
{
    use ResolvesAuthenticatedUser;

    public function handle(Request $request, Closure $next, string $action): mixed
    {
        $user = $this->resolveAuthenticatedUser($request);
        if (! ManagementPermissions::enabled() || ! $user || ! method_exists($user, 'hasPermission')) {
            return $this->unauthorized($request);
        }

        // A management route is not a way to elevate a temporary assumed identity.
        if ((method_exists($user, 'getActingRole') && $user->getActingRole() !== null)
            || $request->attributes->has('kinship.impersonation')
            || ($request->hasSession() && $request->session()->has((string) config('kinship.impersonation.session_key', 'kinship.impersonation')))) {
            return $this->unauthorized($request);
        }

        ControlPermissions::reserved(); // Validate collisions with the existing controls.
        $permission = ManagementPermissions::names()[$action] ?? null;
        if ($permission === null || ! $user->hasPermission($permission)) {
            return $this->unauthorized($request);
        }

        return $next($request);
    }
}
