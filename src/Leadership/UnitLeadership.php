<?php

namespace Tetranyble\Kinship\Leadership;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use RuntimeException;
use stdClass;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Models\Membership;
use Tetranyble\Kinship\Models\Position;
use Tetranyble\Kinship\Models\Unit;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\UtcTimestamp;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/** Trusted unit leadership storage and live resolution. Never supplies authorization grants. */
final class UnitLeadership
{
    public function lockUnit(Unit $unit): Unit
    {
        if (! config('kinship.organization.enabled', false) || ! $unit->exists) {
            throw new RuntimeException('Kinship leadership requires a persisted organization unit.');
        }
        $live = $unit->newQuery()->whereKey($unit->getKey())->where('workspace_id', $unit->workspace_id)->lockForUpdate()->firstOrFail();

        if (! $live instanceof Unit) {
            throw new RuntimeException('Invalid leadership unit.');
        }

        return $live;
    }

    private function rows(Unit $unit): Builder
    {
        return $unit->getConnection()->table((string) config('kinship.tables.unit_leadership', 'unit_leadership'))
            ->where('unit_id', $unit->getKey())->where('workspace_id', $unit->workspace_id)->useWritePdo();
    }

    public function state(Unit $unit, bool $lock = false): ?stdClass
    {
        if (! $unit->exists || ! config('kinship.organization.enabled', false)) {
            return null;
        }

        return $lock ? $this->rows($unit)->lockForUpdate()->first() : $this->rows($unit)->first();
    }

    public function headPosition(Unit $unit): ?Position
    {
        $id = $this->state($unit)?->head_position_id;

        $position = $id === null ? null : $unit->positions()->where('workspace_id', $unit->workspace_id)->useWritePdo()->whereKey($id)->first();

        return $position instanceof Position ? $position : null;
    }

    public function headMembership(Unit $unit): ?Membership
    {
        $position = $this->headPosition($unit);
        if ($position === null) {
            return null;
        }
        $matches = $this->activeMemberships($unit)->where('position_id', $position->getKey())
            ->useWritePdo()->limit(2)->get();
        if ($matches->count() !== 1) {
            return null; // Ambiguous/corrupt leadership must not select an arbitrary employee.
        }
        $membership = $matches->first();

        return $membership instanceof Membership && $this->user($membership) !== null ? $membership : null;
    }

    public function actingHeadMembership(Unit $unit): ?Membership
    {
        $row = $this->state($unit);
        $now = UtcTimestamp::storage(now());
        if ($row === null || $row->acting_membership_id === null || $row->acting_starts_at === null || $row->acting_ends_at === null
            || $row->acting_starts_at > $now || $row->acting_ends_at <= $now) {
            return null;
        }
        $membership = $this->activeMemberships($unit)->whereKey($row->acting_membership_id)
            ->useWritePdo()->first();

        return $membership instanceof Membership && $this->user($membership) !== null ? $membership : null;
    }

    public function user(?Membership $membership): ?Model
    {
        if ($membership === null) {
            return null;
        }
        $user = $membership->user()->getQuery()->useWritePdo()->first();
        if (! $user instanceof Model || $user->getConnection() !== $membership->getConnection()
            || app(AuthorizationContextResolver::class)->resolve($user)->workspaceScope(app(WorkspaceConfiguration::class)) !== $membership->workspace_id) {
            return null;
        }

        return $user;
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Membership> */
    private function activeMemberships(Unit $unit): \Illuminate\Database\Eloquent\Builder
    {
        $at = UtcTimestamp::storage(now());

        return Membership::query()->where('workspace_id', $unit->workspace_id)->where('unit_id', $unit->getKey())
            ->where('status', 'active')->where('starts_at', '<=', $at)
            ->where(function (\Illuminate\Database\Eloquent\Builder $query) use ($at): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', $at);
            });
    }

    /** Called with the unit row locked, also after normal membership writes. */
    public function assertAppointments(Unit $unit, int|string|null $positionId = null): void
    {
        $positionId ??= $this->state($unit, true)?->head_position_id;
        if ($positionId === null) {
            return;
        }
        $intervals = $unit->getConnection()->table((new Membership)->getTable())->useWritePdo()
            ->where('workspace_id', $unit->workspace_id)->where('unit_id', $unit->getKey())->where('position_id', $positionId)
            ->where('status', 'active')->where(function (Builder $query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', UtcTimestamp::storage(now()));
            })->orderBy('starts_at')->orderBy('id')->lockForUpdate()->get(['starts_at', 'ends_at']);
        HeadIntervals::assertDisjoint($intervals);
    }

