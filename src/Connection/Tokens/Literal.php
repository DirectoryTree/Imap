<?php

namespace DirectoryTree\Imap\Connection\Tokens;

use DirectoryTree\Imap\Connection\Buffers\LiteralBufferInterface;
use DirectoryTree\Imap\Connection\Buffers\StringBuffer;

readonly class Literal extends Token
{
    /**
     * The bytes of the literal.
     */
    protected LiteralBufferInterface $buffer;

    /**
     * Create a literal from a buffer or an existing string.
     */
    public function __construct(LiteralBufferInterface|string $value)
    {
        $this->buffer = is_string($value) ? new StringBuffer($value) : $value;
    }

    /**
     * Read the complete literal into a string.
     */
    public function value(): string
    {
        return $this->buffer->contents();
    }

    /**
     * Get the literal as a rewound stream.
     *
     * @return resource
     */
    public function stream(): mixed
    {
        return $this->buffer->stream();
    }

    /**
     * Serialize the bytes since PHP cannot serialize a stream resource.
     */
    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * Restore a literal from its serialized bytes.
     */
    public function __unserialize(array $data): void
    {
        $this->buffer = new StringBuffer($data['value']);
    }

    /**
     * Log the byte count without reading the payload.
     */
    public function toLog(): string
    {
        return sprintf('[streamed %d bytes]', $this->buffer->length());
    }

    /**
     * Format the literal with its byte count and contents.
     */
    public function __toString(): string
    {
        return sprintf("{%d}\r\n%s", $this->buffer->length(), $this->value());
    }
}
