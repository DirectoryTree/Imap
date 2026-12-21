<?php

namespace DirectoryTree\Imap\Connection;

use InvalidArgumentException;
use SensitiveParameter;
use Stringable;

readonly class ImapCommandPart implements Stringable
{
    /**
     * The command part value.
     */
    protected string $value;

    /**
     * Create a command part after checking the value for control characters.
     */
    public function __construct(#[SensitiveParameter] string|int $value)
    {
        $value = (string) $value;

        if (preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException('Invalid IMAP command part.');
        }

        $this->value = $value;
    }

    /**
     * Get the command part value.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}
