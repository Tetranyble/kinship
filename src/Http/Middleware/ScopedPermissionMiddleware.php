<?php

namespace Tetranyble\Kinship\Http\Middleware;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

class ScopedPermissionMiddleware extends ResourceAuthorizationMiddleware
{
    protected function allows(Model $actor, string $permission, ResourceAuthorizationContext $context): bool
    {
        return method_exists($actor, 'hasPermissionAt')
            && $actor->hasPermissionAt($permission, $context->scope);
    }
}
