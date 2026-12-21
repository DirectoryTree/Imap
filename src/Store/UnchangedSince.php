<?php

namespace DirectoryTree\Imap\Store;

use InvalidArgumentException;

/**
 * Store flags only when messages have not changed after a modification sequence.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.3
 */
class UnchangedSince implements ModifierInterface
{
    /**
     * Limit STORE to messages unchanged since the given modification sequence.
     */
    public function __construct(
        protected int $modSequence
    ) {
        if ($modSequence < 0) {
            throw new InvalidArgumentException('Invalid IMAP modification sequence.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function toImap(): string
    {
        return 'UNCHANGEDSINCE '.$this->modSequence;
    }
}
