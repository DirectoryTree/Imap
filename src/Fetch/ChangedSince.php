<?php

namespace DirectoryTree\Imap\Fetch;

use DirectoryTree\Imap\Enums\ImapIdentifier;
use InvalidArgumentException;

/**
 * Fetch messages changed after a modification sequence.
 *
 * Requesting vanished UIDs requires UID FETCH and enabled QRESYNC support.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.1.4
 * @see https://datatracker.ietf.org/doc/html/rfc7162#section-3.2.6
 */
class ChangedSince implements ModifierInterface
{
    /**
     * Limit FETCH to changes since the given modification sequence.
     */
    public function __construct(
        protected int $modSequence,
        protected bool $vanished = false,
    ) {
        if ($modSequence < 0) {
            throw new InvalidArgumentException('Invalid IMAP modification sequence.');
        }
    }

    /**
     * Determine whether to request the UIDs of messages removed since the last sync.
     */
    public function requestsVanishedUids(): bool
    {
        return $this->vanished;
    }

    /**
     * {@inheritDoc}
     */
    public function toImap(ImapIdentifier $identifier): string
    {
        if ($this->requestsVanishedUids() && $identifier !== ImapIdentifier::Uid) {
            throw new InvalidArgumentException('The VANISHED modifier requires UID FETCH.');
        }

        return 'CHANGEDSINCE '.$this->modSequence.($this->requestsVanishedUids() ? ' VANISHED' : '');
    }
}
