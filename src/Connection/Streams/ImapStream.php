<?php

namespace DirectoryTree\Imap\Connection\Streams;

use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use SensitiveParameter;

class ImapStream implements StreamInterface
{
    /**
     * The underlying PHP stream resource.
     *
     * @var resource|null
     */
    protected mixed $stream = null;

    /**
     * The current read timeout in seconds.
     */
    protected int $timeout = 60;

    /**
     * Create an in-memory stream ready to read from the beginning of the string.
     */
    public static function fromString(string $data): static
    {
        $instance = new static;
        $instance->stream = fopen('php://memory', 'w+b');

        $instance->fwrite($data);
        rewind($instance->stream);

        return $instance;
    }

    /**
     * {@inheritDoc}
     */
    public function open(string $transport, string $host, int $port, int $timeout, #[SensitiveParameter] array $options = []): bool
    {
        $this->stream = @stream_socket_client(
            $address = "{$transport}://{$host}:{$port}",
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            stream_context_create($options)
        );

        if (! $this->stream) {
            throw new ImapConnectionFailedException("Unable to connect to {$address} ({$errstr})", $errno);
        }

        return $this->setTimeout($timeout);
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if ($this->opened()) {
            fclose($this->stream);
        }

        $this->stream = null;
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $length): string|false
    {
        if (! $this->opened()) {
            return false;
        }

        $data = '';

        while (strlen($data) < $length && ! feof($this->stream)) {
            $chunk = fread($this->stream, $length - strlen($data));

            if ($chunk === false) {
                return false;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * {@inheritDoc}
     */
    public function fgets(): string|false
    {
        return $this->opened() ? fgets($this->stream) : false;
    }

    /**
     * {@inheritDoc}
     */
    public function fwrite(string $data): int|false
    {
        return $this->opened() ? fwrite($this->stream, $data) : false;
    }

    /**
     * {@inheritDoc}
     */
    public function meta(): array
    {
        return $this->opened() ? stream_get_meta_data($this->stream) : [];
    }

    /**
     * {@inheritDoc}
     */
    public function opened(): bool
    {
        return is_resource($this->stream);
    }

    /**
     * {@inheritDoc}
     */
    public function timeout(): int
    {
        return $this->timeout;
    }

    /**
     * {@inheritDoc}
     */
    public function setTimeout(int $seconds): bool
    {
        if (! stream_set_timeout($this->stream, $seconds)) {
            return false;
        }

        $this->timeout = $seconds;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int
    {
        return stream_socket_enable_crypto($this->stream, $enabled, $method);
    }
}
