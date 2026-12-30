<?php

namespace DirectoryTree\Imap\Connection\Buffers;

interface LiteralBufferInterface
{
    /**
     * Get the byte count without reading the contents.
     */
    public function length(): int;

    /**
     * Get the literal as a string without moving an active stream reader.
     */
    public function contents(): string;

    /**
     * Get an independent stream positioned at the beginning of the literal.
     *
     * @return resource
     */
    public function stream(): mixed;
}
