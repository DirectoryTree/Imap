<?php

namespace DirectoryTree\Imap\Connection\Tokens;

class Literal extends Token
{
    /**
     * Format the literal with its byte count and contents.
     */
    public function __toString(): string
    {
        return sprintf("{%d}\r\n%s", strlen($this->value), $this->value);
    }
}
