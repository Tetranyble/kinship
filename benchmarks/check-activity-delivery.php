<?php

// Framework doubles exercise the actual service, not Laravel's transaction manager.

namespace Illuminate\Contracts\Events { interface Dispatcher
{
    public function dispatch($event);
} }

namespace Illuminate\Database {
    class Connection
    {
        public array $rows = [];

        public array $callbacks = [];

        public int $depth = 0;

        public function table($name)
        {
            if ($name !== 'activities') {
                throw new \LogicException('unexpected table');
            }

            return $this;
        }

        public function insert($attributes)
        {
            $this->rows[] = $attributes;
        }

        public function transactionLevel()
        {
            return $this->depth;
        }

        public function afterCommit($callback)
        {
            $this->callbacks[] = $callback;
        }

        public function commit()
        {
            $this->depth = 0;
            foreach ($this->callbacks as $callback) {
                $callback();
            } $this->callbacks = [];
        }

        public function rollback()
        {
            $this->depth = 0;
            $this->callbacks = [];
            $this->rows = [];
        }
    }
}

namespace Illuminate\Database\Eloquent {
    class Model
    {
        public function __construct(public $connection = null, public $id = 101) {}

        public function getKey()
        {
            return $this->id;
        }

        public function getMorphClass()
        {
            return static::class;
        }

        public function getConnection()
        {
            return $this->connection ?? $GLOBALS['db'];
        }
    }
    class Builder {}
}

namespace Illuminate\Support { class Str
{
    public static function ulid()
    {
        static $n = 0;

        return str_pad((string) ++$n, 26, '0', STR_PAD_LEFT);
    }
} }

namespace Tetranyble\Kinship\Support {
    use Illuminate\Database\Eloquent\Model;

    class KinshipModels
    {
        public static function role()
        {
            return Model::class;
        }
    } }

namespace Tetranyble\Kinship\Models {
    use Illuminate\Database\Eloquent\Model;

    class Activity extends Model
    {
        public function getTable()
        {
            return 'activities';
        }
    } }

namespace {
    use Illuminate\Contracts\Events\Dispatcher;
    use Illuminate\Database\Connection;
    use Illuminate\Database\Eloquent\Model;
    use Tetranyble\Kinship\Audit\AuditLog;
    use Tetranyble\Kinship\Audit\ResourceReference;
    use Tetranyble\Kinship\Events\ActivityOccurred;
    use Tetranyble\Kinship\Repositories\Eloquents\ActivityRepository;

