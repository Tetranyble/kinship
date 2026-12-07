<?php

namespace Tetranyble\Kinship\Events;

final readonly class RolePermissionRevoked
{
    public function __construct(
        public int|string $roleId,
        public int|string $permissionId,
        public string $workspaceScope,
    ) {}
}
