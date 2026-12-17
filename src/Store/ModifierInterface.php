<?php

namespace DirectoryTree\Imap\Store;

interface ModifierInterface
{
    /**
     * Get the IMAP representation of the store modifier.
     */
    public function toImap(): string;
}
