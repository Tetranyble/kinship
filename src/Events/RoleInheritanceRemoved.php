<?php

namespace Tetranyble\Kinship\Events;

final readonly class RoleInheritanceRemoved
{
    public function __construct(
        public int|string $roleId,
        public int|string $inheritedRoleId,
        public string $workspaceScope,
    ) {}
}
