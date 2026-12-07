<?php

namespace Tetranyble\Kinship\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Tetranyble\Kinship\Support\AuthorizationContext;

interface StructuredPermissionGrantSource extends PermissionGrantSource
{
    /** Select name, unit_id (null = workspace), starts_at, expires_at, in that order. UTC seconds; [start, expiry). Return all future and active grants. */
    public function grants(Model $subject, AuthorizationContext $context): ?Builder;
}
