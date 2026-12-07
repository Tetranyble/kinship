<?php

namespace Tetranyble\Kinship\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Resolve a scalar route identifier using trusted application lookup rules. */
interface RouteResourceResolver
{
    /** Return null on missing/inaccessible resources. Enforce any parent and tenant constraints. */
    public function resolve(Request $request, Model $actor, string $parameter, int|string $identifier): ?Model;
}
