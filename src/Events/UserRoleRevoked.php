<?php

namespace Tetranyble\Kinship\Events;

final readonly class UserRoleRevoked
{
    public function __construct(
        public int|string $userId,
        public int|string $roleId,
        public string $workspaceScope,
    ) {}
}
