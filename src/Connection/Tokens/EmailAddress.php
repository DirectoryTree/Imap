<?php

namespace DirectoryTree\Imap\Connection\Tokens;

readonly class EmailAddress extends Token
{
    /**
     * Enclose the email address in angle brackets.
     */
    public function __toString(): string
    {
        return '<'.$this->value().'>';
    }
}
