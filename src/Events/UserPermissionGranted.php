<?php

namespace Tetranyble\Kinship\Events;

final readonly class UserPermissionGranted
{
    public function __construct(
        public int|string $userId,
        public int|string $permissionId,
        public string $workspaceScope,
    ) {}
}
