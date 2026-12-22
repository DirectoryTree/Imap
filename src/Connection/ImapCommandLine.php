<?php

namespace DirectoryTree\Imap\Connection;

use Stringable;

class ImapCommandLine implements Stringable
{
    /**
     * Create a command line with its transmission and redaction settings.
     */
    public function __construct(
        public string $value,
        public bool $synchronizing = false,
        public ?string $capability = null,
        public bool $sensitive = false,
    ) {}

    /**
     * Get the command line as a string.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
