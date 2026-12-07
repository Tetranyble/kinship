<?php

// Real typed payload reconstruction; lightweight connection doubles, not a Laravel worker integration test.

namespace Illuminate\Database {
    use Illuminate\Database\Query\Builder;

    class Connection
    {
        public int $depth = 0;

        public array $rows = [];

        public function transactionLevel()
        {
            return $this->depth;
        }

        public function table($table)
        {
            return new Builder($this);
        }
    }
}

namespace Illuminate\Database\Query {
    use Illuminate\Database\Connection;

    class Builder
    {
        public function __construct(private Connection $db) {}

        public function insert($row)
        {
            $this->db->rows[] = $row;
        }
    }
}

namespace Tetranyble\Kinship\Support {
    class KinshipModels
    {
        public static function role()
        {
            return Role::class;
        }
    }
    class Role
    {
        public function getConnection()
        {
            return $GLOBALS['db'];
        }
    }
}

namespace {
    require __DIR__.'/../src/Events/ActivityOccurred.php';
    require __DIR__.'/../src/Audit/ActivityOutbox.php';
    use Illuminate\Database\Connection;
    use Tetranyble\Kinship\Audit\ActivityOutbox;
    use Tetranyble\Kinship\Events\ActivityOccurred;

    $db = new Connection;
    function config($key, $default = null)
    {
        return $default;
    }
    function now()
    {
        return new class
        {
            public function utc()
            {
                return new DateTimeImmutable('2026-12-07T00:00:00Z');
            }
        };
    }
    function check($name, $ok)
    {
        if (! $ok) {
            throw new RuntimeException($name);
        } echo "PASS: $name\n";
    }
    $outbox = new ActivityOutbox;
    $event = new ActivityOccurred('01JQY5G4X3V9M8N2B7K6C1D0EF', 'bank', 'kr_'.str_repeat('a', 64), 'request', '42', '10', 'test.created', 'success', 'Example', ['after' => ['status' => 'approved']], ['source' => 'test'], '2026-12-07 00:00:00.000000', true, '4', 'user');
    try {
        $outbox->enqueue($event, $db);
        throw new LogicException('expected failure');
    } catch (RuntimeException $e) {
        check('reject enqueue outside transaction', $db->rows === []);
    }
    $db->depth = 1;
    $other = new Connection;
    $other->depth = 1;
    try {
        $outbox->enqueue($event, $other);
        throw new LogicException('expected failure');
    } catch (RuntimeException $e) {
        check('reject different connection', $other->rows === []);
    }
    $outbox->enqueue($event, $db);
    check('persist durable payload with event UUID', count($db->rows) === 1 && $db->rows[0]['uuid'] === $event->uuid);
    $restored = ActivityOutbox::decode($db->rows[0]['payload']);
    check('exact typed event payload roundtrip', $restored->toArray() === $event->toArray() && $restored->persisted);
    $payload = $event->toArray() + ['persisted' => false];
    $payload['workspace_id'] = null;
    $payload['actor_id'] = null;
    $payload['actor_type'] = null;
    $restored = ActivityOutbox::decode(json_encode($payload));
    check('event-only and nullable identities preserved', ! $restored->persisted && $restored->workspaceId === null && $restored->actorId === null && $restored->actorType === null);
}
