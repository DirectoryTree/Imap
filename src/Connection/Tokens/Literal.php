<?php

namespace DirectoryTree\Imap\Connection\Tokens;

use DirectoryTree\Imap\Connection\Buffers\LiteralBufferInterface;
use DirectoryTree\Imap\Connection\Buffers\StringBuffer;
use JsonSerializable;
use LogicException;

class Literal extends Token implements JsonSerializable
{
    /**
     * The literal bytes shared by string and stream accessors.
     */
    protected LiteralBufferInterface $buffer;

    /**
     * Create a literal from a buffer or an existing string.
     */
    public function __construct(LiteralBufferInterface|string $value)
    {
        $this->buffer = is_string($value) ? new StringBuffer($value) : $value;

        // Defer reads of the inherited public value until the caller needs a string.
        unset($this->value);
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
     * Read the literal through the existing token value property.
     */
    public function __get(string $name): string
    {
        if ($name !== 'value') {
            throw new LogicException("Undefined property: $name");
        }

        return $this->buffer->contents();
    }

    /**
     * Keep explicit assignments to the public token value in sync with stream reads.
     */
    public function __set(string $name, mixed $value): void
    {
        if ($name !== 'value') {
            throw new LogicException("Undefined property: $name");
        }

        $this->buffer = new StringBuffer($value);
    }

    /**
     * Report the value as present without reading it.
     */
    public function __isset(string $name): bool
    {
        return $name === 'value';
    }

    /**
     * Preserve the public value when explicitly encoding the token as JSON.
     */
    public function jsonSerialize(): array
    {
        return ['value' => $this->value];
    }

    /**
     * Serialize the bytes since PHP cannot serialize a stream resource.
     */
    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    /**
     * Restore the literal from its original string representation.
     */
    public function __unserialize(array $data): void
    {
        $this->__construct($data['value']);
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
        return sprintf("{%d}\r\n%s", $this->buffer->length(), $this->buffer->contents());
    }
}
