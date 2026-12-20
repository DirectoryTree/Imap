<?php

namespace DirectoryTree\Imap\Connection\Responses\Data;

use DirectoryTree\Imap\Connection\Tokens\Token;
use DirectoryTree\Imap\Enums\ImapResponseCode;

class ResponseCodeData extends Data
{
    /**
     * Get the uppercase response code name, if present.
     */
    public function name(): ?string
    {
        $name = $this->first();

        return $name instanceof Token ? strtoupper($name->value) : null;
    }

    /**
     * Determine if the response code matches the given name.
     */
    public function is(ImapResponseCode|string $code): bool
    {
        return $this->name() === ($code instanceof ImapResponseCode ? $code->value : strtoupper($code));
    }

    /**
     * Get the group as a string.
     */
    public function __toString(): string
    {
        return sprintf('[%s]', implode(
            ' ', array_map('strval', $this->tokens)
        ));
    }
}
