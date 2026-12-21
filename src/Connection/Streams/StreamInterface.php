<?php

namespace DirectoryTree\Imap\Connection\Streams;

use SensitiveParameter;

interface StreamInterface
{
    /**
     * Open the underlying stream.
     */
    public function open(string $transport, string $host, int $port, int $timeout, #[SensitiveParameter] array $options = []): bool;

    /**
     * Close the underlying stream.
     */
    public function close(): void;

    /**
     * Read data from the stream.
     */
    public function read(int $length): string|false;

    /**
     * Read a single line from the stream.
     */
    public function fgets(): string|false;

    /**
     * Write data to the stream.
     */
    public function fwrite(string $data): int|false;

    /**
     * Get the stream metadata.
     *
     * @return array<string, mixed>
     */
    public function meta(): array;

    /**
     * Determine if the stream is open.
     */
    public function opened(): bool;

    /**
     * Get the current read timeout in seconds.
     */
    public function timeout(): int;

    /**
     * Set the timeout on the stream.
     */
    public function setTimeout(int $seconds): bool;

    /**
     * Enable or disable encryption on the connected socket.
     */
    public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int;
}
