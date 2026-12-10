<?php

namespace Tetranyble\Kinship\Models;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Database\Factories\MembershipFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\MembershipAuthorityChanged;
use Tetranyble\Kinship\Leadership\UnitLeadership;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Repositories\Eloquents\PositionRepository;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\UtcTimestamp;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * @property int|string|null $position_id
 * @property int|string $unit_id
 * @property string $status
 */
class Membership extends StructureModel
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected static function newFactory(): MembershipFactory
    {
        return MembershipFactory::new();
    }

    protected $fillable = ['workspace_id', 'unit_id', 'position_id', 'reports_to_id', 'is_primary', 'status', 'starts_at', 'ends_at'];

    protected $attributes = ['status' => 'active'];

    /**
     * @var array<string, mixed>
     */
    protected $casts = ['is_primary' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    public function setStartsAtAttribute(mixed $value): void
    {
        $this->attributes['starts_at'] = UtcTimestamp::storage($value);
    }

    public function getStartsAtAttribute(mixed $value): ?Carbon
    {
        return UtcTimestamp::date($value);
    }

    public function setEndsAtAttribute(mixed $value): void
    {
        $this->attributes['ends_at'] = UtcTimestamp::storage($value);
    }

    public function getEndsAtAttribute(mixed $value): ?Carbon
    {
        return UtcTimestamp::date($value);
    }

    public function getTable(): string
    {
        return (string) config('kinship.tables.memberships', 'memberships');
    }

    public function getFillable(): array
    {
        return array_values(array_unique([...parent::getFillable(), $this->userKey()]));
    }

    protected function validateStructure(): void
    {
        if ($this->exists && $this->isDirty([$this->userKey(), 'unit_id', 'position_id'])) {
            throw new RuntimeException('Kinship membership identity and appointment are immutable. End the membership and create a new one.');
        }
        $this->relatedInScope(Unit::class, $this->getAttribute('unit_id'));
        $positionId = $this->getAttribute('position_id');
        if ($positionId !== null) {
            $position = $this->relatedInScope(Position::class, $positionId);
            if ((string) $position->getAttribute('unit_id') !== (string) $this->getAttribute('unit_id')) {
                throw new RuntimeException('Kinship membership position must belong to its unit.');
            }
        }

        if (! $this->exists || PositionAuthority::enabled()) {
            $userClass = KinshipModels::user();
            $userId = $this->getAttribute($this->userKey());
            $user = is_int($userId) || is_string($userId) ? $userClass::query()->find($userId) : null;
            if (! $user instanceof Model) {
                throw new RuntimeException('Kinship membership requires an existing user.');
            }
            $scope = app(AuthorizationContextResolver::class)->resolve($user)
                ->workspaceScope(app(WorkspaceConfiguration::class));
            if ($scope !== $this->getAttribute('workspace_id')) {
                throw new RuntimeException('Kinship rejected a cross-workspace membership.');
            }
        }

        foreach ($this->walkHierarchy('reports_to_id') as $supervisor) {
            if ((string) $supervisor->getAttribute($this->userKey()) === (string) $this->getAttribute($this->userKey())) {
                throw new RuntimeException('Kinship rejected a self-reporting membership.');
            }
        }

        $status = $this->getAttribute('status');
        if (! in_array($status, ['active', 'suspended', 'ended'], true)) {
            throw new RuntimeException('Invalid Kinship membership status.');
        }
        if ($this->exists && $this->getOriginal('status') === 'ended' && $status !== 'ended') {
            throw new RuntimeException('An ended Kinship membership cannot be reopened.');
        }
        if ($this->getAttribute('starts_at') === null) {
            $this->setAttribute('starts_at', now());
        }
        $start = $this->getAttribute('starts_at');
        $end = $this->getAttribute('ends_at');
        if ($status === 'ended' && $end === null) {
            $end = now();
            $this->setAttribute('ends_at', $end);
        }
        if ($end !== null && ($end < $start || ($end == $start && $status !== 'ended'))) {
            throw new RuntimeException('Kinship membership ends_at must be after starts_at.');
        }
        // NULL, rather than false, allows multiple secondary memberships.
        $this->setAttribute('is_primary', $status === 'active' && $this->getAttribute('is_primary') ? true : null);
    }

    /** @return BelongsTo<Model&Authenticatable, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(KinshipModels::user(), $this->userKey());
    }

    /** @return BelongsTo<Unit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    /** @return BelongsTo<Position, $this> */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    /** @return BelongsTo<Membership, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reports_to_id');
    }

    /** @return HasMany<Membership, $this> */
    public function reports(): HasMany
    {
        return $this->hasMany(self::class, 'reports_to_id');
    }

    /**
     * @param  Builder<Membership>  $query
     * @return Builder<Membership>
     */
    public function scopeActive(Builder $query, ?DateTimeInterface $at = null): Builder
    {
        $at ??= now();

        return $query->where('status', 'active')->where('starts_at', '<=', UtcTimestamp::storage($at))
            ->where(function (Builder $query) use ($at): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', UtcTimestamp::storage($at));
            });
    }

    private function userKey(): string
    {
        return (string) config('kinship.columns.user_foreign_key', 'user_id');
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function save(array $options = [])
    {
        return $this->getConnection()->transaction(function () use ($options) {
            if (PositionAuthority::enabled()) {
                PositionAuthority::lock($this->getConnection());
            }
            $unit = $this->unit()->getQuery()->where('workspace_id', $this->getAttribute('workspace_id') ?? app(WorkspaceConfiguration::class)->globalScopeValue)->lockForUpdate()->first();
            if (! $unit instanceof Unit || $unit->getConnection() !== $this->getConnection()) {
                throw new RuntimeException('Membership requires a persisted unit on the same connection.');
            }
            $creating = ! $this->exists;
            $leadership = app(UnitLeadership::class);
            if (! PositionAuthority::enabled()) {
                if (! parent::save($options)) {
                    return false;
                }
                $leadership->assertAppointments($unit);
                if ($creating || $this->wasChanged(['status', 'starts_at', 'ends_at'])) {
                    $leadership->membershipChanged($unit, $this, $creating ? 'created' : 'updated');
                }

                return true;
            }
            if ($this->position_id !== null) {
                app(PositionRepository::class)->query()->whereKey($this->position_id)->lockForUpdate()->firstOrFail();
            }
            $class = KinshipModels::user();
            $user = $class::query()->whereKey($this->getAttribute($this->userKey()))->lockForUpdate()->firstOrFail();
            if ($user->getConnection() !== $this->getConnection()) {
                throw new RuntimeException('Position membership requires a shared connection.');
            }
            if (! parent::save($options)) {
                return false;
            }
            $leadership->assertAppointments($unit);
            PositionAuthority::assertCompatible($this->getConnection(), $this->workspace_id, [$this->getAttribute($this->userKey())]);
            app(PermissionCacheInvalidator::class)->invalidateScope($this->workspace_id);
            if ($creating || $this->wasChanged(['status', 'starts_at', 'ends_at'])) {
                $this->authorityChanged($creating ? 'created' : 'updated');
                $leadership->membershipChanged($unit, $this, $creating ? 'created' : 'updated');
            }

            return true;
        });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function () {
            if (PositionAuthority::enabled()) {
                PositionAuthority::lock($this->getConnection());
            }
            $unit = $this->unit()->getQuery()->where('workspace_id', $this->workspace_id)->lockForUpdate()->first();
            if (! $unit instanceof Unit || $unit->getConnection() !== $this->getConnection()) {
                throw new RuntimeException('Membership requires a persisted unit on the same connection.');
            }
            $deleted = parent::delete();
            if ($deleted) {
                if (PositionAuthority::enabled()) {
                    app(PermissionCacheInvalidator::class)->invalidateScope($this->workspace_id);
                    $this->authorityChanged('deleted');
                }
                app(UnitLeadership::class)->membershipChanged($unit, $this, 'deleted');
            }

            return $deleted;
        });
    }

    private function authorityChanged(string $operation): void
    {
        DispatchAfterCommit::event($this->getConnection(), new MembershipAuthorityChanged(
            $this->uuid, $this->getAttribute($this->userKey()), $this->unit_id, $this->position_id,
            $this->workspace_id, $this->status, $this->getAttributes()['starts_at'], $this->getAttributes()['ends_at'] ?? null, $operation,
        ));
    }
}
