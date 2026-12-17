<?php

namespace DirectoryTree\Imap\Fetch;

use DirectoryTree\Imap\Enums\ImapIdentifier;

interface ModifierInterface
{
    /**
     * Get the IMAP representation of the fetch modifier.
     */
    public function toImap(ImapIdentifier $identifier): string;
}
