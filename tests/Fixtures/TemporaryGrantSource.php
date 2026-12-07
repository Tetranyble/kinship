<?php

namespace Tetranyble\Kinship\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tetranyble\Kinship\Contracts\StructuredPermissionGrantSource;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class TemporaryGrantSource implements StructuredPermissionGrantSource
{
    public function grants(Model $subject, AuthorizationContext $context): ?Builder
    {
        $workspace = $context->workspaceScope(app(WorkspaceConfiguration::class));
        if ($workspace === null) {
            return null;
        }

        return DB::table('external_grants')->where('user_id', $subject->getKey())->where('workspace_id', $workspace)
            ->select('name', 'unit_id', 'starts_at', 'expires_at');
    }

    public function query(Model $subject, AuthorizationContext $context): ?Builder
    {
        $now = now()->utc()->format('Y-m-d H:i:s');

        return $this->grants($subject, $context)?->whereNull('unit_id')
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->select('name');
    }
}
