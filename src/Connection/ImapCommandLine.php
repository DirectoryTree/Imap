<?php

namespace DirectoryTree\Imap\Connection;

use Stringable;

class ImapCommandLine implements Stringable
{
    /**
     * Create a command line with its continuation and capability requirements.
     *
     * @param  LiteralStream|null  $literal  Literal to send before the line's remaining text.
     */
    public function __construct(
        public string $value,
        public bool $synchronizing = false,
        public ?string $capability = null,
        public ?LiteralStream $literal = null,
    ) {}

    /**
     * Get the command line as a string.
     */
    public function __toString(): string
    {
        return $this->literal ? "[streamed {$this->literal->length} bytes]".$this->value : $this->value;
    }
}
