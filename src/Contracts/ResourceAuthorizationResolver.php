<?php

namespace Tetranyble\Kinship\Contracts;

use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

/** Host-owned mapping from a persisted route resource to its authorization context. */
interface ResourceAuthorizationResolver
{
    /** Resolve trusted persisted scope/history. Return null when the resource cannot be safely resolved. */
    public function resolve(Model $resource): ?ResourceAuthorizationContext;
}
