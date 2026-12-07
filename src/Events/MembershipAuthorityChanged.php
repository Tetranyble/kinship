<?php

namespace Tetranyble\Kinship\Events;

/** A persisted appointment was changed; natural time expiry is not a mutation event. */
final readonly class MembershipAuthorityChanged
{
    public function __construct(
        public string $uuid,
        public int|string $userId,
        public int|string $unitId,
        public int|string|null $positionId,
        public string $workspaceScope,
        public string $status,
        public string $startsAt,
        public ?string $endsAt,
        public string $operation,
    ) {}
}
