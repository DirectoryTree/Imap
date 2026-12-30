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

        return $name instanceof Token ? strtoupper($name->value()) : null;
    }

    /**
     * Determine if the response code matches the given name.
     */
    public function is(ImapResponseCode|string $code): bool
    {
        return $this->name() === ($code instanceof ImapResponseCode ? $code->value : strtoupper($code));
    }

    /**
     * Enclose the response code in brackets.
     */
    protected function format(array $tokens): string
    {
        return sprintf('[%s]', implode(' ', $tokens));
    }
}
