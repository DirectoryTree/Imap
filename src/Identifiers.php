<?php

namespace DirectoryTree\Imap;

use Closure;
use Generator;
use Iterator;
use IteratorAggregate;

/**
 * A repeatable stream of sequence numbers or UIDs.
 *
 * @implements IteratorAggregate<int, int>
 */
class Identifiers implements IteratorAggregate
{
    /**
     * @param  Closure(): Iterator<int, int>  $source
     */
    public function __construct(
        protected Closure $source
    ) {}

    /**
     * Start a fresh traversal without expanding ranges in advance.
     *
     * @return Iterator<int, int>
     */
    public function getIterator(): Iterator
    {
        return ($this->source)();
    }

    /**
     * Determine whether the result contains no identifiers.
     */
    public function isEmpty(): bool
    {
        $iterator = $this->getIterator();
        $iterator->rewind();

        return ! $iterator->valid();
    }

    /**
     * Limit the sequence to the first $limit identifiers.
     */
    public function take(int $limit): static
    {
        return new static(function () use ($limit): Generator {
            if ($limit <= 0) {
                return;
            }

            foreach ($this as $id) {
                yield $id;

                if (--$limit === 0) {
                    return;
                }
            }
        });
    }

    /**
     * Expand the identifiers into a list.
     *
     * @return list<int>
     */
    public function all(): array
    {
        return iterator_to_array($this, false);
    }
}
