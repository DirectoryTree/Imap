<?php

namespace DirectoryTree\Imap\Connection\Tokens;

readonly class QuotedString extends Token
{
    /**
     * Escape quotes and backslashes when rendering the decoded token.
     */
    public function __toString(): string
    {
        return '"'.addcslashes($this->value(), '"\\').'"';
    }
}
