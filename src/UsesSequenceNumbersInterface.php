<?php

namespace DirectoryTree\Imap;

interface UsesSequenceNumbersInterface
{
    /**
     * Determine whether this command or parameter uses message sequence numbers.
     */
    public function usesSequenceNumbers(): bool;
}
