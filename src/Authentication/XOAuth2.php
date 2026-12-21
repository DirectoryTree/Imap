<?php

namespace DirectoryTree\Imap\Authentication;

use DirectoryTree\Imap\AuthenticatorInterface;
use DirectoryTree\Imap\Enums\ImapAuthMechanism;
use SensitiveParameter;

class XOAuth2 implements AuthenticatorInterface
{
    /**
     * Create an XOAUTH2 authenticator for the given user and access token.
     */
    public function __construct(
        protected string $user,
        #[SensitiveParameter] protected string $token,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function mechanism(): string
    {
        return ImapAuthMechanism::XOAuth2->value;
    }

    /**
     * {@inheritDoc}
     */
    public function initial(): string
    {
        return "user=$this->user\1auth=Bearer $this->token\1\1";
    }

    /**
     * {@inheritDoc}
     */
    public function respond(string $challenge): string
    {
        return '';
    }
}
