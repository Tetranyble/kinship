<?php

namespace Tetranyble\Kinship\Events;

final readonly class ScopedRoleAssigned
{
    public function __construct(
        public int|string $userId,
        public int|string $roleId,
        public int|string $unitId,
        public string $workspaceScope,
        public bool $includeDescendants,
        public ?string $startsAt,
        public ?string $expiresAt,
        public int|string|null $actorId,
        public ?string $actorType,
    ) {}
}
