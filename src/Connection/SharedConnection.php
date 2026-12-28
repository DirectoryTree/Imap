<?php

namespace DirectoryTree\Imap\Connection;

use Amp\Sync\LocalMutex;
use Closure;
use LogicException;

use function Amp\Sync\synchronized;

class SharedConnection
{
    protected LocalMutex $mutex;

    /**
     * Create a shared connection for fibers in the same process.
     */
    public function __construct(protected ConnectionInterface $connection)
    {
        if (! class_exists(LocalMutex::class)) {
            throw new LogicException('To use SharedConnection, run composer require "amphp/sync:^2.3".');
        }

        $this->mutex = new LocalMutex;
    }

    /**
     * Give the callback exclusive access until it returns or throws.
     *
     * @template T
     *
     * @param  Closure(ConnectionInterface): T  $operation
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        return synchronized($this->mutex, $operation, $this->connection);
    }
}
