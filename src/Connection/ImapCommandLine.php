<?php

namespace DirectoryTree\Imap\Connection;

use Stringable;

class ImapCommandLine implements Stringable
{
    /**
     * Create a command line with its continuation and capability requirements.
     */
    public function __construct(
        public string $value,
        public bool $synchronizing = false,
        public ?string $capability = null,
    ) {}

    /**
     * Get the command line as a string.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
