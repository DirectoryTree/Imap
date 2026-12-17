<?php

namespace DirectoryTree\Imap\Connection\Loggers;

class EchoLogger extends Logger
{
    /**
     * {@inheritDoc}
     */
    public function write(string $message): void
    {
        echo $message;
    }
}
