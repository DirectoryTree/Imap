<?php

namespace DirectoryTree\Imap\Enums;

enum ImapIdentifier
{
    case Uid;
    case MessageNumber;

    /**
     * Get the command name for this identifier type.
     */
    public function command(string $name): string
    {
        return $this === self::Uid ? "UID $name" : $name;
    }
}
