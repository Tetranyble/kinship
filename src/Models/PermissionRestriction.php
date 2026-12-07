<?php

namespace Tetranyble\Kinship\Models;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tetranyble\Kinship\Cache\PermissionCacheInvalidator;
use Tetranyble\Kinship\Contracts\AuthorizationContextResolver;
use Tetranyble\Kinship\Database\Factories\PermissionRestrictionFactory;
use Tetranyble\Kinship\Events\DispatchAfterCommit;
use Tetranyble\Kinship\Events\PermissionRestrictionChanged;
use Tetranyble\Kinship\Positions\PositionAuthority;
use Tetranyble\Kinship\Support\KinshipModels;
use Tetranyble\Kinship\Support\UtcTimestamp;
use Tetranyble\Kinship\Support\WorkspaceConfiguration;

/**
 * Trusted provisioning model. The interval is inclusive start, exclusive expiry.
 *
 * @property int|string|null $unit_id
 * @property Carbon|null $starts_at
 * @property Carbon|null $expires_at
 */
class PermissionRestriction extends StructureModel
{
    /** @use HasFactory<PermissionRestrictionFactory> */
    use HasFactory;

    protected static function newFactory(): PermissionRestrictionFactory
    {
        return PermissionRestrictionFactory::new();
    }

    protected $fillable = ['workspace_id', 'unit_id', 'starts_at', 'expires_at', 'reason'];

    /**
     * @var array<string, mixed>
     */
    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime'];

    public function setStartsAtAttribute(mixed $value): void
    {
        $this->attributes['starts_at'] = UtcTimestamp::storage($value);
    }

    public function getStartsAtAttribute(mixed $value): ?Carbon
    {
        return UtcTimestamp::date($value);
    }

    public function setExpiresAtAttribute(mixed $value): void
    {
        $this->attributes['expires_at'] = UtcTimestamp::storage($value);
    }

    public function getExpiresAtAttribute(mixed $value): ?Carbon
    {
        return UtcTimestamp::date($value);
    }

    public function getTable(): string
    {
        return (string) config('kinship.tables.permission_restrictions', 'permission_restrictions');
    }

    public function getFillable(): array
    {
        return array_values(array_unique([...parent::getFillable(), self::userColumn(), self::permissionColumn()]));
    }

    public static function userColumn(): string
    {
        return (string) config('kinship.columns.user_foreign_key', 'user_id');
    }

    public static function permissionColumn(): string
    {
        return (string) config('kinship.columns.permission_foreign_key', 'permission_id');
    }

    protected function validateStructure(): void
    {
        if (! config('kinship.organization.position_authorization', false)) {
            throw new RuntimeException('Kinship position authorization is disabled.');
        }
        if ($this->exists && $this->isDirty([self::userColumn(), self::permissionColumn(), 'unit_id'])) {
            throw new RuntimeException('Restriction identity is immutable; lift and create a new restriction.');
        }
        $userClass = KinshipModels::user();
        $permissionClass = KinshipModels::permission();
        $user = $userClass::query()->useWritePdo()->find($this->getAttribute(self::userColumn()));
        $permission = $permissionClass::query()->useWritePdo()->find($this->getAttribute(self::permissionColumn()));
        if (! $user instanceof Model || ! $permission instanceof Model || $user->getConnection() !== $this->getConnection()
            || $permission->getConnection() !== $this->getConnection()
            || app(AuthorizationContextResolver::class)->resolve($user)->workspaceScope(app(WorkspaceConfiguration::class)) !== (string) $this->workspace_id) {
            throw new RuntimeException('Restriction requires live user and permission in the selected workspace.');
        }
        if ($this->unit_id !== null) {
            $this->relatedInScope(Unit::class, $this->unit_id);
        }
        $start = $this->getAttributes()['starts_at'] ?? now()->utc()->format('Y-m-d H:i:s');
        $end = $this->getAttributes()['expires_at'] ?? null;
        foreach ([$start, $end] as $value) {
            if ($value === null) {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
            if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $value) {
                throw new RuntimeException('Restriction timestamps must be UTC seconds.');
            }
        }
        $this->starts_at = $start;
        if ($end !== null && $end <= $start) {
            throw new RuntimeException('Restriction expiry must follow its start.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $options
     */
    public function save(array $options = [])
    {
        return $this->getConnection()->transaction(function () use ($options) {
            PositionAuthority::lock($this->getConnection());
            $class = KinshipModels::user();
            $user = $class::query()->whereKey($this->getAttribute(self::userColumn()))->lockForUpdate()->firstOrFail();
            if ($user->getConnection() !== $this->getConnection()) {
                throw new RuntimeException('Restriction requires a shared connection.');
            }
            $changingWindow = $this->exists && $this->isDirty(['starts_at', 'expires_at']);
            if (! parent::save($options)) {
                return false;
            }
            if ($changingWindow) {
                PositionAuthority::assertCompatible($this->getConnection(), $this->workspace_id, [$user->getKey()]);
            }

            return true;
        });
    }

    public function delete()
    {
        return $this->getConnection()->transaction(function () {
            PositionAuthority::lock($this->getConnection());
            $deleted = parent::delete();
            if ($deleted && PositionAuthority::enabled()) {
                PositionAuthority::assertCompatible($this->getConnection(), $this->workspace_id, [$this->getAttribute(self::userColumn())]);
            }

            return $deleted;
        });
    }

    /**
     * @return BelongsTo<Model&Authenticatable, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(KinshipModels::user(), self::userColumn());
    }

    /**
     * @return BelongsTo<Permission, $this>
     */
    public function permission(): BelongsTo
    {
        return $this->belongsTo(KinshipModels::permission(), self::permissionColumn());
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    protected static function booted(): void
    {
        parent::booted();
        static::created(fn (self $model) => $model->changed('created'));
        static::updated(fn (self $model) => $model->changed('updated'));
        static::deleted(fn (self $model) => $model->changed('lifted'));
    }

    private function changed(string $operation): void
    {
        app(PermissionCacheInvalidator::class)->invalidateScope((string) $this->workspace_id);
        DispatchAfterCommit::event($this->getConnection(), new PermissionRestrictionChanged(
            $this->uuid, (string) $this->workspace_id, $this->getAttribute(self::userColumn()),
            $this->getAttribute(self::permissionColumn()), $this->unit_id, $operation,
            $this->getAttributes()['starts_at'],
            $this->getAttributes()['expires_at'] ?? null,
        ));
    }
}
