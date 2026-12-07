<?php

namespace Tetranyble\Kinship\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\WorkspaceResolver;
use Tetranyble\Kinship\Workspace\ModelAuthorizationContextResolver;
use Tetranyble\Kinship\Workspace\ModelWorkspaceResolver;

/** SQL-verifiable built-in context, or an authoritative re-resolution for host-defined contexts. */
final class LiveAuthorizationSubject
{
    public static function query(Model $subject, AuthorizationContext $context, WorkspaceConfiguration $workspaces): Builder
    {
        $query = $subject->newQuery()->whereKey($subject->getKey());
        if (! $context->workspaceEnabled) {
            return $query->selectRaw('1')->toBase();
        }
        $key = $workspaces->subjectForeignKey();
        if (get_class(app(AuthorizationContextResolver::class)) === ModelAuthorizationContextResolver::class
            && get_class(app(WorkspaceResolver::class)) === ModelWorkspaceResolver::class
            && array_key_exists($key, $subject->getAttributes())
            && $subject->getAttribute($key) !== null
            && (string) $subject->getAttribute($key) === (string) $context->workspaceIdentifier) {
            return $query->where($subject->qualifyColumn($key), $context->workspaceIdentifier)->selectRaw('1')->toBase();
        }
        // A host can resolve a context from request/domain data rather than a user column.
        // Preserve that contract, but never authorize a deleted subject or a stale context.
        $fresh = (clone $query)->useWritePdo()->first();
        if ($fresh === null || app(AuthorizationContextResolver::class)->resolve($fresh)->fingerprint($workspaces) !== $context->fingerprint($workspaces)) {
            $query->whereRaw('1 = 0');
        }

        return $query->selectRaw('1')->toBase();
    }
}
