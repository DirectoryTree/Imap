<?php

namespace DirectoryTree\Imap;

abstract class Authenticator implements AuthenticatorInterface
{
    /**
     * {@inheritDoc}
     */
    abstract public function mechanism(): string;

    /**
     * Wait for the server's first challenge by default.
     */
    public function initial(): ?string
    {
        return null;
    }

    /**
     * Cancel authentication when the server sends an unexpected challenge.
     */
    public function respond(string $challenge): ?string
    {
        return null;
    }
}
