<?php

namespace Tetranyble\Kinship\Events;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;

/** Dispatch immutable domain facts on the mutation connection, never before commit. */
final class DispatchAfterCommit
{
    public static function event(Connection $connection, object $event): void
    {
        $dispatcher = app(Dispatcher::class);
        $emit = static function () use ($dispatcher, $event): void {
            $dispatcher->dispatch($event);
        };
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($emit);
        } else {
            $emit();
        }
    }
}
