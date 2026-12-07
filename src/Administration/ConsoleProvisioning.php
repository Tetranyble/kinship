<?php

namespace Tetranyble\Kinship\Administration;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Contracts\Group as GroupContract;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Repositories\Eloquents\GroupRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PermissionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\RoleRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Trusted operator provisioning, not an actor-authorized HTTP management API. */
final class ConsoleProvisioning
{
    public function __construct(
        private readonly WorkspaceConfiguration $workspaces,
        private readonly AuthorizationContextResolver $contexts,
        private readonly RoleRepository $roles,
        private readonly PermissionRepository $permissions,
        private readonly GroupRepository $groups,
        private readonly PermissionCacheInvalidator $cache,
    ) {}

    /** @param list<string> $values Number returned is the number of selected grants, not changed rows. */
    public function mutate(bool $grant, string $target, string $identifier, string $kind, array $values,
        bool $all = false, ?string $workspace = null, bool $global = false, string $userKey = 'primary',
        ?string $unit = null, bool $descendants = false): int
    {
        $methods = [
            'user' => ['role' => ['assignRoles', 'removeRoles'], 'permission' => ['assignPermissions', 'removePermissions'], 'group' => ['assignGroups', 'removeGroups']],
            'role' => ['permission' => ['givePermissionTo', 'revokePermissionTo'], 'inherits' => ['inherits', 'stopsInheriting']],
            'group' => ['role' => ['assignRoles', 'removeRoles'], 'permission' => ['givePermissionTo', 'revokePermissionTo']],
        ];
        if (! isset($methods[$target][$kind])) {
            throw new RuntimeException('Unsupported target/grant combination. Use user: role, permission, group; role: permission, inherits; group: role, permission.');
        }
        if ($identifier === '' || ($all && ($kind !== 'permission' || $values !== [])) || (! $all && $values === [])) {
            throw new RuntimeException('Supply exact grant names, or --all for permissions only, never both.');
        }
        if ($userKey !== 'primary' && ($target !== 'user' || ! in_array($userKey, ['uuid', 'email', 'route'], true))) {
            throw new RuntimeException('Use --user-key=primary, uuid, email or route for user targets only.');
        }
        if (($unit !== null && ($unit === '' || $target !== 'user' || $kind !== 'role')) || ($descendants && (! $grant || $unit === null))) {
            throw new RuntimeException('--unit applies only to user role grants; --descendants requires a scoped grant.');
        }
        if ($unit !== null && ! config('kinship.organization.enabled', false)) {
            throw new RuntimeException('Unit-scoped provisioning requires organization support.');
        }
        $scope = $this->scope($workspace, $global);
        $connection = $this->roles->query()->getModel()->getConnection();

        return $connection->transaction(function () use ($connection, $grant, $target, $identifier, $kind, $values, $all, $scope, $userKey, $unit, $descendants, $methods): int {
            if (config('kinship.management.enabled', false)) {
                ManagementLock::acquire($connection);
            }
            $subjectQuery = $target === 'user' ? $this->userQuery($identifier, $userKey) : $this->namedQuery($target, $scope)->where('name', $identifier);
            $this->assertConnection($subjectQuery, $connection);
            $subjects = $subjectQuery->lockForUpdate()->limit(2)->get();
            if ($subjects->count() !== 1) {
                throw new RuntimeException('Target is missing or ambiguous in the selected scope.');
            }
            $subject = $subjects->first();
            if (! $subject instanceof Model) {
                throw new RuntimeException('Target is not a persisted Eloquent model.');
            }
            if ($target === 'user') {
                $context = $this->contexts->resolve($subject);
                if ($context->workspaceScope($this->workspaces) !== $scope) {
                    throw new RuntimeException('Target user is not in the selected workspace.');
                }
                // Reject SQL coercion or case-insensitive matches of a different identifier.
                if ((string) $subject->getAttribute($this->userColumn($subject, $userKey)) !== $identifier) {
                    throw new RuntimeException('User identifier does not exactly match the selected record.');
                }
            } elseif ($subject->getAttribute('name') !== $identifier || ! $this->matchesScope($subject, $target, $scope)) {
                throw new RuntimeException('Target name does not exactly match the selected record.');
            }
            $query = $this->namedQuery($kind === 'inherits' ? 'role' : $kind, $scope);
            $this->assertConnection($query, $connection);
            $values = array_values(array_unique($values));
            if (! $all) {
                $query->whereIn('name', $values);
            }
            $models = $query->orderBy('name')->get();
            if ($models->contains(fn (Model $model): bool => ! $this->matchesScope($model, $kind === 'inherits' ? 'role' : $kind, $scope))) {
                throw new RuntimeException('Grant workspace does not exactly match the selected scope.');
            }
            if (! $all && ($models->count() !== count($values) || array_diff($values, $models->pluck('name')->all()) !== [])) {
                throw new RuntimeException('One or more requested grants do not exist in the selected scope. No changes made.');
            }
            if ($all && $models->isEmpty()) {
                throw new RuntimeException('No active permissions exist. Seed the permission catalog first.');
            }
            $scopeUnit = null;
            if ($unit !== null) {
                $units = app(UnitRepository::class)->query()->where('workspace_id', $scope)->where('slug', $unit);
                $this->assertConnection($units, $connection);
                $scopeUnit = $units->first();
                if (! $scopeUnit instanceof Unit || $scopeUnit->slug !== $unit || (string) $scopeUnit->workspace_id !== $scope) {
                    throw new RuntimeException('Unit slug not found in the selected workspace.');
                }
            }
            $method = $scopeUnit !== null ? ($grant ? 'assignRoleAt' : 'removeRoleAt') : $methods[$target][$kind][$grant ? 0 : 1];
            if (! method_exists($subject, $method) || ! is_callable([$subject, $method])) {
                throw new RuntimeException('The configured model does not support this Kinship mutation.');
            }
            // Bind the already validated mutation to a callable rather than
            // dispatching arbitrary methods on the configurable Model type.
            $mutate = \Closure::fromCallable([$subject, $method]);
            $this->cache->batch(function () use ($mutate, $models, $scopeUnit, $grant, $descendants, $kind): void {
                if ($scopeUnit !== null) {
                    foreach ($models as $role) {
                        if ($grant) {
                            $mutate($role, $scopeUnit, includeDescendants: $descendants);
                        } else {
                            $mutate($role, $scopeUnit);
                        }
                    }
                } elseif ($kind === 'inherits') {
                    foreach ($models as $role) {
                        $mutate($role);
                    }
                } else {
                    $mutate(...$models->all());
                }
            });
            if (AuditLog::enabled()) {
                app(AuditLog::class)->record($subject, $scope, 'console.'.($grant ? 'grant' : 'revoke'),
                    meta: ['source' => 'trusted_console', 'target' => $target, 'kind' => $kind, 'all' => $all, 'names' => $models->pluck('name')->all()],
                    unitId: $scopeUnit?->getKey());
            }

            return $models->count();
        });
    }

