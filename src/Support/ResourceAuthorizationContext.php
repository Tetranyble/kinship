<?php

namespace Tetranyble\Kinship\Support;

use Tetranyble\Kinship\Models\Unit;

final class ResourceAuthorizationContext
{
    /** @param array<string, int|string|list<int|string>|null> $performedBy Persisted actor history; missing, null or empty required duties deny. */
    public function __construct(
        public readonly Unit $scope,
        public readonly array $performedBy = [],
    ) {}
}
