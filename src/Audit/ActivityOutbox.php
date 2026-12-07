<?php

namespace Tetranyble\Kinship\Audit;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use RuntimeException;
use Tetranyble\Kinship\Events\ActivityOccurred;
use Tetranyble\Kinship\Support\KinshipModels;
use Throwable;

/** Durable at-least-once delivery. No external listener runs inside the claim transaction. */
final class ActivityOutbox
{
    public static function enabled(): bool
    {
        return AuditLog::eventsEnabled() && config('kinship.audit.delivery', 'immediate') === 'outbox';
    }

    public function connection(): Connection
    {
        return (new (KinshipModels::role()))->getConnection();
    }

    private function query(Connection $db): Builder
    {
        return $db->table((string) config('kinship.tables.activity_outbox', 'activity_outbox'));
    }

    public function enqueue(ActivityOccurred $event, Connection $db): void
    {
        if ($db !== $this->connection() || $db->transactionLevel() < 1) {
            throw new RuntimeException('Activity outbox requires the shared transaction.');
        }
        $this->query($db)->insert([
            'uuid' => $event->uuid,
            'payload' => json_encode($event->toArray() + ['persisted' => $event->persisted], JSON_THROW_ON_ERROR),
            'available_at' => self::timestamp(),
            'created_at' => self::timestamp(),
        ]);
    }

    /** Claim one due event, atomically. Lease expiry permits crash recovery. */
    public function claim(int $leaseSeconds = 300): ?object
    {
        if ($leaseSeconds < 1) {
            throw new RuntimeException('Outbox lease must be positive.');
        }
        $db = $this->connection();
        if ($db->transactionLevel() !== 0) {
            throw new RuntimeException('Outbox worker must own its transaction.');
        }

        return $db->transaction(function () use ($db, $leaseSeconds): ?object {
            $now = self::timestamp();
            $eligible = $this->query($db)->whereNull('delivered_at')->where('available_at', '<=', $now)
                ->where(function (Builder $q) use ($now): void {
                    $q->whereNull('leased_until')->orWhere('leased_until', '<=', $now);
                });
            $row = (clone $eligible)->orderBy('id')->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $token = (string) Str::uuid();
            $updated = $eligible->where('id', $row->id)->update([
                'lease_token' => $token,
                'leased_until' => now()->utc()->addSeconds($leaseSeconds)->format('Y-m-d H:i:s.u'),
                'attempts' => (int) $row->attempts + 1,
            ]);
            if ($updated !== 1) {
                return null;
            }
            $row->lease_token = $token;
            $row->attempts = (int) $row->attempts + 1;

            return $row;
        }, 3);
    }

    /** A stale worker cannot acknowledge or release a newly leased event. */
    private function owned(object $row): Builder
    {
        return $this->query($this->connection())->where('id', $row->id)->where('lease_token', $row->lease_token)->whereNull('delivered_at');
    }

    public function acknowledge(object $row): bool
    {
        return $this->owned($row)->update(['delivered_at' => self::timestamp(), 'leased_until' => null, 'lease_token' => null]) === 1;
    }

    public function retry(object $row): bool
    {
        $delay = min(3600, 2 ** min(11, (int) $row->attempts));

        return $this->owned($row)->update(['available_at' => now()->utc()->addSeconds($delay)->format('Y-m-d H:i:s.u'), 'lease_token' => null, 'leased_until' => null]) === 1;
    }

    public static function decode(string $payload): ActivityOccurred
    {
        $p = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);

        return new ActivityOccurred(uuid: $p['uuid'], workspaceId: $p['workspace_id'], reference: $p['reference'], subjectType: $p['subject_type'], subjectId: $p['subject_id'], unitId: $p['unit_id'], type: $p['type'], outcome: $p['outcome'], description: $p['description'], changes: $p['changes'], meta: $p['meta'], occurredAt: $p['occurred_at'], persisted: $p['persisted'], actorId: $p['actor_id'], actorType: $p['actor_type']);
    }

    /**
     * Return counts for monitoring. Retain delivered rows until host retention policy removes them.
     *
     * @return array{delivered:int,failed:int,lost_lease:int}
     */
    public function drain(int $limit = 100, int $leaseSeconds = 300): array
    {
        if ($limit < 1 || $leaseSeconds < 1) {
            throw new RuntimeException('Outbox limit and lease must be positive.');
        }
        $counts = ['delivered' => 0, 'failed' => 0, 'lost_lease' => 0];
        for ($i = 0; $i < $limit; $i++) {
            $row = $this->claim($leaseSeconds);
            if ($row === null) {
                break;
            }
            try {
                // Delivery to Laravel's dispatcher, not proof that queued consumers finished.
                app(Dispatcher::class)->dispatch(self::decode($row->payload));
            } catch (Throwable $error) {
                if (! $this->retry($row)) {
                    $counts['lost_lease']++;
                }
                $counts['failed']++;
                report($error);

                continue;
            }
            $counts[$this->acknowledge($row) ? 'delivered' : 'lost_lease']++;
        }

        return $counts;
    }

    private static function timestamp(): string
    {
        return now()->utc()->format('Y-m-d H:i:s.u');
    }
}
