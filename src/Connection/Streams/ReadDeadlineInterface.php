<?php

namespace DirectoryTree\Imap\Connection\Streams;

interface ReadDeadlineInterface
{
    /**
     * Limit all reads to a monotonic deadline in seconds, or clear it with null.
     */
    public function setReadDeadline(?float $deadline): void;
}
