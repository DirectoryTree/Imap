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
     * Determine if the response has the given status.
     */
    public function hasStatus(string $status): bool
    {
        return strcasecmp($this->status()->value(), $status) === 0;
    }

    /**
     * Determine if the response was successful.
     */
    public function successful(): bool
    {
        return $this->hasStatus('OK');
    }

    /**
     * Determine if the response failed.
     */
    public function failed(): bool
    {
        return $this->hasStatus('NO') || $this->hasStatus('BAD');
    }
}
