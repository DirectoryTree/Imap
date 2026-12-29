<?php

namespace DirectoryTree\Imap\Connection\Buffers;

interface LiteralBufferInterface
{
    /**
     * Append a chunk of literal data.
     */
    public function write(string $chunk): void;

    /**
     * Get the byte count without reading the contents.
     */
    public function length(): int;

    /**
     * Get the literal as a string without moving an active stream reader.
     */
    public function contents(): string;

    /**
     * Get a readable stream positioned at the beginning of the literal.
     *
     * @return resource
     */
    public function stream(): mixed;
}
