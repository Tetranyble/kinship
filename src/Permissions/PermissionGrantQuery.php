<?php

namespace Tetranyble\Kinship\Permissions;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use RuntimeException;
use Tetranyble\Kinship\Cache\AuthorizationCompiler;
use Tetranyble\Kinship\Cache\AuthorizationSnapshot;
use Tetranyble\Kinship\Contracts\PermissionGrantSource;
use Tetranyble\Kinship\Contracts\StructuredPermissionGrantSource;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRestrictionRepository;
use Tetranyble\Kinship\Roles\RoleHierarchy;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\LiveAuthorizationSubject;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

final class PermissionGrantQuery
{
    public function __construct(private readonly Container $container) {}

    /** @return list<string> */
    public function names(Model $subject, AuthorizationContext $context): array
    {
        if (RoleHierarchy::enabled()) {
            return $this->snapshot($subject, $context)->names();
        }
        $query = null;

        foreach ((array) config('kinship.permission_sources', []) as $sourceClass) {
            if (! is_string($sourceClass) || ! is_a($sourceClass, PermissionGrantSource::class, true)) {
                throw new RuntimeException('Each Kinship permission source must implement '.PermissionGrantSource::class.'.');
            }

            $source = $this->container->make($sourceClass);
            if (! $source instanceof PermissionGrantSource) {
                throw new RuntimeException("Kinship permission source [{$sourceClass}] resolved an invalid instance.");
            }

            $sourceQuery = $source->query($subject, $context);
            if ($sourceQuery === null) {
                continue;
            }

            if ($query !== null && $query->getConnection() !== $sourceQuery->getConnection()) {
                throw new RuntimeException('Kinship permission sources must use the same database connection.');
            }

            $query = $query === null ? $sourceQuery : $query->union($sourceQuery);
        }

        if (! $query instanceof Builder) {
            return [];
        }

        $userClass = KinshipModels::user();
        if (! $subject->exists || $subject->getKey() === null || ! $subject instanceof $userClass) {
            return [];
        }
        $db = $query->getConnection();
        if ($subject->getConnection() !== $db) {
            throw new RuntimeException('Kinship grants require a shared subject connection.');
        }
        $live = LiveAuthorizationSubject::query($subject, $context, $this->container->make(WorkspaceConfiguration::class));

        return $db->query()->fromSub($query, 'kinship_legacy_names')
            ->whereExists($live)->useWritePdo()->pluck('name')
            ->filter(fn (mixed $name): bool => is_string($name) && $name !== '')
            ->map(fn (mixed $name): string => (string) $name)
            ->unique()
            ->values()
            ->all();
    }

    /** All registered sources and valid-unit markers in a single SQL statement. */
    public function snapshot(Model $subject, AuthorizationContext $context): AuthorizationSnapshot
    {
        return $this->container->make(AuthorizationCompiler::class)->compile($this->rows($subject, $context), now()->getTimestamp());
    }

    /** @return Collection<int, object> Structured grants and valid-unit markers. */
    public function rows(Model $subject, AuthorizationContext $context, bool $potential = false): Collection
    {
        $scope = $context->workspaceScope($this->container->make(WorkspaceConfiguration::class));
        $userClass = KinshipModels::user();
        if ($scope === null || ! $subject->exists || ! $subject instanceof $userClass || $subject->getKey() === null) {
            return collect();
        }
        $unit = new Unit;
        $db = $unit->getConnection();
        if ($subject->getConnection() !== $db) {
            throw new RuntimeException('Kinship compiled grants require the subject and units on the same database connection.');
        }
        $query = null;
        foreach ((array) config('kinship.permission_sources', []) as $sourceClass) {
            if (! is_string($sourceClass) || ! is_a($sourceClass, PermissionGrantSource::class, true)) {
                throw new RuntimeException('Each Kinship permission source must implement '.PermissionGrantSource::class.'.');
            }
            $source = $this->container->make($sourceClass);
            $structured = $source instanceof StructuredPermissionGrantSource;
            $part = $potential && $source instanceof DatabasePermissionGrantSource && RoleHierarchy::enabled()
                ? $this->container->make(OrganizationGrantQuery::class)->grants($subject, $context, respectIssuerRestrictions: false)
                : ($structured ? $source->grants($subject, $context) : $source->query($subject, $context));
            if ($part === null) {
                continue;
            }
            if ($part->getConnection() !== $db) {
                throw new RuntimeException('Kinship permission sources must use the same database connection.');
            }
            $part = $db->query()->fromSub($part, 'kinship_grant_source')->selectRaw($structured
                ? 'name, unit_id, starts_at, expires_at'
                : ($db->getDriverName() === 'pgsql'
                    ? 'name, CAST(NULL AS bigint) as unit_id, CAST(NULL AS timestamp) as starts_at, CAST(NULL AS timestamp) as expires_at'
                    : 'name, NULL as unit_id, NULL as starts_at, NULL as expires_at'))->whereNotNull('name');
            $query = $query === null ? $part : $query->unionAll($part);
        }
        // The first UNION branch must have a typed unit_id on PostgreSQL. Put markers first,
        // and explicitly type null timestamps/name to avoid PostgreSQL resolving unknowns as text.
        $markers = $db->table($unit->getTable())->where('workspace_id', $scope)->selectRaw(
            $db->getDriverName() === 'pgsql'
                ? 'CAST(NULL AS text) as name, id as unit_id, CAST(NULL AS timestamp) as starts_at, CAST(NULL AS timestamp) as expires_at'
                : 'NULL as name, id as unit_id, NULL as starts_at, NULL as expires_at'
        );
        if ($query !== null) {
            $markers->unionAll($db->query()->fromSub($query, 'kinship_all_sources')->select('name', 'unit_id', 'starts_at', 'expires_at'));
        }
        if (config('kinship.organization.position_authorization', false)) {
            $base = $db->query()->fromSub($markers, 'kinship_positive')->selectRaw("name, unit_id, starts_at, expires_at, 'allow' as effect");
            if (! $potential) {
                $denials = $this->container->make(PermissionRestrictionRepository::class)->rows($subject, $scope);
                if ($denials->getConnection() !== $db) {
                    throw new RuntimeException('Kinship restrictions require the grant database connection.');
                }
                $base->unionAll($denials);
            }
            $markers = $base;
        }
        $live = LiveAuthorizationSubject::query($subject, $context, $this->container->make(WorkspaceConfiguration::class));

        return $db->query()->fromSub($markers, 'kinship_grants')->whereExists($live)->useWritePdo()->get();
    }
}
