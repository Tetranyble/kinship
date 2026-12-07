<?php

namespace Tetranyble\Kinship\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;
use Tetranyble\Kinship\Audit\AuditLog;
use Tetranyble\Kinship\Contracts\Auditable;

/** Opt-in model event tracking. Use a host transaction for atomic model/audit writes. */
trait LogsAuditChanges
{
    use HasAuditTimeline;

    /** @return list<string> Explicit allowlist; never log all attributes by default. */
    abstract public function auditAttributes(): array;

    public static function bootLogsAuditChanges(): void
    {
        if (! in_array(Auditable::class, class_implements(static::class), true)) {
            throw new LogicException(static::class.' must implement '.Auditable::class.' when using LogsAuditChanges.');
        }

        $requireTransaction = static function (Model $model): void {
            if (AuditLog::eventsEnabled() && config('kinship.audit.delivery', 'immediate') === 'outbox'
                && $model->getConnection()->transactionLevel() === 0) {
                throw new LogicException('Durable model auditing requires an outer transaction before saving or deleting.');
            }
        };
        static::saving($requireTransaction);
        static::deleting($requireTransaction);

        static::created(function (self $model): void {
            if (AuditLog::enabled()) {
                $model->recordModelAudit('created', [], $model->getAttributes());
            }
        });
        static::updated(function (self $model): void {
            if (AuditLog::enabled()) {
                $changed = $model->getChanges();
                $model->recordModelAudit('updated', array_intersect_key($model->getRawOriginal(), $changed), $changed);
            }
        });
        static::deleted(function (self $model): void {
            if (AuditLog::enabled()) {
                $model->recordModelAudit('deleted', $model->getAttributes(), []);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $before
     */
    private function recordModelAudit(string $event, array $before, array $after): void
    {
        $fields = array_fill_keys($this->auditAttributes(), true);
        $before = array_intersect_key($before, $fields);
        $after = array_intersect_key($after, $fields);
        if ($event === 'updated' && $before === $after) {
            return;
        }
        $this->recordActivity('model.'.$event,
            changes: ['before' => $before, 'after' => $after]);
    }
}
