<?php

use DirectoryTree\Imap\Connection\Buffers\LiteralBufferInterface;
use DirectoryTree\Imap\Connection\Buffers\StreamBuffer;
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\IdleSession;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\ImapTokenizer;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Streams\StreamInterface;
use DirectoryTree\Imap\Connection\TaggedCommand;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;

class TimedIdleSession extends IdleSession
{
    public float $time = 0;

    protected function now(): float
    {
        return $this->time;
    }
}

test('idle completion uses the supplied timeout', function (?int $timeout, int $expected, bool $consume) {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS', 'TAG1 OK IDLE completed']);
    $connection = new class($stream) extends ImapConnection
    {
        protected function newIdleSession(TaggedCommand $command): TimedIdleSession
        {
            return new TimedIdleSession(
                command: $command,
                connection: $this,
                stream: $this->stream,
                read: $this->read(...),
                done: fn () => $this->write('DONE', $command->redaction),
            );
        }
    };

    try {
        $connection->connect('localhost');
        $session = $connection->idle();

        if ($consume) {
            $responses = $session->responses(300);
            $responses->current();
            $session->time += 301;

            $responses->next();

            expect($responses->valid())->toBeFalse();
        }

        $timeout === null ? $session->finish() : $session->finish($timeout);

        $stream->assertTimeoutSet($expected);
        expect($stream->timeout())->toBe(30);
        expect($session->active())->toBeFalse();
        $stream->assertWritten('DONE');
    } finally {
        $connection->disconnect();
    }
})->with([
    'default before continuation' => [null, 30, false],
    'short before continuation' => [5, 5, false],
    'long before continuation' => [90, 90, false],
    'short after renewal deadline' => [5, 5, true],
    'long after renewal deadline' => [90, 90, true],
]);

test('an idle session owns the connection until it finishes', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS', 'TAG1 OK IDLE completed', 'TAG2 OK NOOP completed']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();

    expect(fn () => $connection->noop())->toThrow(LogicException::class);
    expect(fn () => $connection->idle())->toThrow(LogicException::class);

    $responses = $session->responses();
    $responses->current();

    expect(fn () => $connection->noop())->toThrow(LogicException::class);
    expect(fn () => $connection->logout())->toThrow(LogicException::class);
    $stream->assertNotWritten('LOGOUT');
    expect($session->active())->toBeTrue();
    expect($session->finish())->toBeEmpty();
    expect($session->active())->toBeFalse();
    expect($connection->noop()->successful())->toBeTrue();
});

test('destroying a connection during IDLE closes the stream without sending LOGOUT', function () {
    $stream = new FakeStream;
    $stream->feed('* PREAUTH Ready');
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $connection->idle();

    unset($connection);
    gc_collect_cycles();

    $stream->assertNotWritten('LOGOUT');
    expect($stream->opened())->toBeFalse();
});

test('a session can finish before its responses are consumed', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '* 4 EXISTS', '+ idling', '* 3 EXPUNGE', 'TAG1 OK IDLE completed']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();

    expect(array_map('strval', $session->finish()->all()))->toBe([
        '* 4 EXISTS', '* 3 EXPUNGE',
    ]);
    expect(iterator_to_array($session->responses()))->toBeEmpty();
    $stream->assertWritten('DONE');
});

test('a session rejects competing response consumers', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $responses = $session->responses();
    $responses->current();

    expect(fn () => $session->responses()->current())->toThrow(LogicException::class);
    $connection->disconnect();
});

test('a disconnected session cannot consume responses from a new session', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $responses = $session->responses();
    $responses->current();
    $connection->disconnect();

    $stream->feed(['* PREAUTH Welcome back', '+ idling', '* 5 EXISTS', 'TAG2 OK IDLE completed']);
    $connection->connect('localhost');
    $nextSession = $connection->idle();

    expect($session->active())->toBeFalse();
    expect($session->finish())->toBeEmpty();
    $responses->next();
    expect($responses->valid())->toBeFalse();
    expect(array_map('strval', $nextSession->finish()->all()))->toBe(['* 5 EXISTS']);
});

test('a failed literal write during IDLE closes the connection without sending DONE', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', '+ idling', '* 3 FETCH (UID 42 BODY[] {70000}']);
    $stream->feedRaw(str_repeat('x', 70000).")\r\n");

    $connection = new class($stream) extends ImapConnection
    {
        protected function newTokenizer(StreamInterface $stream): ImapTokenizer
        {
            return new class($stream) extends ImapTokenizer
            {
                protected function newLiteralBuffer(int $length): LiteralBufferInterface
                {
                    return new class($this->literalChunks($length)) extends StreamBuffer
                    {
                        protected function write(string $chunk): void
                        {
                            throw new ImapStreamException('Temporary storage full');
                        }
                    };
                }
            };
        }
    };

    $connection->connect('localhost');
    $session = $connection->idle();

    expect(fn () => $session->responses()->current())->toThrow(ImapStreamException::class, 'Temporary storage full');
    expect($session->active())->toBeFalse()
        ->and($connection->connected())->toBeFalse()
        ->and($session->finish())->toBeEmpty();

    $stream->assertNotWritten('DONE');
});

