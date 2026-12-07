<?php

namespace Tetranyble\Kinship\Contracts;

use Tetranyble\Kinship\Support\ResourceAuthorizationContext;

interface AuthorizableResource
{
    public function authorizationContext(): ?ResourceAuthorizationContext;
}
