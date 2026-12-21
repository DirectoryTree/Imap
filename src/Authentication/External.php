<?php

namespace DirectoryTree\Imap\Authentication;

use DirectoryTree\Imap\AuthenticatorInterface;
use DirectoryTree\Imap\Enums\ImapAuthMechanism;

class External implements AuthenticatorInterface
{
    /**
     * Create an EXTERNAL authenticator with an optional authorization identity.
     */
    public function __construct(
        protected string $user = '',
    ) {}

    /**
     * {@inheritDoc}
     */
    public function mechanism(): string
    {
        return ImapAuthMechanism::External->value;
    }

    /**
     * {@inheritDoc}
     */
    public function initial(): string
    {
        return $this->user;
    }

    /**
     * {@inheritDoc}
     */
    public function respond(string $challenge): ?string
    {
        return null;
    }
}