test('a failed DONE write invalidates the session and closes the connection', function () {
    $stream = new class extends FakeStream
    {
        public function fwrite(string $data): int|false
        {
            return $data === "DONE\r\n" ? false : parent::fwrite($data);
        }
    };
    $stream->feed(['* PREAUTH Welcome', '+ idling']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();

    expect(fn () => $session->finish())->toThrow(ImapStreamException::class);
    expect($session->active())->toBeFalse();
    expect($connection->connected())->toBeFalse();
});

test('a failure logging DONE closes the connection without sending DONE again', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', '+ idling']);
    $connection = new ImapConnection($stream, new class extends FakeLogger
    {
        public function sent(string $message): void
        {
            if ($message === 'DONE') {
                throw new RuntimeException('Logging failed');
            }
        }
    });
    $connection->connect('localhost');
    $session = $connection->idle();

    expect(fn () => $session->finish())->toThrow(RuntimeException::class, 'Logging failed');
    expect($connection->connected())->toBeFalse();
    expect($session->active())->toBeFalse();
    expect($session->finish())->toBeEmpty();
    $stream->assertWritten('DONE');
    $stream->assertNotWritten('DONE');
});

test('a missing done acknowledgement invalidates the session and closes the connection', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $responses = $session->responses();
    $responses->current();
    $stream->setMeta('timed_out', true);

    expect(fn () => $session->finish())->toThrow(ImapConnectionTimedOutException::class);
    expect($session->active())->toBeFalse();
    expect($connection->connected())->toBeFalse();
    expect($session->finish())->toBeEmpty();
    $stream->assertWritten('DONE');
});

test('idle preserves updates before continuation and while ending', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome',
        '* 4 EXISTS',
        '+ idling',
        '* 2 FETCH (FLAGS (\\Seen))',
        '* 3 EXPUNGE',
        '* VANISHED 8:9',
        'TAG1 OK IDLE completed',
        'TAG2 OK NOOP completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $idle = $session->responses(30);

    expect((string) $idle->current())->toBe('* 4 EXISTS');
    $idle->next();
    expect((string) $idle->current())->toBe('* 2 FETCH (FLAGS (\\Seen))');

    $pending = $session->finish();
    expect(array_map('strval', $pending->all()))->toBe([
        '* 3 EXPUNGE', '* VANISHED 8:9',
    ]);
    expect($connection->noop()->successful())->toBeTrue();
    expect($session->finish())->toBeEmpty();
    $stream->assertWritten('DONE');
    $stream->assertWritten('TAG2 NOOP');
});

test('response listeners observe the entire idle exchange without consuming updates', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        '+ idling',
        '* OK [ALERT] Quota exceeded',
        'TAG1 OK IDLE completed',
    ]);
    $connection->connect('localhost');

    $messages = [];
    $connection->listen(function (ResponseReceived $event) use (&$messages) {
        $messages[] = $event->response->text();
    });

    $session = $connection->idle();

    expect((string) $session->responses()->current())->toBe('* OK [ALERT] Quota exceeded');
    expect($session->finish())->toBeEmpty();
    expect($messages)->toBe(['idling', 'Quota exceeded', 'IDLE completed']);
});

test('idle rejection is reported immediately', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', 'TAG1 NO IDLE unavailable']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    $session = $connection->idle();

    expect(fn () => iterator_to_array($session->responses(30)))->toThrow(ImapCommandException::class);
    $stream->assertNotWritten('DONE');
});

test('idle reports server shutdown as a closed connection', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* BYE Server shutting down']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    $session = $connection->idle();

    expect(fn () => iterator_to_array($session->responses(30)))
        ->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');

    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');
    expect($session->finish())->toBeEmpty();
    $stream->assertNotWritten('DONE');
});

test('idle responses retain distinct generator keys across continuation', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome', '* 4 EXISTS', '+ idling', '* 3 EXPUNGE', 'TAG1 OK IDLE completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    $session = $connection->idle();
    $responses = iterator_to_array($session->responses(30));

    expect(array_map(fn (UntaggedResponse $response) => (string) $response, $responses))->toBe([
        '* 4 EXISTS', '* 3 EXPUNGE',
    ]);
});