    foreach (['Audit/ResourceReference', 'Events/ActivityOccurred', 'Repositories/Contracts/Readable', 'Repositories/Contracts/ReadRepository', 'Repositories/Eloquents/ActivityRepository', 'Audit/AuditLog'] as $file) {
        require __DIR__.'/../src/'.$file.'.php';
    }
    $db = new Connection;
    $dispatcher = new class implements Dispatcher
    {
        public array $events = [];

        public function dispatch($event)
        {
            $this->events[] = $event;
        }
    };
    $settings = ['kinship.audit.enabled' => true, 'kinship.audit.persist' => false, 'kinship.audit.dispatch_events' => true];
    function config($key, $default = null)
    {
        return $GLOBALS['settings'][$key] ?? $default;
    }
    function app($class)
    {
        if ($class === ActivityRepository::class) {
            return new $class;
        } if ($class !== Dispatcher::class) {
            throw new LogicException($class);
        }

        return $GLOBALS['dispatcher'];
    }
    function now()
    {
        return new class
        {
            public function utc()
            {
                return new DateTimeImmutable('2026-12-06T00:00:00Z');
            }
        };
    }
    function check($name, $ok)
    {
        if (! $ok) {
            throw new RuntimeException($name);
        } echo "PASS: $name\n";
    }
    $log = new AuditLog;
    $model = new Model;
    $uuid = $log->record($model, 'bank', 'requisition.approved', changes: ['after' => ['status' => 'approved']]);
    check('event-only: zero inserts', $db->rows === []);
    $event = $dispatcher->events[0];
    check('event-only: full payload and ULID-shaped correlation', $event instanceof ActivityOccurred && ! $event->persisted && $event->uuid === $uuid && strlen($uuid) === 26 && $event->toArray()['uuid'] === $uuid && $event->changes['after']['status'] === 'approved');
    check('typed event and computed reference', ! property_exists($event, 'attributes') && $event->reference === ResourceReference::for($model, 'bank') && ! property_exists($event, 'actorReference') && $event->actorId === null && $event->actorType === null && $event->workspaceId === 'bank');
    $db->depth = 1;
    $uuid = $log->record($model, 'bank', 'test.commit');
    check('deferred inside transaction', count($dispatcher->events) === 1 && count($db->callbacks) === 1);
    $db->commit();
    check('event emitted after commit', count($dispatcher->events) === 2 && $dispatcher->events[1]->uuid === $uuid);
    $db->depth = 1;
    $log->record($model, 'bank', 'test.rollback');
    $db->rollback();
    check('rolled-back activity not emitted', count($dispatcher->events) === 2);
    $settings['kinship.audit.persist'] = true;
    $actor = new Model(id: 501);
    $uuid = $log->record($model, 'bank', 'test.both', actor: $actor);
    check('both channels share identifier', $db->rows[0]['uuid'] === $uuid && $dispatcher->events[2]->uuid === $uuid && $dispatcher->events[2]->persisted);
    check('actor identity and subject reference generated centrally', $db->rows[0]['reference'] === $dispatcher->events[2]->reference && ! array_key_exists('actor_reference', $db->rows[0]) && ! property_exists($dispatcher->events[2], 'actorReference') && $db->rows[0]['actor_id'] === '501' && $db->rows[0]['actor_type'] === $actor->getMorphClass() && $dispatcher->events[2]->actorId === '501' && $dispatcher->events[2]->actorType === $actor->getMorphClass() && ! array_key_exists('subject_ref', $db->rows[0]));
    $settings['kinship.audit.dispatch_events'] = false;
    $log->record($model, 'bank', 'test.db');
    check('persistence only', count($db->rows) === 2 && count($dispatcher->events) === 3);
    $settings['kinship.audit.persist'] = false;
    check('both channels off', $log->record($model, 'bank', 'test.none') === null && count($db->rows) === 2 && count($dispatcher->events) === 3);
    $settings['kinship.audit.enabled'] = false;
    $settings['kinship.audit.persist'] = true;
    $settings['kinship.audit.dispatch_events'] = true;
    check('master switch overrides channels', $log->record($model, 'bank', 'test.disabled') === null && count($db->rows) === 2 && count($dispatcher->events) === 3);
    $settings['kinship.audit.enabled'] = true;
    $settings['kinship.audit.persist'] = false;
    $other = new Connection;
    $other->depth = 1;
    $log->record(new Model($other), 'bank', 'test.other_connection');
    check('event-only uses subject transaction not role connection', count($other->callbacks) === 1 && count($db->callbacks) === 0 && $other->rows === []);
    $other->commit();
    foreach (['550e8400-e29b-41d4-a716-446655440000', '01JQY5G4X3V9M8N2B7K6C1D0EF', '000501', 0] as $key) {
        $actor = new Model(id: $key);
        $log->record($model, 'bank', 'test.actor_key', actor: $actor);
        $event = end($dispatcher->events);
        check('event-only actor key preserved: '.(string) $key, $event->actorId === (string) $key && $event->actorType === $actor->getMorphClass() && $event->toArray()['actor_id'] === (string) $key && ! array_key_exists('actor_reference', $event->toArray()));
    }
    $log->record($model, 'bank', 'test.system');
    $event = end($dispatcher->events);
    check('system actor identity is null', $event->actorId === null && $event->actorType === null && ! property_exists($event, 'actorReference'));
    $settings['kinship.audit.persist'] = true;
    try {
        $log->record(new Model($other), 'bank', 'test.wrong_connection');
        throw new LogicException('expected failure');
    } catch (RuntimeException $e) {
        check('persistence preserves same-connection requirement', str_contains($e->getMessage(), 'same database connection'));
    }
    foreach (['550e8400-e29b-41d4-a716-446655440000', '01JQY5G4X3V9M8N2B7K6C1D0EF'] as $key) {
        $actor = new class(id: $key) extends Model
        {
            public function getMorphClass()
            {
                return 'external-actor';
            }
        };
        $log->record($model, 'bank', 'test.persisted_actor_key', actor: $actor);
        $row = end($db->rows);
        $event = end($dispatcher->events);
        check('persisted actor key and morph alias: '.$key, $row['actor_id'] === $key && $row['actor_type'] === 'external-actor' && $event->actorId === $key && $event->actorType === 'external-actor' && ! array_key_exists('actor_reference', $row));
    }

    $log->record($model, null, 'test.global');
    $row = end($db->rows);
    $event = end($dispatcher->events);
    check('global activity persists null workspace', $row['workspace_id'] === null && $event->workspaceId === null);
    $log->record($model, '__kinship_global__', 'test.legacy_global');
    $legacy = end($db->rows);
    check('legacy global sentinel normalized without changing reference', $legacy['workspace_id'] === null && $legacy['reference'] === $row['reference']);
    try {
        $log->record($model, 'bank', 'test.unsaved_actor', actor: new Model(id: null));
        throw new LogicException('expected failure');
    } catch (InvalidArgumentException $e) {
        check('unsaved actor rejected', true);
    }
}
