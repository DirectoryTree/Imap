<?php

namespace DirectoryTree\Imap\Enums;

enum ImapAuthMechanism: string
{
    case Plain = 'PLAIN';
    case XOAuth2 = 'XOAUTH2';
    case External = 'EXTERNAL';

    /**
     * Determine whether this mechanism requires a TLS connection.
     */
    public function requiresTls(): bool
    {
        return match ($this) {
            self::Plain, self::XOAuth2, self::External => true,
        };
    }
}