test('idle waits only once for an update when the mailbox is quiet', function () {
    $stream = new class extends FakeStream
    {
        public int $timedOutReads = 0;

        public function fgets(): string|false
        {
            $line = parent::fgets();

            if ($line === false) {
                $this->timedOutReads++;
            }

            return $line;
        }
    };
    $stream->feed(['* PREAUTH Ready', '+ idling'])->timeoutWhenEmpty();
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();

    expect(fn () => $session->responses(30)->current())->toThrow(ImapConnectionTimedOutException::class);
    expect($stream->timedOutReads)->toBe(1);
    expect($session->active())->toBeTrue();

    $connection->disconnect();
});

test('idle can finish after a read timeout without losing queued changes', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $idle = $session->responses(30);
    $idle->current();
    $stream->setMeta('timed_out', true);

    expect(fn () => $idle->next())->toThrow(ImapConnectionTimedOutException::class);

    $stream->setMeta('timed_out', false);
    $stream->feed(['* 3 EXPUNGE', 'TAG1 OK IDLE completed']);

    expect((string) $session->finish()->first())->toBe('* 3 EXPUNGE');
    $stream->assertWritten('DONE');
});

test('idle preserves a timeout thrown by a listener on the continuation', function () {
    $connection = ImapConnection::fake(['* PREAUTH Welcome', '+ idling']);
    $connection->connect('localhost');

    $exception = new ImapConnectionTimedOutException('Listener timed out');
    $connection->listen(fn () => throw $exception);

    $session = $connection->idle();

    expect(fn () => $session->responses()->current())
        ->toThrow(fn (ImapConnectionTimedOutException $e) => expect($e)->toBe($exception));

    expect($session->active())->toBeFalse();
    expect($connection->connected())->toBeFalse();
});

test('a timeout before continuation closes the ambiguous session', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed('* PREAUTH Welcome');
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $stream->setMeta('timed_out', true);

    $session = $connection->idle();

    expect(fn () => iterator_to_array($session->responses(30)))->toThrow(ImapConnectionClosedException::class);
    expect($connection->connected())->toBeFalse();
    expect($session->finish())->toBeEmpty();
    $stream->assertNotWritten('DONE');
});

test('failed idle completion is surfaced by finish', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome', '+ idling', '* 4 EXISTS', 'TAG1 NO IDLE failed']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $idle = $session->responses(30);
    $idle->current();

    expect(fn () => $session->finish())->toThrow(ImapCommandException::class);
    expect($session->finish())->toBeEmpty();
});

test('finish preserves pre-continuation updates not yet consumed by the generator', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome', '* 4 EXISTS', '* 2 EXPUNGE', '+ idling',
        '* 3 EXISTS', 'TAG1 OK IDLE completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $session = $connection->idle();
    $idle = $session->responses(30);

    expect((string) $idle->current())->toBe('* 4 EXISTS');
    expect(array_map('strval', $session->finish()->all()))->toBe([
        '* 2 EXPUNGE', '* 3 EXISTS',
    ]);
    $idle->next();
    expect($idle->valid())->toBeFalse();
});

test('the connection releases the IDLE handle when the exchange ends', function (string $status) {
    $connection = ImapConnection::fake(['* PREAUTH Ready', '+ idling', "TAG1 $status IDLE completed"]);
    $connection->connect('imap.example.com');

    $idle = $connection->idle();
    $handle = WeakReference::create($idle);

    if ($status === 'OK') {
        $idle->finish();
    } else {
        expect(fn () => $idle->finish())->toThrow(ImapCommandException::class);
    }

    unset($idle);

    expect($handle->get())->toBeNull();
})->with(['OK', 'NO', 'BAD']);

test('idle restores the previous read timeout when the server ends the session', function (bool $finish, string $status) {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Welcome', '+ idling', "TAG1 {$status} IDLE completed", 'TAG2 OK NOOP completed']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost', options: ['timeout' => 45]);
    $stream->setTimeout(37);
    $session = $connection->idle();
    $complete = fn () => $finish ? $session->finish(90) : iterator_to_array($session->responses(300));

    try {
        if ($status === 'NO') {
            expect($complete)->toThrow(ImapCommandException::class);
        } else {
            $complete();
        }

        expect($session->active())->toBeFalse();
        expect($stream->timeout())->toBe(37);
        $connection->noop();
        expect($stream->timeout())->toBe(37);
    } finally {
        $connection->disconnect();
    }
})->with([
    'normal completion' => [true, 'OK'],
    'failed completion' => [true, 'NO'],
    'server-ended session' => [false, 'OK'],
    'server-rejected session' => [false, 'NO'],
]);
