<?php

namespace Tetranyble\Kinship\Audit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Models\Activity;
use Tetranyble\Kinship\Repositories\Eloquents\ActivityRepository;
use Tetranyble\Kinship\Support\KinshipModels;

/** Trusted application service. Does not authorize reads or infer actor identity. */
final class AuditLog
{
    public static function enabled(): bool
    {
        return self::persistenceEnabled() || self::eventsEnabled();
    }

    public static function persistenceEnabled(): bool
    {
        return (bool) config('kinship.audit.enabled', false)
            && (bool) config('kinship.audit.persist', true);
    }

    public static function eventsEnabled(): bool
    {
        return (bool) config('kinship.audit.enabled', false)
            && (bool) config('kinship.audit.dispatch_events', true);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $meta
     */
    public function record(Model $subject, ?string $workspace, string $type, ?Model $actor = null,
        ?string $description = null, array $changes = [], array $meta = [], int|string|null $unitId = null,
        string $outcome = 'success'): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        if (! in_array($outcome, ['success', 'allowed', 'denied'], true) || $type === '') {
            throw new InvalidArgumentException('Invalid Kinship audit event.');
        }
        $persist = self::persistenceEnabled();
        $dispatch = self::eventsEnabled();
        $delivery = config('kinship.audit.delivery', 'immediate');
        if ($dispatch && ! in_array($delivery, ['immediate', 'outbox'], true)) {
            throw new InvalidArgumentException('Invalid Kinship audit delivery mode.');
        }
        $durable = $dispatch && $delivery === 'outbox';
        $db = $subject->getConnection();
        if (($persist || $durable) && ($db !== $this->connection() || ($actor !== null && $actor->getConnection() !== $db))) {
            throw new RuntimeException('Kinship audit writes require the same database connection as the subject and actor.');
        }
        $workspace = ResourceReference::storageWorkspace($workspace);
        $reference = ResourceReference::for($subject, $workspace);
        if ($actor !== null && ((! is_int($actor->getKey()) && ! is_string($actor->getKey()))
            || (string) $actor->getKey() === '' || $actor->getMorphClass() === '')) {
            throw new InvalidArgumentException('Kinship requires a complete activity actor identity.');
        }
        $uuid = (string) Str::ulid();
        // Snapshot JSON-compatible values now, not live Eloquent models at commit time.
        $changesJson = json_encode($changes, JSON_THROW_ON_ERROR);
        $metaJson = json_encode($meta, JSON_THROW_ON_ERROR);
        $event = new ActivityOccurred(
            uuid: $uuid,
            workspaceId: $workspace,
            reference: $reference,
            subjectType: $subject->getMorphClass(),
            subjectId: (string) $subject->getKey(),
            unitId: $unitId === null ? null : (string) $unitId,
            type: $type,
            outcome: $outcome,
            description: $description,
            changes: json_decode($changesJson, true, 512, JSON_THROW_ON_ERROR),
            meta: json_decode($metaJson, true, 512, JSON_THROW_ON_ERROR),
            occurredAt: now()->utc()->format('Y-m-d H:i:s.u'),
            persisted: $persist,
            actorId: $actor === null ? null : (string) $actor->getKey(),
            actorType: $actor?->getMorphClass(),
        );

        if ($durable) {
            // Atomic even when record() is called outside an application transaction.
            $db->transaction(function () use ($persist, $event, $db): void {
                if ($persist) {
                    app(ActivityRepository::class)->append($event, $db);
                }
                app(ActivityOutbox::class)->enqueue($event, $db);
            });

            return $uuid;
        }

        if ($persist) {
            app(ActivityRepository::class)->append($event, $db);
        }

        if ($dispatch) {
            $dispatcher = app(Dispatcher::class);
            $emit = static function () use ($dispatcher, $event): void {
                $dispatcher->dispatch($event);
            };
            // Use the subject's connection, not an unrelated default connection.
            if ($db->transactionLevel() > 0) {
                $db->afterCommit($emit);
            } else {
                $emit();
            }
        }

        return $uuid;
    }

    /** The caller MUST authorize access to the target resource before using this query.
     * @return Builder<Activity>
     */
    public function timeline(?string $workspace, string $reference): Builder
    {
        if (! (bool) config('kinship.audit.enabled', false) || $workspace === '' || ! ResourceReference::valid($reference)) {
            throw new InvalidArgumentException('Invalid or disabled Kinship audit timeline.');
        }

        return app(ActivityRepository::class)->timeline($workspace, $reference);
    }

    private function connection(): Connection
    {
        $class = KinshipModels::role();

        return (new $class)->getConnection();
    }
}
