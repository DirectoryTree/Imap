<?php

namespace DirectoryTree\Imap\Authentication;

use DirectoryTree\Imap\AuthenticatorInterface;
use DirectoryTree\Imap\Enums\ImapAuthMechanism;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * @see https://www.rfc-editor.org/rfc/rfc4616#section-2
 */
class Plain implements AuthenticatorInterface
{
    /**
     * Create a PLAIN authenticator with a username, password and optional authorization identity.
     */
    public function __construct(
        protected string $user,
        #[SensitiveParameter] protected string $password,
        protected string $authorizationId = '',
    ) {
        if ($user === '' || $password === '') {
            throw new InvalidArgumentException('PLAIN authentication requires a username and password.');
        }

        foreach ([$user, $password, $authorizationId] as $value) {
            if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
                throw new InvalidArgumentException('PLAIN credentials must be valid UTF-8 without NUL bytes.');
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function mechanism(): string
    {
        return ImapAuthMechanism::Plain->value;
    }

    /**
     * {@inheritDoc}
     */
    public function initial(): string
    {
        return "$this->authorizationId\0$this->user\0$this->password";
    }

    /**
     * {@inheritDoc}
     */
    public function respond(string $challenge): ?string
    {
        return null;
    }
}
