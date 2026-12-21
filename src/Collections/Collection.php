<?php

namespace DirectoryTree\Imap\Collections;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use LogicException;

/**
 * @template TKey of array-key
 * @template TValue
 *
 * @implements ArrayAccess<TKey, TValue>
 * @implements IteratorAggregate<TKey, TValue>
 */
abstract class Collection implements ArrayAccess, Countable, IteratorAggregate
{
    /**
     * @param  array<TKey, TValue>  $items
     */
    public function __construct(
        protected readonly array $items = []
    ) {}

    /**
     * Get all items with their original keys.
     *
     * @return array<TKey, TValue>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Get the first item matching the optional condition.
     *
     * @param  (callable(TValue): bool)|null  $matches
     * @return TValue|null
     */
    public function first(?callable $matches = null): mixed
    {
        foreach ($this->items as $item) {
            if ($matches === null || $matches($item)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Get the last item.
     *
     * @return TValue|null
     */
    public function last(): mixed
    {
        return $this->isEmpty() ? null : $this->items[array_key_last($this->items)];
    }

    /**
     * Determine whether the collection is empty.
     */
    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    /**
     * Count the items.
     */
    public function count(): int
    {
        return count($this->items);
    }

    /**
     * Get an iterator for the items.
     *
     * @return ArrayIterator<TKey, TValue>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->items);
    }

    /**
     * Determine whether an item exists at the given offset.
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset($this->items[$offset]);
    }

    /**
     * Get the item at the given offset.
     *
     * @return TValue|null
     */
    public function offsetGet(mixed $offset): mixed
    {
        return $this->items[$offset] ?? null;
    }

    /**
     * Prevent adding or replacing items.
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('This collection is read-only.');
    }

    /**
     * Prevent removing items.
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('This collection is read-only.');
    }

    /**
     * Keep matching items at their original offsets.
     *
     * @param  callable(TValue): bool  $matches
     */
    protected function filter(callable $matches): static
    {
        return new static(array_filter($this->items, $matches));
    }
}
