<?php

namespace DirectoryTree\Imap\Collections;

use DirectoryTree\Imap\FetchedMessageData;

/**
 * @extends Collection<int, FetchedMessageData>
 */
class MessageCollection extends Collection
{
    /**
     * Find the first fetched message with the given UID.
     */
    public function find(int $uid): ?FetchedMessageData
    {
        return $this->first(fn (FetchedMessageData $message): bool => $message->get('UID') === $uid);
    }
}
