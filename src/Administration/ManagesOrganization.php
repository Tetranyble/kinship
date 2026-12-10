<?php

namespace Tetranyble\Kinship\Administration;

use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Leadership\UnitLeadership;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\StructureModel;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Models\UnitType;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Repositories\Eloquents\ActivityRepository;
use Tetranyble\Kinship\Repositories\Eloquents\MembershipRepository;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitRepository;
use Tetranyble\Kinship\Repositories\Eloquents\UnitTypeRepository;
use Tetranyble\Kinship\Support\AuthorizationContext;
use Tetranyble\Kinship\Support\PublicUuid;
use Tetranyble\Kinship\Support\UtcTimestamp;

/** Fixed, actor-authorized operations sharing ManagementService's transaction boundary. */
trait ManagesOrganization
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createUnitType(Model $actor, array $attributes): UnitType
    {
        $result = $this->createStructure($actor, 'unit_types', $attributes);
        if (! $result instanceof UnitType) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateUnitType(Model $actor, UnitType $type, array $attributes): UnitType
    {
        $result = $this->changeStructure($actor, 'unit_types', $type, 'update', $attributes);
        if (! $result instanceof UnitType) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    public function deleteUnitType(Model $actor, UnitType $type): void
    {
        $this->changeStructure($actor, 'unit_types', $type, 'delete');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createUnit(Model $actor, UnitType $type, array $attributes, ?Unit $parent = null): Unit
    {
        $result = $this->createStructure($actor, 'units', $attributes, $type, $parent);
        if (! $result instanceof Unit) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateUnit(Model $actor, Unit $unit, array $attributes): Unit
    {
        $result = $this->changeStructure($actor, 'units', $unit, 'update', $attributes);
        if (! $result instanceof Unit) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    public function moveUnit(Model $actor, Unit $unit, ?Unit $parent): Unit
    {
        $result = $this->changeStructure($actor, 'units', $unit, 'move', [], $parent);
        if (! $result instanceof Unit) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    public function deleteUnit(Model $actor, Unit $unit): void
    {
        $this->changeStructure($actor, 'units', $unit, 'delete');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createPosition(Model $actor, Unit $unit, array $attributes): Position
    {
        $result = $this->createStructure($actor, 'positions', $attributes, $unit);
        if (! $result instanceof Position) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updatePosition(Model $actor, Position $position, array $attributes): Position
    {
        $result = $this->changeStructure($actor, 'positions', $position, 'update', $attributes);
        if (! $result instanceof Position) {
            $this->deny('Unexpected organization model.');
        }

        return $result;
    }

    public function deletePosition(Model $actor, Position $position): void
    {
        $this->changeStructure($actor, 'positions', $position, 'delete');
    }

    public function setHeadPosition(Model $actor, Unit $unit, ?Position $position): void
    {
        $this->run($actor, 'units.set_head_position', function (Model $live, AuthorizationContext $context, string $workspace) use ($unit, $position): void {
            $target = $this->liveStructure('units', $unit, $workspace, $live);
            $position = $position === null ? null : $this->liveStructure('positions', $position, $workspace, $live);
            if (! $target instanceof Unit || ($position !== null && ! $position instanceof Position)) {
                $this->deny('Unexpected leadership model.');
            }
            $service = app(UnitLeadership::class);
            $previous = $service->headPosition($target);
            $targets = [$target];
            // Validate every affected current/future occupant, not merely today's head.
            foreach (array_filter([$previous, $position]) as $candidate) {
                if ((string) $candidate->unit_id !== (string) $target->getKey()) {
                    $this->deny('Head position must belong to this unit.');
                }
                $targets[] = $candidate;
                $memberships = $candidate->memberships()->where('workspace_id', $workspace)->where('status', 'active')
                    ->where(function ($query): void {
                        $query->whereNull('ends_at')->orWhere('ends_at', '>', UtcTimestamp::storage(now()));
                    })->useWritePdo()->get();
                foreach ($memberships as $membership) {
                    if (! $membership instanceof Membership) {
                        continue;
                    }
                    $user = $service->user($membership);
                    if ($user === null) {
                        $this->deny('Unknown leadership occupant.');
                    }
                    $targets[] = $this->targetUser($live, $user, $workspace);
                    $targets[] = $membership;
                }
            }
            $this->policy($live, 'units.set_head_position', $targets, ['head_position_id' => $position?->getKey()]);
            $service->setHeadPosition($target, $position, $live);
        });
    }

    public function appointActingHead(Model $actor, Unit $unit, Model $subject, DateTimeInterface $startsAt, DateTimeInterface $expiresAt): void
    {
        $this->run($actor, 'units.appoint_acting_head', function (Model $live, AuthorizationContext $context, string $workspace) use ($unit, $subject, $startsAt, $expiresAt): void {
            $target = $this->liveStructure('units', $unit, $workspace, $live);
            if (! $target instanceof Unit) {
                $this->deny('Unexpected leadership unit.');
            }
            $user = $this->targetUser($live, $subject, $workspace);
            $this->policy($live, 'units.appoint_acting_head', [$target, $user], ['starts_at' => UtcTimestamp::storage($startsAt), 'expires_at' => UtcTimestamp::storage($expiresAt)]);
            app(UnitLeadership::class)->appointActingHead($target, $user, $startsAt, $expiresAt, $live);
        });
    }

    public function clearActingHead(Model $actor, Unit $unit): void
    {
        $this->run($actor, 'units.clear_acting_head', function (Model $live, AuthorizationContext $context, string $workspace) use ($unit): void {
            $target = $this->liveStructure('units', $unit, $workspace, $live);
            if (! $target instanceof Unit) {
                $this->deny('Unexpected leadership unit.');
            }
            $service = app(UnitLeadership::class);
            $id = $service->state($target)?->acting_membership_id;
            $targets = [$target];
            if ($id !== null) {
                $membership = $target->memberships()->where('workspace_id', $workspace)->whereKey($id)->useWritePdo()->first();
                if (! $membership instanceof Membership) {
                    $this->deny('Invalid acting membership.');
                }
                $targets[] = $membership;
                $user = $service->user($membership);
                if ($user !== null) {
                    $targets[] = $this->targetUser($live, $user, $workspace);
                }
            }
            $this->policy($live, 'units.clear_acting_head', $targets);
            $service->clearActingHead($target, $live);
        });
    }

    private function structureRepository(string $resource): UnitTypeRepository|UnitRepository|PositionRepository|MembershipRepository
    {
        if (! config('kinship.organization.enabled', false)) {
            $this->deny('Organization support is disabled.');
        }

        return match ($resource) {
            'unit_types' => app(UnitTypeRepository::class), 'units' => app(UnitRepository::class),
            'positions' => app(PositionRepository::class), 'memberships' => app(MembershipRepository::class),
            default => $this->deny('Unknown organization resource.'),
        };
    }

    private function liveStructure(string $resource, StructureModel $model, string $workspace, Model $actor): StructureModel
    {
        $query = $this->structureRepository($resource)->query();
        $class = get_class($query->getModel());
        if (! $model instanceof $class || ! $model->exists || $model->getConnection() !== $actor->getConnection()
            || $query->getModel()->getConnection() !== $actor->getConnection()) {
            $this->deny('Invalid organization resource or connection.');
        }
        $live = $query->where('workspace_id', $workspace)->whereKey($model->getKey())->lockForUpdate()->first();
        if (! $live instanceof $class) {
            $this->deny('Unknown or foreign organization resource.');
        }

        return $live;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function structureAttributes(array $attributes, bool $create): array
    {
        if (array_diff(array_keys($attributes), ['name', 'slug', 'description']) !== []
            || ($create && (! isset($attributes['name'], $attributes['slug'])))) {
            $this->deny('Invalid organization attributes.');
        }
        foreach (['name', 'slug'] as $field) {
            if (array_key_exists($field, $attributes) && (! is_string($attributes[$field]) || trim($attributes[$field]) === '' || strlen($attributes[$field]) > 191)) {
                $this->deny('Invalid organization name or slug.');
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createStructure(Model $actor, string $resource, array $attributes, ?StructureModel $related = null, ?Unit $parent = null): StructureModel
    {
        return $this->run($actor, $resource.'.create', function (Model $live, AuthorizationContext $context, string $workspace) use ($resource, $attributes, $related, $parent): StructureModel {
            $repo = $this->structureRepository($resource);
            if ($repo->query()->getModel()->getConnection() !== $live->getConnection()) {
                $this->deny('Organization writes require a shared connection.');
            }
            $attrs = $this->structureAttributes($attributes, true);
            $targets = [];
            if ($resource === 'units') {
                $type = $this->liveStructure('unit_types', $related, $workspace, $live);
                $targets[] = $type;
                $attrs['unit_type_id'] = $type->getKey();
                $parent = $parent === null ? null : $this->liveStructure('units', $parent, $workspace, $live);
                if ($parent !== null) {
                    $targets[] = $parent;
                }
                $attrs['parent_id'] = $parent?->getKey();
            } elseif ($resource === 'positions') {
                $unit = $this->liveStructure('units', $related, $workspace, $live);
                $targets[] = $unit;
                $attrs['unit_id'] = $unit->getKey();
            }
            $this->policy($live, $resource.'.create', $targets, $attrs);
            $model = $repo->create($attrs + ['workspace_id' => $workspace]);
            $this->record($model, $workspace, $resource.'.create', $live, $targets, ['after' => $attrs]);

            return $model;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeStructure(Model $actor, string $resource, StructureModel $model, string $verb, array $attributes = [], ?Unit $parent = null): StructureModel
    {
        $action = $resource.'.'.$verb;

        return $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($resource, $model, $verb, $attributes, $parent, $action): StructureModel {
            $target = $this->liveStructure($resource, $model, $workspace, $live);
            $repo = $this->structureRepository($resource);
            $attrs = $this->structureAttributes($attributes, false);
            $targets = [$target];
            if ($verb === 'move') {
                $parent = $parent === null ? null : $this->liveStructure('units', $parent, $workspace, $live);
                if ($parent !== null) {
                    $targets[] = $parent;
                }
                $attrs['parent_id'] = $parent?->getKey();
                // Conservative: moving a subtree can change grants of unrelated users.
                // Require a detached workspace hierarchy before changing scope expansion.
                foreach (['role_assignments', ...(PositionAuthority::enabled() ? ['position_role'] : [])] as $table) {
                    if ($live->getConnection()->table(config('kinship.tables.'.$table, $table))->where($table === 'role_assignments' ? $this->workspaces->roleForeignKey() : 'workspace_id', $workspace)->where('include_descendants', true)->exists()) {
                        $this->deny('Remove descendant grants before managed unit moves.');
                    }
                }
            }
            if ($verb === 'delete') {
                $links = match ($resource) {
                    'unit_types' => [['units', 'unit_type_id']],
                    'units' => [['units', 'parent_id'], ['positions', 'unit_id'], ['memberships', 'unit_id'], ['role_assignments', 'unit_id'], ['delegations', 'unit_id'], ['permission_restrictions', 'unit_id']],
                    'positions' => [['memberships', 'position_id'], ['position_role', 'position_id'], ['unit_leadership', 'head_position_id']],
                    default => $this->deny('Unknown organization resource.'),
                };
                $this->assertNoLinks($target, $links);
            }
            $this->policy($live, $action, $targets, $attrs);
            $before = $target->getAttributes();
            if ($verb === 'delete') {
                if (! $repo->delete($target)) {
                    $this->deny('Organization deletion rejected.');
                }
            } else {
                $repo->update($target, $attrs);
            }
            $this->record($target, $workspace, $action, $live, array_slice($targets, 1), ['before' => $before, 'after' => $verb === 'delete' ? [] : $target->getAttributes()]);

            return $target;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createMembership(Model $actor, Model $subject, Unit $unit, ?Position $position = null, array $attributes = []): Membership
    {
        return $this->run($actor, 'memberships.create', function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($subject, $unit, $position, $attributes): Membership {
            $user = $this->targetUser($live, $subject, $workspace);
            $unit = $this->liveStructure('units', $unit, $workspace, $live);
            $position = $position === null ? null : $this->liveStructure('positions', $position, $workspace, $live);
            if ($position !== null && ! $position instanceof Position) {
                $this->deny('Unexpected position model.');
            }
            if ($position !== null && (string) $position->unit_id !== (string) $unit->getKey()) {
                $this->deny('Position does not belong to the unit.');
            }
            $this->assertAppointmentAuthority($position, $authority);
            $attrs = $this->membershipAttributes($live, $workspace, $attributes);
            $targets = array_values(array_filter([$user, $unit, $position]));
            $this->policy($live, 'memberships.create', $targets, $attrs);
            $membership = $this->structureRepository('memberships')->create($attrs + ['workspace_id' => $workspace, 'unit_id' => $unit->getKey(), 'position_id' => $position?->getKey(), config('kinship.columns.user_foreign_key', 'user_id') => $user->getKey()]);
            $this->record($membership, $workspace, 'memberships.create', $live, $targets, ['after' => $membership->getAttributes()]);

            return $membership;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateMembership(Model $actor, Membership $membership, array $attributes): Membership
    {
        return $this->changeMembership($actor, $membership, 'update', $attributes);
    }

    public function deleteMembership(Model $actor, Membership $membership): void
    {
        $this->changeMembership($actor, $membership, 'delete', []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeMembership(Model $actor, Membership $membership, string $verb, array $attributes): Membership
    {
        $action = 'memberships.'.$verb;

        return $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace, array $authority) use ($membership, $verb, $attributes, $action): Membership {
            $target = $this->liveStructure('memberships', $membership, $workspace, $live);
            if (! $target instanceof Membership) {
                $this->deny('Unexpected membership model.');
            }
            $user = $target->user()->getQuery()->useWritePdo()->first();
            if (! $user instanceof Model) {
                $this->deny('Unknown membership subject.');
            }
            $user = $this->targetUser($live, $user, $workspace);
            $position = $target->position()->getQuery()->useWritePdo()->first();
            if (($position !== null && ! $position instanceof Position) || ($target->position_id !== null && $position === null)) {
                $this->deny('Unknown membership position.');
            }
            $this->assertAppointmentAuthority($position, $authority);
            $attrs = $this->membershipAttributes($live, $workspace, $attributes);
            $this->policy($live, $action, array_values(array_filter([$target, $user, $position])), $attrs);
            $before = $target->getAttributes();
            $repo = $this->structureRepository('memberships');
            if ($verb === 'delete') {
                $this->assertNoLinks($target, [['memberships', 'reports_to_id'], ['unit_leadership', 'acting_membership_id']]);
                if (! $repo->delete($target)) {
                    $this->deny('Membership deletion rejected.');
                }
            } else {
                $repo->update($target, $attrs);
            }
            $this->record($target, $workspace, $action, $live, [$user], ['before' => $before, 'after' => $verb === 'delete' ? [] : $target->getAttributes()]);

            return $target;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function membershipAttributes(Model $actor, string $workspace, array $attributes): array
    {
        if (array_diff(array_keys($attributes), ['status', 'is_primary', 'starts_at', 'ends_at', 'reports_to_id']) !== []) {
            $this->deny('Membership identity and scope cannot be changed.');
        }
        if (isset($attributes['reports_to_id'])) {
            $supervisor = $this->structureRepository('memberships')->query()->where('workspace_id', $workspace)->whereKey($attributes['reports_to_id'])->lockForUpdate()->first();
            if (! $supervisor instanceof Membership) {
                $this->deny('Unknown or foreign reporting membership.');
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, true>  $authority
     */
    private function assertAppointmentAuthority(?Position $position, array $authority): void
    {
        if ($position !== null && PositionAuthority::enabled()) {
            $this->assertGrantable($position->getAllPermissions()->all(), $authority);
        }
    }

    /** Read only one of the four known organizational collections, never an arbitrary table. */
    /** @return LengthAwarePaginator<int, StructureModel> */
    public function listOrganization(Model $actor, string $resource, int $perPage = 50): LengthAwarePaginator
    {
        if (! in_array($resource, ['unit_types', 'units', 'positions', 'memberships'], true) || $perPage < 1 || $perPage > 200) {
            $this->deny('Invalid organization collection or page size.');
        }

        return $this->run($actor, $resource.'.index', function (Model $live, AuthorizationContext $context, string $workspace) use ($resource, $perPage): LengthAwarePaginator {
            $query = $this->structureRepository($resource)->query();
            if ($query->getModel()->getConnection() !== $live->getConnection()) {
                $this->deny('Organization reads require a shared connection.');
            }
            $this->policy($live, $resource.'.index', []);
            $page = $query->where('workspace_id', $workspace)->useWritePdo()->orderBy('id')->paginate($perPage);
            foreach ($page as $model) {
                $this->policy($live, $resource.'.index', [$model]);
            }

            return $page;
        });
    }

    public function viewOrganization(Model $actor, string $resource, string $uuid): StructureModel
    {
        if (! in_array($resource, ['unit_types', 'units', 'positions', 'memberships'], true) || ! PublicUuid::valid($uuid)) {
            $this->deny('Invalid organization resource.');
        }

        return $this->run($actor, $resource.'.view', function (Model $live, AuthorizationContext $context, string $workspace) use ($resource, $uuid): StructureModel {
            $query = $this->structureRepository($resource)->query();
            if ($query->getModel()->getConnection() !== $live->getConnection()) {
                $this->deny('Organization reads require a shared connection.');
            }
            $model = $query->where('workspace_id', $workspace)->where('uuid', $uuid)->useWritePdo()->first();
            if (! $model instanceof StructureModel || $model->uuid !== $uuid) {
                $this->deny('Unknown or foreign organization resource.');
            }
            $this->policy($live, $resource.'.view', [$model]);

            return $model;
        });
    }

    /**
     * Workspace-wide audit reader. A host policy may additionally reject the collection or individual rows.
     *
     * @return LengthAwarePaginator<int, Activity>
     */
    public function listActivities(Model $actor, int $perPage = 50, ?string $reference = null): LengthAwarePaginator
    {
        return $this->readActivities($actor, 'activities.index', $perPage, $reference);
    }

    /**
     * Export in bounded pages, with a separate permission; serialize approved fields in the host.
     *
     * @return LengthAwarePaginator<int, Activity>
     */
    public function exportActivities(Model $actor, int $perPage = 100, ?string $reference = null): LengthAwarePaginator
    {
        return $this->readActivities($actor, 'activities.export', $perPage, $reference);
    }

    /** @return LengthAwarePaginator<int, Activity> */
    private function readActivities(Model $actor, string $action, int $perPage, ?string $reference): LengthAwarePaginator
    {
        return $this->run($actor, $action, function (Model $live, AuthorizationContext $context, string $workspace) use ($action, $perPage, $reference): LengthAwarePaginator {
            if (! AuditLog::persistenceEnabled() || $perPage < 1 || $perPage > 200) {
                $this->deny('Activity storage disabled or invalid page size.');
            }
            $repo = app(ActivityRepository::class);
            if ($repo->query()->getModel()->getConnection() !== $live->getConnection()) {
                $this->deny('Activity reads require a shared connection.');
            }
            $this->policy($live, $action, [], ['reference' => $reference]);
            $query = $reference === null ? $repo->forWorkspace($workspace)->orderByDesc('id') : $repo->timeline($workspace, $reference);
            $page = $query->useWritePdo()->paginate($perPage);
            foreach ($page as $activity) {
                $this->policy($live, $action, [$activity]);
            }

            return $page;
        });
    }

    public function viewActivity(Model $actor, string $uuid): Activity
    {
        return $this->run($actor, 'activities.view', function (Model $live, AuthorizationContext $context, string $workspace) use ($uuid): Activity {
            if (! AuditLog::persistenceEnabled() || ! PublicUuid::valid($uuid)) {
                $this->deny('Invalid or disabled activity lookup.');
            }
            $repo = app(ActivityRepository::class);
            if ($repo->query()->getModel()->getConnection() !== $live->getConnection()) {
                $this->deny('Activity reads require a shared connection.');
            }
            $activity = $repo->forWorkspace($workspace)->where('uuid', $uuid)->useWritePdo()->first();
            if (! $activity instanceof Activity) {
                $this->deny('Unknown or foreign activity.');
            }
            $this->policy($live, 'activities.view', [$activity]);

            return $activity;
        });
    }
}
