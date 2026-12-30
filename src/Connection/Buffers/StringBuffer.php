<?php

namespace DirectoryTree\Imap\Connection\Buffers;

use DirectoryTree\Imap\Exceptions\ImapStreamException;

class StringBuffer implements LiteralBufferInterface
{
    /**
     * Create an in-memory buffer for a short literal.
     *
     * @param  string  $contents  The bytes of the literal.
     */
    public function __construct(protected readonly string $contents) {}

    /**
     * {@inheritDoc}
     */
    public function length(): int
    {
        return strlen($this->contents);
    }

    /**
     * {@inheritDoc}
     */
    public function contents(): string
    {
        return $this->contents;
    }

    /**
     * {@inheritDoc}
     */
    public function stream(): mixed
    {
        $stream = fopen('php://temp/maxmemory:'.StreamBuffer::MEMORY_LIMIT, 'w+b');

        if (! $stream || fwrite($stream, $this->contents) !== $this->length()) {
            throw new ImapStreamException('Failed to write IMAP literal to temporary stream.');
        }

        rewind($stream);

        return $stream;
    }
}
