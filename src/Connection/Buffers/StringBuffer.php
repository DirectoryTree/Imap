<?php

namespace DirectoryTree\Imap\Connection\Buffers;

class StringBuffer implements LiteralBufferInterface
{
    /**
     * Create an in-memory buffer for a short literal.
     *
     * @param  string  $contents  The initial bytes of the literal.
     */
    public function __construct(protected string $contents = '') {}

    /**
     * {@inheritDoc}
     */
    public function write(string $chunk): void
    {
        $this->contents .= $chunk;
    }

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
        $buffer = new StreamBuffer;
        $buffer->write($this->contents);

        return $buffer->stream();
    }
}
