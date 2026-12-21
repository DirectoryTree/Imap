<?php

namespace DirectoryTree\Imap\Connection\Tokens;

class QuotedString extends Token
{
    /**
     * Enclose the token value in double quotes.
     */
    public function __toString(): string
    {
        return '"'.$this->value.'"';
    }
}
