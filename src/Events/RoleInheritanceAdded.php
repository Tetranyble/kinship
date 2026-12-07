<?php

namespace Tetranyble\Kinship\Events;

final readonly class RoleInheritanceAdded
{
    public function __construct(
        public int|string $roleId,
        public int|string $inheritedRoleId,
        public string $workspaceScope,
    ) {}
}