    public function setHeadPosition(Unit $unit, ?Position $position, ?Model $actor = null): void
    {
        $unit->getConnection()->transaction(function () use ($unit, $position, $actor): void {
            PositionAuthority::lock($unit->getConnection());
            $live = $this->lockUnit($unit);
            if ($position !== null) {
                if (! $position->exists || $position->getConnection() !== $live->getConnection()
                    || ! ($live->positions()->where('workspace_id', $live->workspace_id)->whereKey($position->getKey())->lockForUpdate()->first() instanceof Position)) {
                    throw new RuntimeException('Head position must belong to the same unit and workspace.');
                }
                $this->assertAppointments($live, $position->getKey());
            }
            $this->write($live, ['head_position_id' => $position?->getKey()], 'unit.leadership.designated', $actor);
        });
    }

    public function appointActingHead(Unit $unit, Model $user, DateTimeInterface $startsAt, DateTimeInterface $expiresAt, ?Model $actor = null): void
    {
        $unit->getConnection()->transaction(function () use ($unit, $user, $startsAt, $expiresAt, $actor): void {
            PositionAuthority::lock($unit->getConnection());
            $live = $this->lockUnit($unit);
            $start = UtcTimestamp::storage($startsAt);
            $end = UtcTimestamp::storage($expiresAt);
            $now = UtcTimestamp::storage(now());
            $row = $this->state($live, true);
            if ($start >= $end || $end <= $now || ($row !== null && $row->acting_membership_id !== null && $row->acting_ends_at > $now)) {
                throw new RuntimeException('Invalid acting interval or an acting appointment already exists; clear it explicitly first.');
            }
            $class = KinshipModels::user();
            if (! $user instanceof $class || ! $user->exists || $user->getConnection() !== $live->getConnection()
                || app(AuthorizationContextResolver::class)->resolve($user)->workspaceScope(app(WorkspaceConfiguration::class)) !== $live->workspace_id) {
                throw new RuntimeException('Acting head must be a persisted user in the unit workspace.');
            }
            $query = $live->memberships()->getQuery();
            $matches = $query->where('workspace_id', $live->workspace_id)->where('status', 'active')
                ->where((string) config('kinship.columns.user_foreign_key', 'user_id'), $user->getKey())
                ->where('starts_at', '<=', $start)->where(function ($query) use ($end): void {
                    $query->whereNull('ends_at')->orWhere('ends_at', '>=', $end);
                })->useWritePdo()->orderBy('id')->lockForUpdate()->limit(2)->get();
            $membership = $matches->first();
            $member = $membership instanceof Membership ? $this->user($membership) : null;
            if ($matches->count() !== 1 || ! $member instanceof Model || ! $member->is($user)
                || $member->getConnection() !== $user->getConnection()) {
                throw new RuntimeException('Acting head requires one matching membership covering the entire appointment.');
            }
            $this->write($live, ['acting_membership_id' => $membership->getKey(), 'acting_starts_at' => $start, 'acting_ends_at' => $end], 'unit.leadership.acting_appointed', $actor);
        });
    }

    public function clearActingHead(Unit $unit, ?Model $actor = null): void
    {
        $unit->getConnection()->transaction(function () use ($unit, $actor): void {
            PositionAuthority::lock($unit->getConnection());
            $this->write($this->lockUnit($unit), ['acting_membership_id' => null, 'acting_starts_at' => null, 'acting_ends_at' => null], 'unit.leadership.acting_cleared', $actor);
        });
    }

    /** Called after a successful membership write, with its unit locked. */
    public function membershipChanged(Unit $unit, Membership $membership, string $operation): void
    {
        if (! AuditLog::enabled()) {
            return;
        }
        $row = $this->state($unit, true);
        if ($row === null || ! (($row->head_position_id !== null && (string) $row->head_position_id === (string) $membership->position_id)
            || ($row->acting_membership_id !== null && (string) $row->acting_membership_id === (string) $membership->getKey()))) {
            return;
        }
        app(AuditLog::class)->record($unit, $unit->workspace_id, 'unit.leadership.membership_'.$operation,
            changes: ['membership_uuid' => $membership->uuid, 'status' => $membership->status,
                'starts_at' => $membership->getAttributes()['starts_at'] ?? null, 'ends_at' => $membership->getAttributes()['ends_at'] ?? null],
            unitId: $unit->getKey());
    }

    /** @param array<string, mixed> $attributes */
    private function write(Unit $unit, array $attributes, string $event, ?Model $actor): void
    {
        $before = $this->state($unit, true);
        if ($before === null) {
            $unit->getConnection()->table((string) config('kinship.tables.unit_leadership', 'unit_leadership'))->insert($attributes + [
                'unit_id' => $unit->getKey(), 'workspace_id' => $unit->workspace_id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $this->rows($unit)->update($attributes + ['updated_at' => now()]);
        }
        if (AuditLog::enabled()) {
            app(AuditLog::class)->record($unit, $unit->workspace_id, $event, $actor, changes: ['before' => (array) $before, 'after' => (array) $this->state($unit, true)], unitId: $unit->getKey());
        }
    }
}
