<?php

namespace Tetranyble\Kinship\Events;

final readonly class UserPermissionRevoked
{
    public function __construct(
        public int|string $userId,
        public int|string $permissionId,
        public string $workspaceScope,
    ) {}
}
