<?php

namespace DirectoryTree\Imap\Connection;

use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\Support\Assert;
use Generator;
use InvalidArgumentException;
use SensitiveParameter;

class LiteralStream
{
    /**
     * Declare the number of bytes to send after the server accepts the literal.
     *
     * @param  resource  $stream
     * @param  int  $length  Number of bytes to read from the current position.
     */
    public function __construct(
        #[SensitiveParameter] protected mixed $stream,
        public readonly int $length,
    ) {
        Assert::isReadableStream($stream);

        if ($length < 0) {
            throw new InvalidArgumentException('Literal length cannot be negative.');
        }
    }

    /**
     * Check the caller-owned stream again before announcing its length to the server.
     */
    public function marker(): string
    {
        Assert::isReadableStream($this->stream);

        return '{'.$this->length.'}';
    }

    /**
     * Read only the declared bytes, leaving the caller's stream open.
     *
     * @return Generator<int, string>
     */
    public function chunks(): Generator
    {
        $remaining = $this->length;

        while ($remaining > 0) {
            $chunk = fread($this->stream, min(8192, $remaining));

            if ($chunk === false || $chunk === '') {
                throw new ImapStreamException('Could not read the declared number of bytes from the literal stream.');
            }

            Assert::hasNoNullBytes($chunk);

            $remaining -= strlen($chunk);

            yield $chunk;
        }
    }
}
