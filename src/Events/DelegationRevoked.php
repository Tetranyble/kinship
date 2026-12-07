<?php

namespace Tetranyble\Kinship\Events;

final readonly class DelegationRevoked
{
    public function __construct(
        public int|string $delegationId,
        public string $uuid,
        public int|string $grantorId,
        public int|string $granteeId,
        public int|string $permissionId,
        public int|string $unitId,
        public string $workspaceScope,
        public string $startsAt,
        public string $expiresAt,
        public string $revokedAt,
    ) {}
}
