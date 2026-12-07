<?php

namespace Tetranyble\Kinship\Events;

final readonly class PositionRoleChanged
{
    public function __construct(
        public int|string $positionId,
        public int|string $roleId,
        public string $workspaceScope,
        public bool $includeDescendants,
        public string $operation,
    ) {}
}
