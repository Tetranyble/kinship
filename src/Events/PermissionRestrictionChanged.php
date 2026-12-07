<?php

namespace Tetranyble\Kinship\Events;

final readonly class PermissionRestrictionChanged
{
    public function __construct(
        public string $uuid,
        public string $workspaceScope,
        public int|string $userId,
        public int|string $permissionId,
        public int|string|null $unitId,
        public string $operation,
        public string $startsAt,
        public ?string $expiresAt,
    ) {}
}
