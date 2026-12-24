<?php

namespace DirectoryTree\Imap\Enums;

enum ImapIdentifier
{
    case Uid;
    case SequenceNumber;

    /**
     * Get the command name for this identifier type.
     */
    public function command(ImapCommandName $name): ImapCommandName
    {
        return $this === self::Uid ? ImapCommandName::from('UID '.$name->value) : $name;
    }
}
