<?php

namespace DirectoryTree\Imap\Collections;

use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\FetchedResponse;
use DirectoryTree\Imap\FetchItemInterface;
use DirectoryTree\Imap\Support\MessageSetMatcher;

/**
 * @extends Collection<int, FetchedResponse>
 */
class FetchedResponseCollection extends Collection
{
    /**
     * Filter the responses to those belonging to the given message set.
     */
    public function forMessageSet(string $set, ImapIdentifier $identifier): static
    {
        $matcher = new MessageSetMatcher($set);

        return $this->filter(function (FetchedResponse $fetch) use ($matcher, $identifier): bool {
            $number = $fetch->identifier($identifier);

            return $number !== null && $matcher->contains($number);
        });
    }

    /**
     * Filter the responses to those containing all requested data items.
     */
    public function withItems(array $items): static
    {
        return $this->filter(function (FetchedResponse $fetch) use ($items): bool {
            $data = $fetch->data();

            foreach ($items as $item) {
                $key = $item instanceof FetchItemInterface ? $item->key() : $item;

                // UIDFETCH can supply the requested UID before the attribute list.
                if (strcasecmp($key, 'UID') === 0 && $data->uid() !== null) {
                    continue;
                }

                if (! $data->has($key)) {
                    return false;
                }
            }

            return true;
        });
    }

    /**
     * Get the fetched message data.
     */
    public function messages(): MessageCollection
    {
        $messages = [];

        foreach ($this as $fetch) {
            $messages[] = $fetch->data();
        }

        return new MessageCollection($messages);
    }
}
