<?php

namespace DirectoryTree\Imap\Connection\Responses;

use DirectoryTree\Imap\Connection\Tokens\Atom;
use DirectoryTree\Imap\Connection\Tokens\Number;
use DirectoryTree\Imap\Enums\ImapResponseType;

class UntaggedResponse extends Response
{
    /**
     * Get the raw token following the asterisk.
     */
    public function type(): Atom|Number
    {
        return $this->tokens[1];
    }

    /**
     * Get the uppercase response name, skipping the optional number.
     */
    public function name(): string
    {
        $type = $this->type();

        return strtoupper($type instanceof Number ? $this->tokenAt(2)->value() : $type->value());
    }

    /**
     * Determine if the response matches the given type.
     */
    public function is(ImapResponseType|string $type): bool
    {
        return $this->name() === ImapResponseType::normalize($type);
    }

    /**
     * Get the leading message count, sequence number or UID, if present.
     */
    public function number(): ?int
    {
        $type = $this->type();

        return $type instanceof Number ? (int) $type->value() : null;
    }

    /**
     * Determine if the response has an OK status.
     */
    public function isOk(): bool
    {
        return $this->is(ImapResponseType::Ok);
    }
}
