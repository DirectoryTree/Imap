<?php

namespace DirectoryTree\Imap\Connection\Responses;

use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Number;

class TaggedResponse extends Response
{
    /**
     * Get the response tag.
     */
    public function tag(): Atom|Number
    {
        return $this->tokens[0];
    }

    /**
     * Get the response status token.
     */
    public function status(): Atom
    {
        return $this->tokens[1];
    }

    /**
     * Determine if the response was successful.
     */
    public function successful(): bool
    {
        return strtoupper($this->status()->value) === 'OK';
    }

    /**
     * Determine if the response failed.
     */
    public function failed(): bool
    {
        return in_array(strtoupper($this->status()->value), ['NO', 'BAD']);
    }
}
