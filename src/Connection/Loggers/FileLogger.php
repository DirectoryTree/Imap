<?php

namespace DirectoryTree\Imap\Connection\Loggers;

class FileLogger extends Logger
{
    /**
     * Create a logger that appends messages to the given file.
     */
    public function __construct(
        protected string $path
    ) {}

    /**
     * {@inheritDoc}
     */
    public function write(string $message): void
    {
        file_put_contents($this->path, $message, FILE_APPEND);
    }
}
