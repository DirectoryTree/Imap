<?php

namespace DirectoryTree\Imap\Connection;

use Closure;
use DirectoryTree\Imap\Collections\ResponseCollection;
use DirectoryTree\Imap\Connection\Responses\ContinuationResponse;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\ReadDeadlineInterface;
use DirectoryTree\Imap\Connection\Streams\StreamInterface;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use Generator;
use LogicException;

class IdleSession
{
    /**
     * Whether the session still owns the connection.
     */
    protected bool $active = true;

    /**
     * The read timeout to restore when IDLE releases the connection.
     */
    protected int $timeout;

    /**
     * Whether the server has acknowledged IDLE with a continuation.
     */
    protected bool $ready = false;

    /**
     * Whether response consumption has started.
     */
    protected bool $started = false;

    /**
     * Updates not yet delivered to the caller.
     *
     * @var UntaggedResponse[]
     */
    protected array $pending = [];

    /**
     * The deadline for receiving updates or finishing the IDLE exchange.
     */
    protected float $deadline;

    /**
     * Create an IDLE session on the connection.
     *
     * @param  Closure(): Response  $read
     * @param  Closure(): void  $done
     */
    public function __construct(
        protected TaggedCommand $command,
        protected ConnectionInterface $connection,
        protected StreamInterface $stream,
        protected Closure $read,
        protected Closure $done,
    ) {
        $this->timeout = $stream->timeout();
    }

    /**
     * Determine whether this session still owns the connection.
     */
    public function active(): bool
    {
        return $this->active;
    }

    /**
     * Invalidate the session when its connection is closed.
     */
    public function invalidate(): void
    {
        $this->active = false;
        $this->pending = [];
    }

    /**
     * Yield unsolicited updates until completion or the renewal deadline.
     *
     * Finish the session or disconnect before sending another command.
     *
     * @param  int  $timeout  The renewal interval in seconds.
     * @return Generator<int, UntaggedResponse>
     */
    public function responses(int $timeout = 300): Generator
    {
        if ($this->started) {
            throw new LogicException('IDLE responses may only be consumed once.');
        }

        $this->started = true;
        $this->deadline = $this->now() + max($timeout, 1);

        while ($this->active) {
            if ($this->ready) {
                if ($this->now() >= $this->deadline) {
                    return;
                }

                if ($this->pending) {
                    yield array_shift($this->pending);

                    continue;
                }
            }

            $response = $this->receive();

            if ($response instanceof UntaggedResponse) {
                $this->pending[] = $response;
            }
        }
    }

    /**
     * Finish IDLE and return updates not yet delivered to the caller.
     *
     * @param  int  $timeout  The time allowed to complete the exchange, in seconds.
     */
    public function finish(int $timeout = 30): ResponseCollection
    {
        if (! $this->active) {
            return new ResponseCollection;
        }

        // Completion has its own deadline, separate from the renewal interval.
        $this->deadline = $this->now() + $timeout;

        try {
            while ($this->active && ! $this->ready) {
                if (($response = $this->receive()) instanceof UntaggedResponse) {
                    $this->pending[] = $response;
                }
            }

            if ($this->active) {
                ($this->done)();
            }

            $responses = $this->pending;

            $this->pending = [];

            while ($this->active) {
                if (($response = $this->receive()) instanceof UntaggedResponse) {
                    $responses[] = $response;
                }
            }

            return new ResponseCollection($responses);
        } finally {
            if ($this->active) {
                $this->connection->disconnect();
            }
        }
    }

    /**
     * Get the monotonic time in seconds.
     */
    protected function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }

    /**
     * Read a response and advance the IDLE protocol state.
     */
    protected function receive(): Response
    {
        $remaining = (int) ceil($this->deadline - $this->now());

        $this->stream->setTimeout(max(1, $remaining));

        try {
            if ($remaining <= 0) {
                throw new ImapConnectionTimedOutException('IDLE session timed out');
            }

            if ($this->stream instanceof ReadDeadlineInterface) {
                $this->stream->setReadDeadline($this->deadline);
            }

            $response = ($this->read)();
        } catch (ImapConnectionTimedOutException $e) {
            if ($this->active && ! $this->ready) {
                $this->connection->disconnect();

                throw new ImapConnectionClosedException('Timed out waiting for the IDLE continuation', previous: $e);
            }

            throw $e;
        } catch (ImapConnectionClosedException $e) {
            if ($this->active) {
                $this->connection->disconnect();
            }

            throw $e;
        } finally {
            if ($this->stream instanceof ReadDeadlineInterface
                && ($this->active || (isset($response) && $this->command->isCompletedBy($response)))) {
                $this->stream->setReadDeadline(null);
            }
        }

        if ($response instanceof ContinuationResponse) {
            $this->ready = true;
        } elseif ($this->command->isCompletedBy($response)) {
            $this->active = false;
            $this->stream->setTimeout($this->timeout);

            if (! $response->successful()) {
                throw ImapCommandException::make($this->command, $response);
            }
        } elseif ($response instanceof UntaggedResponse && $response->is(ImapResponseType::Bye)) {
            $this->connection->disconnect();

            throw new ImapConnectionClosedException((string) $response);
        }

        return $response;
    }
}