    private function scope(?string $workspace, bool $global): string
    {
        $enabled = $this->workspaces->enabledFor();
        if ($workspace !== null && ($workspace === '' || trim($workspace) !== $workspace || $global || ! $enabled)) {
            throw new RuntimeException('Use a valid --workspace only in workspace mode; do not combine it with --global.');
        }
        if ($enabled && $workspace === null && ! $global) {
            throw new RuntimeException('Supply --workspace or explicitly select --global.');
        }

        return $this->workspaces->scopeValue($workspace, $workspace !== null)
            ?? throw new RuntimeException('Unresolved workspace.');
    }

    private function matchesScope(Model $model, string $kind, string $scope): bool
    {
        return match ($kind) {
            'role' => (string) $model->getAttribute($this->workspaces->roleForeignKey()) === $scope,
            'group' => $model instanceof GroupContract
                && (string) $model->getAttribute($this->workspaces->groupForeignKey()) === $scope
                && (string) $model->getKinshipWorkspaceIdentifier() === $scope,
            default => true,
        };
    }

    /** @return Builder<covariant Model> */
    private function namedQuery(string $kind, string $scope): Builder
    {
        return match ($kind) {
            'role' => $this->roles->query()->where($this->workspaces->roleForeignKey(), $scope),
            'group' => $this->groups->query()->where($this->workspaces->groupForeignKey(), $scope),
            'permission' => $this->permissions->query(),
            default => throw new RuntimeException('Unsupported grant type.'),
        };
    }

    /** @return Builder<covariant Model> */
    private function userQuery(string $identifier, string $key): Builder
    {
        $class = KinshipModels::user();
        $model = new $class;
        $column = $this->userColumn($model, $key);
        if ($column === $model->getKeyName() && in_array($model->getKeyType(), ['int', 'integer'], true)
            && ! preg_match('/^(0|[1-9][0-9]*)$/D', $identifier)) {
            throw new RuntimeException('Expected a canonical integer user ID.');
        }

        return $model->newQuery()->where($column, $identifier);
    }

    private function userColumn(Model $model, string $key): string
    {
        return match ($key) {
            'primary' => $model->getKeyName(),
            'route' => $model->getRouteKeyName(),
            default => $key,
        };
    }

    /** @param Builder<covariant Model> $query */
    private function assertConnection(Builder $query, Connection $connection): void
    {
        if ($query->getModel()->getConnection() !== $connection) {
            throw new RuntimeException('Kinship console provisioning requires a shared database connection.');
        }
    }
}
