<?php

namespace Tetranyble\Kinship\Http\Middleware;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Duties\DutyGuard;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

class DutyMiddleware extends ResourceAuthorizationMiddleware
{
    protected function allows(Model $actor, string $permission, ResourceAuthorizationContext $context): bool
    {
        // Explicit duty routes fail closed when segregation support is disabled.
        return DutyGuard::enabled() && method_exists($actor, 'allowsDuty')
            && $actor->allowsDuty($permission, $context->scope, $context->performedBy);
    }
}
