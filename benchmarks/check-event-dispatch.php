<?php

namespace Illuminate\Contracts\Events {
    interface Dispatcher
    {
        public function dispatch(object $event): void;
    }
}

namespace Illuminate\Database {
    final class Connection
    {
        private array $callbacks = [];

        private int $depth = 0;

        public function transactionLevel(): int
        {
            return $this->depth;
        }

        public function begin(): void
        {
            $this->depth++;
        }

        public function afterCommit(callable $callback): void
        {
            $this->callbacks[$this->depth][] = $callback;
        }

        public function commit(): void
        {
            $callbacks = $this->callbacks[$this->depth] ?? [];
            unset($this->callbacks[$this->depth]);
            $this->depth--;
            if ($this->depth > 0) {
                $this->callbacks[$this->depth] = array_merge($this->callbacks[$this->depth] ?? [], $callbacks);
            } else {
                foreach ($callbacks as $callback) {
                    $callback();
                }
            }
        }

        public function rollback(): void
        {
            unset($this->callbacks[$this->depth]);
            $this->depth--;
        }
    }
}

namespace {
    use Illuminate\Contracts\Events\Dispatcher;
    use Illuminate\Database\Connection;
    use Tetranyble\Kinship\Events\DelegationRevoked;
    use Tetranyble\Kinship\Events\DispatchAfterCommit;
    use Tetranyble\Kinship\Events\ScopedRoleAssigned;
    use Tetranyble\Kinship\Events\UserPermissionRevoked;

    foreach (['DispatchAfterCommit', 'ScopedRoleAssigned', 'DelegationRevoked', 'UserPermissionRevoked'] as $name) {
        require __DIR__.'/../src/Events/'.$name.'.php';
    }
    $dispatcher = new class implements Dispatcher
    {
        public array $events = [];

        public function dispatch(object $event): void
        {
            $this->events[] = $event;
        }
    };
    function app(string $class): object
    {
        global $dispatcher;

        return $dispatcher;
    }
    function check(bool $condition, string $name): void
    {
        if (! $condition) {
            throw new RuntimeException('FAIL: '.$name);
        }
        echo 'PASS: '.$name.PHP_EOL;
    }
    $db = new Connection;
    $event = new ScopedRoleAssigned(1, 2, 3, 'a', false, null, null, null, null);
    DispatchAfterCommit::event($db, $event);
    check($dispatcher->events === [$event], 'immediate without transaction');
    $db->begin();
    $db->begin();
    $revoked = new UserPermissionRevoked(1, 4, 'a');
    DispatchAfterCommit::event($db, $revoked);
    check(count($dispatcher->events) === 1, 'not emitted inside nested transaction');
    $db->commit();
    check(count($dispatcher->events) === 1, 'inner commit does not dispatch');
    $db->commit();
    check($dispatcher->events === [$event, $revoked], 'outer commit emits typed event once');
    $db->begin();
    DispatchAfterCommit::event($db, $event);
    $db->rollback();
    check(count($dispatcher->events) === 2, 'rollback discards pending event');
    $db->begin();
    $db->begin();
    DispatchAfterCommit::event($db, $revoked);
    $db->rollback();
    $db->commit();
    check(count($dispatcher->events) === 2, 'savepoint rollback discards nested event');
    $delegation = new DelegationRevoked(1, '01JQY5G4X3V9M8N2B7K6C1D0EF', 2, 3, 4, 5, 'a', '2026-01-01 00:00:00', '2026-01-02 00:00:00', '2026-01-01 12:00:00');
    check($delegation->uuid === '01JQY5G4X3V9M8N2B7K6C1D0EF' && ! property_exists($delegation, 'attributes'), 'explicit delegation identity payload');
    $other = new Connection;
    $other->begin();
    DispatchAfterCommit::event($db, $event);
    check(count($dispatcher->events) === 3, 'uses mutation connection not unrelated transaction');
    $other->rollback();
}
