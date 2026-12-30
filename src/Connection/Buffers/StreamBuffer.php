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
     * The original bytes of the literal.
     *
     * @var resource
     */
    protected readonly mixed $stream;

    /**
     * Store the chunks without assembling the literal in memory.
     *
     * @param  iterable<string>  $chunks
     */
    public function __construct(iterable $chunks)
    {
        $this->stream = static::open();

        foreach ($chunks as $chunk) {
            $this->write($chunk);
        }
    }

    /**
     * Open a seekable stream that spills to disk for large literals.
     *
     * @return resource
     */
    protected static function open(): mixed
    {
        return fopen('php://temp/maxmemory:'.static::MEMORY_LIMIT, 'w+b')
            ?: throw new ImapStreamException('Could not open temporary stream for IMAP literal.');
    }

    /**
     * Append a chunk while building the buffer.
     */
    protected function write(string $chunk): void
    {
        if (fwrite($this->stream, $chunk) !== strlen($chunk)) {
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
        $contents = stream_get_contents($this->stream, offset: 0);

        if ($contents === false || strlen($contents) !== $this->length()) {
            throw new ImapStreamException('Failed to read IMAP literal from temporary stream.');
        }

        return $contents;
    }

    /**
     * Give callers an independent stream so writes and closes cannot affect the token.
     *
     * @return resource
     */
    public function stream(): mixed
    {
        $reader = static::open();

        if (! rewind($this->stream) || stream_copy_to_stream($this->stream, $reader) !== $this->length()) {
            throw new ImapStreamException('Failed to copy IMAP literal to temporary stream.');
        }

        rewind($reader);

        return $reader;
    }
}
