<?php

namespace DirectoryTree\Imap\Connection\Buffers;

use DirectoryTree\Imap\Exceptions\ImapStreamException;

class StreamBuffer implements LiteralBufferInterface
{
    /**
     * Maximum number of literal bytes to keep in memory.
     */
    public const MEMORY_LIMIT = 65536;

    /**
     * Temporary storage shared by the response and its fetched message.
     *
     * @var resource
     */
    protected mixed $stream;

    /**
     * Open a seekable stream that spills to disk for large literals.
     */
    public function __construct()
    {
        $this->stream = fopen('php://temp/maxmemory:'.static::MEMORY_LIMIT, 'w+b')
            ?: throw new ImapStreamException('Could not open temporary stream for IMAP literal.');
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $chunk): void
    {
        if (fseek($this->stream, 0, SEEK_END) !== 0 || fwrite($this->stream, $chunk) !== strlen($chunk)) {
            throw new ImapStreamException('Failed to write IMAP literal to temporary stream.');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function length(): int
    {
        return fstat($this->stream)['size'];
    }

    /**
     * {@inheritDoc}
     */
    public function contents(): string
    {
        $position = ftell($this->stream);

        try {
            $contents = stream_get_contents($this->stream, offset: 0);

            if ($contents === false || strlen($contents) !== $this->length()) {
                throw new ImapStreamException('Failed to read IMAP literal from temporary stream.');
            }

            return $contents;
        } finally {
            fseek($this->stream, $position);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function stream(): mixed
    {
        rewind($this->stream);

        return $this->stream;
    }
}
