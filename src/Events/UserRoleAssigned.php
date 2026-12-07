<?php

namespace Tetranyble\Kinship\Events;

final readonly class UserRoleAssigned
{
    public function __construct(
        public int|string $userId,
        public int|string $roleId,
        public string $workspaceScope,
    ) {}
}
