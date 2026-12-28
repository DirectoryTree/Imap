<?php

namespace DirectoryTree\Imap\Connection\Streams;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\InternetAddress;
use Amp\Socket\Socket;
use Amp\Socket\SocketException;
use Amp\Socket\TlsState;
use Amp\TimeoutCancellation;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use InvalidArgumentException;
use LogicException;
use Revolt\EventLoop;
use SensitiveParameter;

use function Amp\async;
use function Amp\Dns\resolve;

class AmpStream implements StreamInterface, ReadDeadlineInterface
{
    /**
     * The connection to the IMAP server.
     */
    protected ?Socket $socket = null;

    /**
     * Line reads can also buffer bytes belonging to the next literal.
     */
    protected string $buffer = '';

    /**
     * The current I/O timeout in seconds.
     */
    protected int $timeout = 60;

    /**
     * IDLE must renew even if a response keeps arriving in small chunks.
     */
    protected ?TimeoutCancellation $readDeadline = null;

    /**
     * Create a non-blocking IMAP stream.
     */
    public function __construct()
    {
        if (! class_exists(DnsSocketConnector::class)) {
            throw new LogicException('To use AmpStream, run composer require "amphp/socket:^2.4".');
        }
    }

    /**
     * {@inheritDoc}
     */
    public function open(string $transport, string $host, int $port, int $timeout, #[SensitiveParameter] array $options = []): bool
    {
        $this->close();

        $context = (new ConnectContext)
            ->withConnectTimeout($timeout)
            ->withTlsContext($this->tlsContext($host, $options));

        try {
            $this->socket = $this->connect($host, $port, $context, new TimeoutCancellation($timeout));
        } catch (CancelledException|DnsException|SocketException $e) {
            throw new ImapConnectionFailedException("Unable to connect to {$host}:{$port}", previous: $e);
        }

        $this->timeout = $timeout;

        // STARTTLS opens over TCP and upgrades only after the server accepts the command.
        if (in_array($transport, ['ssl', 'tls'], true)) {
            return $this->setCrypto(true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        }

        return true;
    }

    /**
     * Share one deadline across DNS resolution and all addresses returned for the host.
     */
    protected function connect(string $host, int $port, ConnectContext $context, TimeoutCancellation $deadline): Socket
    {
        $host = trim($host, '[]');

        if (inet_pton($host) !== false) {
            return $this->connectToAddress(new InternetAddress($host, $port), $context, $deadline);
        }

        $expiresAt = hrtime(true) / 1_000_000_000 + $context->getConnectTimeout();

        // Bound the wait even when the DNS resolver ignores cancellation.
        $records = async(static fn () => resolve($host, null, $deadline))->await($deadline);

        // Keep AMP's preference for IPv4 when a host returns both address families.
        usort($records, static fn (DnsRecord $a, DnsRecord $b) => $a->getType() <=> $b->getType());

        foreach ($records as $index => $record) {
            $deadline->throwIfRequested();

            // Reserve time for later addresses and reuse time saved by fast failures.
            $remaining = $expiresAt - hrtime(true) / 1_000_000_000;

            if ($remaining <= 0) {
                throw new ConnectException('Connection timed out.');
            }

            $attempt = $context->withConnectTimeout($remaining / (count($records) - $index));

            try {
                return $this->connectToAddress(new InternetAddress($record->getValue(), $port), $attempt, $deadline);
            } catch (ConnectException $failure) {
                $lastFailure = $failure;
            }
        }

        throw $lastFailure;
    }

    /**
     * Connect to one resolved address within the overall connection deadline.
     */
    protected function connectToAddress(InternetAddress $address, ConnectContext $context, TimeoutCancellation $deadline): Socket
    {
        return (new DnsSocketConnector)->connect($address, $context, $deadline);
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $this->readDeadline = null;
        $this->buffer = '';
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $length): string|false
    {
        if (! $this->socket) {
            return false;
        }

        try {
            while (strlen($this->buffer) < $length) {
                $this->buffer .= $this->readChunk($this->readDeadline ?? new TimeoutCancellation($this->timeout));
            }
        } catch (CancelledException) {
            // An incomplete literal cannot be resumed as a new response after IDLE renews.
            $this->close();

            throw new ImapConnectionClosedException('Incomplete IMAP literal.');
        }

        return $this->take($length);
    }

    /**
     * {@inheritDoc}
     */
    public function fgets(): string|false
    {
        if (! $this->socket) {
            return false;
        }

        $offset = 0;
        $deadline = $this->readDeadline ?? new TimeoutCancellation($this->timeout);

        try {
            while (($end = strpos($this->buffer, "\n", $offset)) === false) {
                $offset = strlen($this->buffer);
                $this->buffer .= $this->readChunk($deadline);
            }
        } catch (CancelledException $e) {
            throw new ImapConnectionTimedOutException('Stream timed out, no response', previous: $e);
        }

        return $this->take($end + 1);
    }

    /**
     * Read the next chunk or close the connection on EOF.
     */
    protected function readChunk(TimeoutCancellation $deadline): string
    {
        try {
            do {
                $deadline->throwIfRequested();
                $chunk = $this->socket->read($deadline);
            } while ($chunk === '');
        } catch (StreamException) {
            $chunk = null;
        }

        if ($chunk === null) {
            $this->close();

            throw new ImapConnectionClosedException('Server closed the connection (EOF)');
        }

        return $chunk;
    }

    /**
     * Keep any bytes after the requested line or literal for the next read.
     */
    protected function take(int $length): string
    {
        $data = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, $length);

        return $data;
    }

    /**
     * {@inheritDoc}
     */
    public function fwrite(#[SensitiveParameter] string $data): int|false
    {
        if (! $this->opened()) {
            return false;
        }

        $socket = $this->socket;
        $length = strlen($data);
        $chunkSize = 64 * 1024;

        for ($offset = 0; $offset < $length; $offset += $chunkSize) {
            // AMP writes cannot be cancelled, so close only the socket that stalled.
            $timer = EventLoop::delay($this->timeout, $socket->close(...));

            try {
                $socket->write(substr($data, $offset, $chunkSize));
            } catch (StreamException) {
                if ($this->socket === $socket) {
                    $this->close();
                } else {
                    $socket->close();
                }

                return false;
            } finally {
                EventLoop::cancel($timer);
            }
        }

        return $length;
    }

    /**
     * {@inheritDoc}
     */
    public function meta(): array
    {
        if (! $this->socket) {
            return [];
        }

        $meta = ['eof' => ! $this->socket->isReadable()];

        if ($this->socket->getTlsState() === TlsState::Enabled) {
            $meta['crypto']['protocol'] = $this->socket->getTlsInfo()?->getVersion();
        }

        return $meta;
    }

    /**
     * {@inheritDoc}
     */
    public function opened(): bool
    {
        return $this->socket && ! $this->socket->isClosed();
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
        $this->timeout = $seconds;

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function setReadDeadline(?float $deadline): void
    {
        $this->readDeadline = $deadline === null
            ? null
            : new TimeoutCancellation(max(0, $deadline - hrtime(true) / 1_000_000_000));
    }

    /**
     * {@inheritDoc}
     */
    public function setCrypto(bool $enabled, ?int $method): bool|int
    {
        if (! $this->opened()) {
            return false;
        }

        if ($enabled && $method !== null && $method !== STREAM_CRYPTO_METHOD_TLS_CLIENT) {
            throw new InvalidArgumentException('AmpStream only supports the default TLS client method.');
        }

        // A reply buffered before STARTTLS must never be trusted after the upgrade.
        if ($this->buffer !== '') {
            $this->close();

            throw new ImapConnectionFailedException('Unexpected buffered data during TLS negotiation.');
        }

        $timeout = new TimeoutCancellation($this->timeout);

        try {
            if ($enabled) {
                $this->socket->setupTls($timeout);
            } else {
                $this->socket->shutdownTls($timeout);
            }
        } catch (CancelledException|StreamException $e) {
            $this->close();

            throw new ImapConnectionFailedException('TLS negotiation failed.', previous: $e);
        }

        return true;
    }

    /**
     * Build the TLS context for both implicit TLS and STARTTLS.
     */
    protected function tlsContext(string $host, #[SensitiveParameter] array $options): ClientTlsContext
    {
        $ssl = $options['ssl'] ?? [];

        if (isset($options['tcp']['proxy']) || isset($ssl['proxy'])) {
            throw new InvalidArgumentException('AmpStream does not support proxy connections.');
        }

        $supported = ['verify_peer', 'verify_peer_name', 'peer_name', 'cafile', 'capath'];

        if ($unsupported = array_diff(array_keys($ssl), $supported)) {
            throw new InvalidArgumentException('Unsupported AmpStream TLS options: '.implode(', ', $unsupported));
        }

        if (! ($ssl['verify_peer'] ?? true) || ! ($ssl['verify_peer_name'] ?? true)) {
            throw new InvalidArgumentException('AmpStream requires certificate and hostname verification.');
        }

        return (new ClientTlsContext($ssl['peer_name'] ?? trim($host, '[]')))
            ->withCaFile($ssl['cafile'] ?? null)
            ->withCaPath($ssl['capath'] ?? null);
    }
}
