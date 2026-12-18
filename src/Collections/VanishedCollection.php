<?php

namespace DirectoryTree\Imap\Collections;

use DirectoryTree\Imap\Identifiers;
use DirectoryTree\Imap\Support\MessageSetMatcher;
use DirectoryTree\Imap\Vanished;
use Generator;

/**
 * @extends Collection<int, Vanished>
 */
class VanishedCollection extends Collection
{
    /**
     * Filter vanished UIDs to those belonging to the given message set.
     */
    public function forMessageSet(string $set): static
    {
        $matcher = new MessageSetMatcher($set);

        $groups = [];

        foreach ($this as $group) {
            $filtered = $group->forMessageSet($matcher);

            if (! $filtered->uids()->isEmpty()) {
                $groups[] = $filtered;
            }
        }

        return new static($groups);
    }

    /**
     * Get each vanished UID once, in the order it first appeared.
     */
    public function uids(): Identifiers
    {
        $groups = $this->items;

        return new Identifiers(static function () use ($groups): Generator {
            $seen = [];

            foreach ($groups as $group) {
                foreach ($group->uids() as $uid) {
                    if (isset($seen[$uid])) {
                        continue;
                    }

                    $seen[$uid] = true;

                    yield $uid;
                }
            }
        });
    }
}
