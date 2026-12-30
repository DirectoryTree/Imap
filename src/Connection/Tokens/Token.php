<?php

namespace DirectoryTree\Imap\Connection\Tokens;

use JsonSerializable;
use Stringable;

abstract readonly class Token implements JsonSerializable, Stringable
{
    /**
     * Create a token from its string value.
     */
    public function __construct(
        protected string $value,
    ) {}

    /**
     * Get the decoded value without the IMAP syntax.
     */
    public function value(): string
    {
        return $this->value;
    }

    /**
     * Determine if the token is the given value.
     */
    public function is(string $value): bool
    {
        return $this->value() === $value;
    }

    /**
     * Determine if the token is not the given value.
     */
    public function isNot(string $value): bool
    {
        return ! $this->is($value);
    }

    /**
     * Get the token as it should appear in the protocol log.
     */
    public function toLog(): string
    {
        return (string) $this;
    }

    /**
     * Preserve the public value in the token's JSON representation.
     */
    public function jsonSerialize(): array
    {
        return ['value' => $this->value()];
    }

    /**
     * Render the token as it appears in an IMAP response.
     */
    public function __toString(): string
    {
        return $this->value();
    }
}
