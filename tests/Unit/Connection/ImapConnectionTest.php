<?php

use DirectoryTree\Imap\AppendResult;
use DirectoryTree\Imap\Authentication;
use DirectoryTree\Imap\Authentication\External;
use DirectoryTree\Imap\Authentication\XOAuth2;
use DirectoryTree\Imap\Connection\CommandArgumentFormatter;
use DirectoryTree\Imap\Connection\ConnectionInterface;
use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\ImapCommandArgument;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Responses\Response;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Responses\UntaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Streams\ImapStream;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapResponseCode;
use DirectoryTree\Imap\Enums\ImapResponseType;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionFailedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;
use DirectoryTree\Imap\ExpungeResult;
use DirectoryTree\Imap\Fetch\ChangedSince;
use DirectoryTree\Imap\Fetch\ModifierInterface;
use DirectoryTree\Imap\FetchResult;
use DirectoryTree\Imap\RequiresEnablementInterface;
use DirectoryTree\Imap\StoreResult;

use function PHPUnit\Framework\fail;

test('store rejects injected flags before writing to the stream', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->store(1, ["Seen)\r\nX1 CREATE Injected\r\nX2 NOOP ("]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('append rejects injected flags before writing to the stream', function () {
    $stream = new FakeStream;
    $stream->open();

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->append('INBOX', "Subject: Test\r\n\r\nBody", ["Seen)\r\nX1 NOOP ("]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG1');
});

test('search validates all tokens before writing a literal command', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK SELECT completed']);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['TEXT', ['{5}', 'hello'], "\r\nX1 NOOP"]))
        ->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('TAG2');
});

test('search rejects a mismatched literal byte count before writing', function (string $marker) {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK SELECT completed']);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['TEXT', [$marker, 'café']]))
        ->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('TAG2');
})->with(['{4}', '{6+}']);

test('search rejects NUL bytes in literals before writing', function (string $marker) {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', 'TAG1 OK SELECT completed', '+ Ready for message']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['TEXT', [$marker, "A\0B"]]))
        ->toThrow(InvalidArgumentException::class);

    $stream->assertNotWritten('TAG2');
})->with(['{3}', '{3+}']);

test('invalid literal arguments are never retained on the connection', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK SELECT completed']);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->search(['TEXT', ['invalid-marker', 'sensitive-text']]))
        ->toThrow(InvalidArgumentException::class);

    expect(var_export($connection, true))->not->toContain('sensitive-text');
});

test('only the server can set the \Recent flag', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 7 FLAGS (\Recent Recent))',
        'TAG2 OK STORE completed',
    ]);
    $connection->connect('localhost');
    $connection->select();

    expect(fn () => $connection->store(7, '\\Recent'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $connection->append('INBOX', 'Message', ['\\Seen', '\\rEcEnT']))
        ->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('TAG2');

    $result = $connection->store(7, 'Recent', silent: false);

    $connection->stream()->assertWritten('TAG2 UID STORE 7 +FLAGS (Recent)');
    expect($result->messages()->first()->flags())->toBe(['\\Recent', 'Recent']);
});

test('store accepts system flags and custom keywords', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed(['* PREAUTH Welcome to IMAP', 'TAG1 OK SELECT completed', 'TAG2 OK STORE completed']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $connection->store(1, ['\\Seen', 'Important', '$Junk']);

    $stream->assertWritten('TAG2 UID STORE 1 +FLAGS.SILENT (\\Seen Important $Junk)');
});

test('raw command arguments reject injected commands before writing', function (string $method, array $arguments) {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK SELECT completed']);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->{$method}(...$arguments))->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('TAG2');
})->with([
    ['status', ['INBOX', ["MESSAGES)\r\nX1 NOOP"]]],
    ['fetch', [1, ["BODY[1]\r\nX1 NOOP"]]],
    ['fetch', [["1\r\nX1 NOOP"], ['FLAGS']]],
    ['copy', [["1\r\nX1 NOOP"], 'Archive']],
    ['move', [["1\r\nX1 NOOP"], 'Archive']],
    ['store', [["1\r\nX1 NOOP"], ['\\Seen']]],
    ['store', [1, ['\\Seen'], "+FLAGS\r\nX1 NOOP"]],
]);

test('the connection redacts login credentials and logs the IDLE exchange', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 OK Logged in',
        '+ idling',
        '* 4 EXISTS',
        'TAG2 OK IDLE completed',
    ]);
    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('localhost', options: ['encryption' => 'tls']);
    $connection->login('user', 'secret');

    $response = $connection->idle()->finish()->first();

    expect($response)->toBeInstanceOf(UntaggedResponse::class);
    expect((string) $response)->toBe('* 4 EXISTS');
    $logger->assertSent('[redacted]');
    $logger->assertNotSent('TAG1 LOGIN "user" "secret"');
    $logger->assertSent('DONE');
    $logger->assertReceived('* OK [CAPABILITY IMAP4rev1] Welcome');
    $logger->assertReceived('* 4 EXISTS');
    $stream->assertWritten("TAG1 LOGIN \"user\" \"secret\"\r\n");
    $stream->assertWritten("DONE\r\n");
});

test('response listeners observe subsequent replies without changing the command result', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        '* OK [Alert] Mailbox  almost full (95%',
        '* 4 EXISTS',
        'TAG1 OK [ALERT] Maintenance tonight',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $events = [];
    $alerts = [];

    $connection->listen(function (ResponseReceived $event) use (&$events) {
        $events[] = $event;
    })->listen(function (ResponseReceived $event) use (&$alerts) {
        if ($event->encrypted && $event->response->code()?->is(ImapResponseCode::Alert)) {
            $alerts[] = $event;
        }
    });

    $completion = $connection->noop();

    expect($events)->toHaveCount(3);
    expect($events[0]->response->text())->toBe('Mailbox  almost full (95%');
    expect($events[1]->response->name())->toBe('EXISTS');
    expect($events[1]->response->text())->toBeNull();
    expect($events[2]->response)->toBe($completion);
    expect($alerts)->toBe([$events[0], $events[2]]);
});

test('a listener cannot reconnect until the current command returns', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 IDLE] Ready',
        'TAG1 OK First reply',
        '* OK Reconnected',
        'TAG2 OK Second reply',
    ]);
    $connection->connect('imap.example.com');
    $connection->listen(function (ResponseReceived $event) use ($connection) {
        if ($event->response instanceof TaggedResponse && $event->response->tag()->is('TAG1')) {
            expect(fn () => $connection->connect('other.example.com'))->toThrow(LogicException::class);
        }
    });

    expect($connection->noop()->text())->toBe('First reply');
    expect($connection->capabilities()->isAdvertised('IDLE'))->toBeTrue();

    expect($connection->connect('other.example.com')->text())->toBe('Reconnected');
    expect($connection->noop()->text())->toBe('Second reply');
});

test('response listeners receive the encryption state at the time of each reply', function () {
    $connection = ImapConnection::fake([
        '* OK Welcome',
        'TAG1 OK Begin TLS negotiation',
        'TAG2 OK Authenticated',
        'TAG3 NO [ALERT] Mailbox unavailable',
    ]);

    $responses = [];
    $connection->listen(function (ResponseReceived $event) use (&$responses) {
        $responses[] = [$event->response->text(), $event->encrypted];
    });

    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);
    $connection->authenticate('XOAUTH2', 'token')->current();

    expect(fn () => $connection->select('INBOX'))->toThrow(ImapCommandException::class);
    expect($responses)->toBe([
        ['Welcome', false],
        ['Begin TLS negotiation', false],
        ['Authenticated', true],
        ['Mailbox unavailable', true],
    ]);
});

test('a failing response listener closes the connection before unread replies can be reused', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* OK [ALERT] Mailbox almost full',
        '* SEARCH 42',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $connection->listen(function (ResponseReceived $event) {
        throw new RuntimeException('Listener failed');
    });

    expect(fn () => $connection->search(['UNSEEN']))->toThrow(RuntimeException::class, 'Listener failed');
    expect($connection->connected())->toBeFalse();
});

test('partial writes preserve the complete APPEND command and message literal', function () {
    $stream = new class extends FakeStream
    {
        public array $written = [];

        public function fwrite(string $data): int|false
        {
            return parent::fwrite(substr($data, 0, 2));
        }
    };
    $stream->feed(['* PREAUTH Ready', '+ Ready for message', 'TAG1 OK APPEND completed']);

    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('localhost');
    $connection->append('INBOX', 'Café');

    $command = 'TAG1 APPEND "INBOX" {5}';

    expect(implode('', $stream->written))->toBe($command."\r\nCafé\r\n");
    $logger->assertSent($command);
    $logger->assertSent('Café');
});

test('a failed write closes the connection without logging the incomplete command', function (int|false $result) {
    $stream = new class([3, $result]) extends FakeStream
    {
        public function __construct(
            protected array $writes
        ) {}

        public function fwrite(string $data): int|false
        {
            return array_shift($this->writes);
        }
    };
    $stream->feed(['* OK Ready', 'TAG1 OK NOOP completed']);

    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('localhost');

    expect(fn (): TaggedResponse => $connection->noop())->toThrow(ImapStreamException::class);
    expect($connection->connected())->toBeFalse();
    $logger->assertNotSent('TAG1 NOOP');
})->with([0, false]);

test('a failed write preserves the stream error for an unredacted command', function () {
    $stream = new class extends FakeStream
    {
        public function fwrite(string $data): int|false
        {
            throw new RuntimeException('Broken pipe');
        }
    };
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    expect(fn () => $connection->noop())->toThrow(RuntimeException::class, 'Broken pipe');
    expect($connection->connected())->toBeFalse();
});

test('connections keep protocol I/O internal', function (string $connection) {
    expect(array_intersect(get_class_methods($connection), ['send', 'read', 'write', 'stream']))->toBeEmpty();
})->with([ConnectionInterface::class, ImapConnection::class]);

test('connect success', function () {
    $stream = new FakeStream;

    $stream->feed('* Ok Welcome to IMAP');

    $connection = new ImapConnection($stream);

    expect($connection->connected())->toBeFalse();

    $greeting = $connection->connect('imap.example.com', 143);

    expect($connection->connected())->toBeTrue();
    expect($greeting->name())->toBe('OK');
});

test('a pre-authenticated connection can select a mailbox immediately', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PreAuth [CAPABILITY IMAP4rev1] Already authenticated',
        '* 0 EXISTS',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $greeting = $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect($greeting->name())->toBe('PREAUTH');
    expect($greeting->code()->values())->toBe(['CAPABILITY', 'IMAP4rev1']);

    $connection->select('INBOX');

    $stream->assertWritten('TAG1 SELECT "INBOX"');
});

test('connect returns the original greeting after STARTTLS', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Welcome',
        'TAG1 OK Begin TLS negotiation',
    ]);

    $connection = new ImapConnection($stream);
    $greeting = $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);

    expect((string) $greeting)->toBe('* OK Welcome');

    $stream->assertWritten('TAG1 STARTTLS');
});

test('connect closes a pre-authenticated connection when STARTTLS is required', function () {
    $stream = new FakeStream;
    $stream->feed('* PREAUTH Already authenticated');

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->connect('imap.example.com', options: ['encryption' => 'starttls']))
        ->toThrow(ImapConnectionFailedException::class);

    expect($connection->connected())->toBeFalse();

    $stream->assertNotWritten('STARTTLS');
});

test('connect rejects client certificates on a plaintext connection', function () {
    $stream = new FakeStream;

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->connect('imap.example.com', options: [
        'tls' => ['local_cert' => '/path/to/client.pem'],
    ]))->toThrow(InvalidArgumentException::class, 'TLS options require an encrypted connection.');

    expect($stream->opened())->toBeFalse();
});

test('failed connection redacts TLS options in the stack trace', function (string $encryption, string $exception, array $frames) {
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        $connection = new ImapConnection(new ImapStream);
        $connection->connect('127.0.0.1', 0, [
            'encryption' => $encryption,
            'tls' => ['passphrase' => 'test-passphrase'],
        ]);

        fail('The connection should have failed.');
    } catch (Throwable $e) {
        expect($e)->toBeInstanceOf($exception);

        foreach ($frames as $method => $argument) {
            $frame = array_values(array_filter($e->getTrace(), fn (array $frame) => $frame['function'] === $method))[0];

            expect($frame['args'][$argument])->toBeInstanceOf(SensitiveParameterValue::class);
        }
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
})->with([
    ['tls', ImapConnectionFailedException::class, ['open' => 4, 'connect' => 2]],
    ['tcp', InvalidArgumentException::class, ['getTlsOptions' => 1, 'getSocketOptions' => 1, 'connect' => 2]],
]);

test('connect closes the stream when the server rejects required STARTTLS', function () {
    $connection = ImapConnection::fake(['* OK Ready', 'TAG1 NO TLS unavailable']);

    expect(fn () => $connection->connect('imap.example.com', options: ['encryption' => 'starttls']))
        ->toThrow(ImapCommandException::class, 'TLS unavailable');

    expect($connection->connected())->toBeFalse();
});

test('connect closes the stream if the greeting times out', function () {
    $connection = ImapConnection::fake();
    $connection->stream()->timeoutWhenEmpty();

    expect(fn () => $connection->connect('imap.example.com'))->toThrow(ImapConnectionTimedOutException::class);
    expect($connection->connected())->toBeFalse();
});

test('connect rejects an invalid greeting immediately', function (string $greeting) {
    $connection = ImapConnection::fake([$greeting, '* OK Ready']);

    expect(fn () => $connection->connect('imap.example.com'))->toThrow(ImapConnectionFailedException::class);
    expect($connection->connected())->toBeFalse();
})->with(['* BAD', 'TAG1 OK Unexpected']);

test('a BYE greeting explains the refusal and closes the stream on each connection', function (bool $reconnect) {
    $stream = new FakeStream;
    $connection = new ImapConnection($stream);

    if ($reconnect) {
        $stream->feed(['* OK Ready', 'TAG1 OK Completed']);
        $connection->connect('imap.example.com');
        $connection->noop();
        $connection->disconnect();
    }

    $stream->feed('* BYE Too many connections');

    expect(fn () => $connection->connect('imap.example.com'))
        ->toThrow(ImapConnectionFailedException::class, '* BYE Too many connections');

    expect($connection->connected())->toBeFalse();
})->with([false, true]);

test('login requires TLS before sending any commands', function () {
    $connection = ImapConnection::fake(['* OK Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->login('user', 'secret'))->toThrow(LogicException::class, 'TLS');

    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertNotWritten('LOGIN');
});

test('login requests capabilities when the greeting omits them', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1',
        'TAG1 OK CAPABILITY completed',
        'TAG2 OK Logged in',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect($connection->login('foo', 'bar')->successful())->toBeTrue();

    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertWritten('TAG2 LOGIN "foo" "bar"');
});

test('login failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 BAD Authentication failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $connection->login('foo', 'bar');
})->throws(ImapCommandException::class, 'IMAP command "LOGIN" failed. Response: "TAG1 BAD Authentication failed"');

test('login redacts credentials when the server rejects a literal', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 NO Authentication unavailable',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('username', 'café-password'))
        ->toThrow(ImapCommandException::class, 'IMAP command "LOGIN" failed. Response: "TAG1 NO Authentication unavailable"');

    $stream->assertNotWritten('café-password');
});

test('login hides credentials in the stack trace when a literal contains a NUL byte', function () {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1] Ready']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $connection->login('username', "pass\0word"))
            ->toThrow(function (InvalidArgumentException $exception) {
                $arguments = array_column($exception->getTrace(), 'args');

                expect($arguments[0][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments[1][0])->toBeInstanceOf(SensitiveParameterValue::class);
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
});

test('a rejected login literal hides command arguments in the stack trace', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 NO Authentication unavailable',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn (): TaggedResponse => $connection->login('username', 'café-password'))
            ->toThrow(function (ImapCommandException $exception): void {
                $arguments = array_column($exception->getTrace(), 'args', 'function');

                expect($arguments['make'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments['assertContinuationResponse'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect(print_r($arguments, true))->not->toContain('café-password');
                expect($arguments['send'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments['execute'][0])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($arguments['login'][0])->toBeInstanceOf(SensitiveParameterValue::class);
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
});

test('a server shutdown preserves the BYE reason and reads pending replies', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Welcome',
        '* 4 EXISTS',
        '* BYE [ALERT] Server shutting down (maintenance',
        '* 3 EXPUNGE',
        'TAG2 OK Another command completed',
    ])->disconnectWhenEmpty();

    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->noop())
        ->toThrow(ImapConnectionClosedException::class, '* BYE [ALERT] Server shutting down (maintenance');

    expect($connection->connected())->toBeFalse();
    $logger->assertReceived('* 4 EXISTS');
    $logger->assertReceived('* 3 EXPUNGE');
    $logger->assertReceived('TAG2 OK Another command completed');
});

test('a failed read after BYE preserves the shutdown reason', function (string $failure) {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome', '* BYE Server restarting'])->{$failure}();

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->noop())
        ->toThrow(ImapConnectionClosedException::class, '* BYE Server restarting');

    expect($connection->connected())->toBeFalse();
})->with([
    'end of stream' => 'disconnectWhenEmpty',
    'timeout' => 'timeoutWhenEmpty',
]);

test('logout preserves the BYE reason if the server closes before its tagged completion', function () {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome', '* BYE Server shutting down'])->disconnectWhenEmpty();

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->logout())
        ->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');

    expect($connection->connected())->toBeFalse();
});

test('only implicit logout suppresses listener errors', function (bool $explicit) {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome', '* BYE Logging out', 'TAG1 OK Logged out']);

    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $connection->listen(fn () => throw new TypeError('Listener failed'));

    if ($explicit) {
        expect(fn () => $connection->logout())->toThrow(TypeError::class, 'Listener failed');
    } else {
        unset($connection);
    }

    $stream->assertWritten('TAG1 LOGOUT');
    expect($stream->opened())->toBeFalse();
})->with(['explicit' => true, 'implicit' => false]);

test('logout preserves a listener exception on the tagged response after BYE', function (string $exceptionClass) {
    $connection = ImapConnection::fake(['* OK Welcome', '* BYE Logging out', 'TAG1 OK Logged out']);
    $connection->connect('localhost');

    $exception = new $exceptionClass('Listener failed');
    $connection->listen(function (ResponseReceived $event) use ($exception) {
        if ($event->response instanceof TaggedResponse) {
            throw $exception;
        }
    });

    expect(fn () => $connection->logout())
        ->toThrow(fn (Exception $e) => expect($e)->toBe($exception));

    expect($connection->connected())->toBeFalse();
})->with([
    ImapResponseException::class,
    ImapConnectionClosedException::class,
]);

test('logout success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* BYE Logging out',
        'TAG1 OK Logged out',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->logout();

    $stream->assertWritten('TAG1 LOGOUT');
    expect($connection->connected())->toBeFalse();
});

test('logout failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Logout failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->logout())->toThrow(ImapCommandException::class);

    $stream->assertWritten('TAG1 LOGOUT');
    expect($connection->connected())->toBeFalse();
});

test('authenticate success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+',
        'TAG1 OK Authenticated',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    (new Authentication($connection, new XOAuth2('foo', 'bar')))->authenticate();

    $stream->assertWritten('TAG1 AUTHENTICATE XOAUTH2');
    $stream->assertWritten('dXNlcj1mb28BYXV0aD1CZWFyZXIgYmFyAQE=');
});

test('authenticate failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD Authentication failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    (new Authentication($connection, new XOAuth2('foo', 'bar')))->authenticate();
})->throws(ImapCommandException::class, 'IMAP command "AUTHENTICATE" failed. Response: "TAG1 BAD Authentication failed"');

test('external authentication sends the authorization identity after the continuation', function (string $user) {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome to IMAP', '+', 'TAG1 OK Authenticated']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect((new Authentication($connection, new External($user)))->authenticate()->successful())->toBeTrue();

    $stream->assertWritten("TAG1 AUTHENTICATE EXTERNAL\r\n");
    $stream->assertWritten(base64_encode($user)."\r\n");
})->with(['foo@example.com', '']);

test('external authentication stops if the server rejects the mechanism', function () {
    $stream = new FakeStream;
    $stream->feed(['* OK Welcome to IMAP', 'TAG1 NO Unsupported mechanism']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => (new Authentication($connection, new External('foo')))->authenticate())->toThrow(ImapCommandException::class);

    $stream->assertNotWritten(base64_encode('foo'));
});

test('external authentication requires a TLS connection', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => (new Authentication($connection, new External('foo')))->authenticate())->toThrow(LogicException::class);

    $stream->assertNotWritten('AUTHENTICATE');
});

test('failed authentication does not expose credentials in the stack trace', function (string $method) {
    // Arguments are left out of traces when this is enabled (as in php.ini-production), which would hide the leak.
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1] Welcome',
        'TAG1 NO [AUTHENTICATIONFAILED] Invalid credentials',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    try {
        if ($method === 'login') {
            $connection->login('foo', 'secret');
        } else {
            $connection->authenticate('XOAUTH2', 'secret')->current();
        }

        fail('The authentication should have failed.');
    } catch (ImapCommandException $e) {
        $frame = array_values(array_filter($e->getTrace(), fn (array $frame) => $frame['function'] === $method))[0];

        expect($frame['args'][1])->toBeInstanceOf(SensitiveParameterValue::class);
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
})->with(['login', 'authenticate']);

test('start tls success', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Begin TLS negotiation now',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->startTls();

    $stream->assertWritten('TAG1 STARTTLS');
});

test('start tls failure', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 BAD TLS negotiation failed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->startTls();
})->throws(ImapCommandException::class, 'IMAP command "STARTTLS" failed. Response: "TAG1 BAD TLS negotiation failed"');

test('start tls cannot negotiate encryption after BYE even with a tagged OK', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Welcome',
        '* BYE Server shutting down',
        'TAG1 OK Begin TLS negotiation',
    ]);

    $connection = new ImapConnection($stream);

    expect(fn () => $connection->connect('imap.example.com', options: ['encryption' => 'starttls']))
        ->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');

    expect($connection->connected())->toBeFalse();
});

test('start tls disconnects when encryption is not established', function (bool|int $result) {
    $stream = new class($result) extends FakeStream
    {
        public function __construct(
            protected bool|int $result
        ) {}

        public function setCrypto(bool $enabled, ?int $method): bool|int
        {
            return $this->result;
        }
    };

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK Begin TLS negotiation now',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->startTls())->toThrow(ImapConnectionFailedException::class);
    expect($connection->connected())->toBeFalse();

    $stream->assertWritten('TAG1 STARTTLS');
    $stream->assertNotWritten('LOGOUT');
})->with([false, 0]);

test('start tls disconnects and preserves the exception when encryption setup throws', function () {
    $stream = new class extends FakeStream
    {
        public function setCrypto(bool $enabled, ?int $method): bool|int
        {
            throw new RuntimeException('TLS setup failed');
        }
    };
    $stream->feed(['* OK Ready', 'TAG1 OK Begin TLS negotiation']);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->startTls())->toThrow(RuntimeException::class, 'TLS setup failed');
    expect($connection->connected())->toBeFalse();
    $stream->assertWritten('TAG1 STARTTLS');
});

test('done', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '+ idling',
        '* 1 EXISTS',
        'TAG1 OK Completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $session = $connection->idle();
    $idle = $session->responses(30);
    $idle->current();

    expect($session->finish())->toBeEmpty();

    $stream->assertWritten('DONE');
});

test('disconnect', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed('* OK Welcome to IMAP');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect($connection->connected())->toBeTrue();

    $connection->disconnect();

    expect($connection->connected())->toBeFalse();
});

test('select folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* 1 EXISTS',
        'TAG1 OK SELECT completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->select('INBOX');

    $stream->assertWritten('TAG1 SELECT "INBOX"');

    expect($result->responses()->untagged())->toHaveCount(1);
});

test('examine folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* 1 EXISTS',
        'TAG1 OK EXAMINE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->examine('INBOX');

    $stream->assertWritten('TAG1 EXAMINE "INBOX"');

    expect($result->responses()->untagged())->toHaveCount(1);
});

test('selected mailbox commands return their tagged reply and keep the connection open', function (string $method, string $command) {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        "TAG2 OK $command completed",
        'TAG3 OK NOOP completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $connection->select('INBOX');

    $response = $connection->{$method}();

    $stream->assertWritten("TAG2 $command\r\n");
    $stream->assertNotWritten('EXPUNGE');
    expect((string) $response)->toBe("TAG2 OK $command completed");
    expect($connection->noop()->successful())->toBeTrue();
})->with([
    ['check', 'CHECK'],
    ['close', 'CLOSE'],
    ['unselect', 'UNSELECT'],
]);

test('unselect never falls back to close when the server rejects it', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', 'TAG1 OK Selected', 'TAG2 BAD Unknown command']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');
    $connection->select('INBOX');

    expect(fn (): TaggedResponse => $connection->unselect())->toThrow(ImapCommandException::class);

    $stream->assertWritten("TAG2 UNSELECT\r\n");
    $stream->assertNotWritten('CLOSE');
    $stream->assertNotWritten('EXPUNGE');
});

test('status folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* STATUS "INBOX" (MESSAGES 10 UNSEEN 2 RECENT 0 UIDNEXT 11 UIDVALIDITY 123)',
        'TAG1 OK STATUS completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->status('INBOX');

    $stream->assertWritten('TAG1 STATUS "INBOX" (MESSAGES UNSEEN UIDNEXT UIDVALIDITY)');

    expect($response->is(ImapResponseType::Status))->toBeTrue();
});

test('status returns the requested mailbox while listeners receive both replies in order', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* STATUS Archive (MESSAGES 1 UIDNEXT 2 UNSEEN 1)',
        '* STATUS Spare (MESSAGES 0)',
        'TAG1 OK STATUS completed',
    ]);
    $connection->connect('imap.example.com');

    $replies = [];
    $connection->listen(function (ResponseReceived $event) use (&$replies) {
        $replies[] = $event->response;
    });

    $response = $connection->status('Spare', ['MESSAGES']);

    expect($response->toArray())->toBe(['*', 'STATUS', 'Spare', ['MESSAGES', '0']]);
    expect((string) $replies[0])->toBe('* STATUS Archive (MESSAGES 1 UIDNEXT 2 UNSEEN 1)');
    expect($replies[1])->toBe($response);
    expect((string) $replies[2])->toBe('TAG1 OK STATUS completed');
});

test('status matches INBOX regardless of case when another mailbox follows it', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* STATUS "Inbox" (MESSAGES 2)',
        '* STATUS Archive (MESSAGES 1)',
        'TAG1 OK STATUS completed',
    ]);
    $connection->connect('imap.example.com');

    $response = $connection->status('iNbOx', ['MESSAGES']);

    expect($response->tokenAt(2)->value)->toBe('Inbox');
});

test('status requires a reply for the requested mailbox even when the command succeeds', function (string $reply) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome to IMAP',
        $reply,
        'TAG1 OK STATUS completed',
    ]);

    $connection->connect('imap.example.com');

    expect(fn () => $connection->status('Archive', ['MESSAGES']))->toThrow(ImapResponseException::class);
})->with([
    'no status' => '* 3 EXISTS',
    'another mailbox' => '* STATUS Spare (MESSAGES 0)',
    'different case' => '* STATUS archive (MESSAGES 1)',
]);

test('create folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* LIST (\\HasNoChildren) "." "NewFolder"',
        'TAG1 OK CREATE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->create('NewFolder');

    $stream->assertWritten('TAG1 CREATE "NewFolder"');

    expect($responses->count())->toBeGreaterThan(0);
});

test('commands wait for their exact tag and leave the next reply unread', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* 3 EXISTS',
        'tag1 OK Another command completed',
        'TAG1 NO Permission denied',
        'TAG2 OK NOOP completed',
    ]);
    $connection->connect('localhost');

    expect(fn (): TaggedResponse => $connection->delete('Archive'))
        ->toThrow(ImapCommandException::class, 'TAG1 NO Permission denied');

    expect((string) $connection->noop())->toBe('TAG2 OK NOOP completed');

    $connection->disconnect();
});

test('delete folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK DELETE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->delete('OldFolder');

    $stream->assertWritten('TAG1 DELETE "OldFolder"');

    expect($response->successful())->toBeTrue();
});

test('rename folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK RENAME completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->rename('OldFolder', 'NewFolder');

    $stream->assertWritten('TAG1 RENAME "OldFolder" "NewFolder"');

    expect($response->successful())->toBeTrue();
});

test('subscribe folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SUBSCRIBE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->subscribe('Inbox');

    $stream->assertWritten('TAG1 SUBSCRIBE "Inbox"');

    expect($response->successful())->toBeTrue();
});

test('unsubscribe folder', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK UNSUBSCRIBE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->unsubscribe('Inbox');
    $stream->assertWritten('TAG1 UNSUBSCRIBE "Inbox"');

    expect($response->successful())->toBeTrue();
});

test('lsub returns subscribed folders and hierarchy placeholders without unrelated replies', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* LSUB () "/" "INBOX"',
        '* 3 EXISTS',
        '* LSUB (\Noselect) "/" "Projects"',
        'TAG1 OK LSUB completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    $folders = $connection->lsub();

    $stream->assertWritten("TAG1 LSUB \"\" \"*\"\r\n");
    expect(array_values($folders->toArray()))->toBe([
        ['*', 'LSUB', [], '/', 'INBOX'],
        ['*', 'LSUB', ['\Noselect'], '/', 'Projects'],
    ]);
});

test('lsub accepts a reference and pattern with no matching folders', function () {
    $stream = new FakeStream;
    $stream->feed(['* PREAUTH Ready', '+ Ready for literal', 'TAG1 OK LSUB completed']);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    expect($connection->lsub('Café/', 'Project %'))->toBeEmpty();

    $stream->assertWritten("TAG1 LSUB {6}\r\n");
    $stream->assertWritten("Café/ \"Project %\"\r\n");
});

test('namespace preserves all groups, missing delimiters and extension data', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Ready',
        '* 3 EXISTS',
        '* NAMESPACE (("" "/") ("Archive." ".")) NIL (("Shared" NIL "X-TEST" ("A" "B")))',
        'TAG1 OK NAMESPACE completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('localhost');

    $response = $connection->namespace();

    $stream->assertWritten("TAG1 NAMESPACE\r\n");
    expect($response->toArray())->toBe([
        '*', 'NAMESPACE',
        [['', '/'], ['Archive.', '.']],
        'NIL',
        [['Shared', 'NIL', 'X-TEST', ['A', 'B']]],
    ]);
});

test('namespace requires an untagged NAMESPACE response', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', '* 3 EXISTS', 'TAG1 OK NAMESPACE completed']);
    $connection->connect('localhost');

    expect(fn (): UntaggedResponse => $connection->namespace())->toThrow(ImapResponseException::class);
});

test('list folders with a single pattern without looking up capabilities', function (array|string $pattern) {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* LIST (\\Noselect) "." "Folder1"',
        'TAG1 OK LIST completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->list(pattern: $pattern);

    $stream->assertWritten('TAG1 LIST "" "*"');

    expect($responses->count())->toBeGreaterThan(0);
})->with(['*', [['*']]]);

test('list folders with return options', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH [CAPABILITY IMAP4rev1 LIST-EXTENDED SPECIAL-USE] Welcome to IMAP',
        '* LIST (\\Sent) "/" "Sent"',
        'TAG1 OK LIST completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $responses = $connection->list('', '*', return: ['SPECIAL-USE']);

    $stream->assertWritten('TAG1 LIST "" "*" RETURN (SPECIAL-USE)');

    expect($responses)->toHaveCount(1);
});

test('append message', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '+ Ready',
        'TAG1 OK [AppendUid 1234567890 42] APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->append('INBOX', 'Test message', ['\\Seen']);

    $stream->assertWritten('TAG1 APPEND "INBOX" (\Seen) {12}');
    $stream->assertWritten('Test message');

    expect($result)->toBeInstanceOf(AppendResult::class);
    expect($result->uidValidity())->toBe(1234567890);
    expect($result->uid())->toBe(42);
});

test('append returns the assigned UID after BYE without waiting for the server to close', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome',
        '+ Ready',
        '* BYE Closing connection',
        'TAG1 OK [APPENDUID 100 47] APPEND completed',
    ])->timeoutWhenEmpty();

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->append('INBOX', 'test');

    expect($result->uidValidity())->toBe(100);
    expect($result->uid())->toBe(47);
    expect($connection->connected())->toBeFalse();
    expect($stream->meta()['timed_out'])->toBeFalse();
});

test('append ignores a continuation after BYE', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* PREAUTH Welcome',
        '* BYE Server shutting down',
        '+ Ready',
    ])->disconnectWhenEmpty();

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->append('INBOX', 'Test message'))
        ->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');

    $stream->assertNotWritten('Test message');
    expect($connection->connected())->toBeFalse();
});

test('append message with internal date', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '+ Ready',
        'TAG1 OK APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $result = $connection->append(
        'INBOX',
        'Test message',
        ['\\Seen'],
        new DateTimeImmutable('2026-09-01 12:34:56 -04:00'),
    );

    $stream->assertWritten('TAG1 APPEND "INBOX" (\Seen) "01-Sep-2026 12:34:56 -0400" {12}');
    $stream->assertWritten('Test message');

    expect($result->uidValidity())->toBeNull();
    expect($result->uid())->toBeNull();
});

test('append sends literal data after receiving a continuation response', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '+ Ready for literal data',
        'TAG1 OK APPEND completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $message = "Subject: probe\r\n\r\nbody";

    $connection->append('INBOX', $message);

    $stream->assertWritten('TAG1 APPEND "INBOX" {22}');
    $stream->assertWritten($message);
});

test('append withholds and redacts the message when the server rejects the command', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 NO [TRYCREATE] No such mailbox',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $message = "Subject: probe\r\n\r\nbody";

    expect(fn () => $connection->append('Missing', $message))
        ->toThrow(function (ImapCommandException $exception) use ($message) {
            expect($exception->getMessage())->not->toContain($message);
            expect($exception->getMessage())->toBe('IMAP command "APPEND" failed. Response: "TAG1 NO [TRYCREATE] No such mailbox"');
            expect((string) $exception->command())->toBe('TAG1 APPEND');
            expect($exception->command()->tokens())->toBeEmpty();
        });

    $stream->assertWritten('TAG1 APPEND "Missing" {22}');
    $stream->assertNotWritten($message);
    expect(var_export($connection, true))->not->toContain('Subject: probe');
});

test('a failed append write keeps the message out of the stream exception', function () {
    $stream = new class extends FakeStream
    {
        public function fwrite(string $data): int|false
        {
            if (str_contains($data, 'Private message')) {
                throw new RuntimeException("Failed to write $data");
            }

            return parent::fwrite($data);
        }
    };
    $stream->feed(['* PREAUTH Ready', '+ Ready']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $connection->append('INBOX', 'Private message'))
            ->toThrow(function (ImapStreamException $exception) {
                $arguments = array_column($exception->getTrace(), 'args');

                expect($exception->getMessage())->not->toContain('Private message');
                expect($exception->getPrevious())->toBeNull();
                expect(var_export($arguments, true))->not->toContain('Private message');
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    expect($connection->connected())->toBeFalse();
});

test('append hides the message in exception traces after uploading it', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', '+ Ready', 'TAG1 NO [OVERQUOTA] Mailbox full']);
    $connection->connect('imap.example.com');

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $connection->append('INBOX', 'Private message'))
            ->toThrow(function (ImapCommandException $exception) {
                $arguments = array_column($exception->getTrace(), 'args', 'function');

                expect($arguments['append'][1])->toBeInstanceOf(SensitiveParameterValue::class);
                expect($exception->getMessage())->not->toContain('Private message');
                expect((string) $exception->command())->not->toContain('Private message');
            });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    $connection->stream()->assertWritten("Private message\r\n");
});

test('search sends supported non-synchronizing literals without waiting for a continuation', function (string $capabilities, int $size) {
    $connection = ImapConnection::fake([
        "* PREAUTH [CAPABILITY $capabilities] Ready",
        'TAG1 OK SELECT completed',
        '* SEARCH 7',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $text = str_repeat('a', $size);
    $marker = '{'.$size.'+}';

    $result = $connection->search(['TEXT', [$marker, $text]]);

    expect($result->identifiers()->all())->toBe([7]);
    $connection->stream()->assertWritten("TAG2 UID SEARCH TEXT $marker\r\n");
    $connection->stream()->assertWritten("$text\r\n");
})->with([
    ['IMAP4rev1 LITERAL-', 4096],
    ['IMAP4rev2', 4096],
    ['IMAP4rev1 LITERAL+', 4],
    ['IMAP4rev1 LITERAL+', 4097],
]);

test('search rejects unsupported non-synchronizing literals before writing any part of the command', function (string $capabilities, int $size) {
    $connection = ImapConnection::fake(["* PREAUTH [CAPABILITY $capabilities] Ready", 'TAG1 OK SELECT completed']);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $argument = new ImapCommandArgument(['(TEXT ', ['{'.$size.'+}', str_repeat('a', $size)], ')']);

    expect(fn () => $connection->search(['SUBJECT', ['{5}', 'hello'], $argument]))
        ->toThrow(ImapCapabilityException::class);

    $connection->stream()->assertNotWritten('SEARCH');
})->with([
    ['IMAP4rev1', 0],
    ['IMAP4rev1 IMAP4rev2', 1],
    ['IMAP4rev1 LITERAL-', 4097],
    ['IMAP4rev2', 4097],
]);

test('search stops before a later literal if the server withdraws LITERAL+ during a continuation', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 LITERAL+] Ready',
        'TAG1 OK SELECT completed',
        '* CAPABILITY IMAP4rev1 LITERAL-',
        '+ Continue',
        '* SEARCH 7',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $text = str_repeat('a', 4097);

    expect(fn () => $connection->search(['SUBJECT', ['{5}', 'hello'], 'TEXT', ['{4097+}', $text]]))
        ->toThrow(ImapCapabilityException::class, 'LITERAL+');

    $connection->stream()->assertWritten('TAG2 UID SEARCH SUBJECT {5}');
    $connection->stream()->assertNotWritten('{4097+}');
    $connection->stream()->assertNotWritten($text);
    $connection->stream()->assertNotWritten('CAPABILITY');
    expect($connection->connected())->toBeFalse();
});

test('search can send a large synchronizing literal without looking up capabilities', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '+ Continue',
        '* SEARCH 7',
        'TAG2 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $text = str_repeat('a', 4097);
    $connection->search(['TEXT', ['{4097}', $text]]);

    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertWritten('TAG2 UID SEARCH TEXT {4097}');
    $connection->stream()->assertWritten("$text\r\n");
});

test('copy messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK [COPYUID 777 1:3 42:44] UID COPY completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->copy('1:3', 'Archive');

    expect($result->uid())->toBeNull();
    $stream->assertWritten('TAG2 UID COPY 1:3 "Archive"');
});

test('move messages', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK UID MOVE completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $connection->move([1, 2, 3], 'Archive');

    $stream->assertWritten('TAG2 UID MOVE 1:3 "Archive"');
});

test('move retains the tagged completion and raw responses for that command', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* OK [COPYUID 777 7 42] Moved UIDs',
        '* 3 EXPUNGE',
        'TAG2 OK MOVE completed',
        'TAG3 OK MOVE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $first = $connection->move(7, 'Archive');
    $second = $connection->move(8, 'Archive');

    expect($first->uid())->toBe(42);
    expect($first->responses())->toHaveCount(3);
    expect($first->response())->toBe($first->responses()->last());
    expect((string) $first->response())->toBe('TAG2 OK MOVE completed');
    expect($second->uid())->toBeNull();
    $connection->disconnect();
});

test('move requires successful completion even after receiving a destination UID', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        'TAG1 OK SELECT completed',
        '* OK [COPYUID 777 7 42] Moved UIDs',
        'TAG2 NO MOVE failed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->move(7, 'Archive'))->toThrow(ImapCommandException::class);
    $connection->disconnect();
});

test('store flags', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK UID STORE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $response = $connection->store('1:3', ['\\Seen']);

    $stream->assertWritten('TAG2 UID STORE 1:3 +FLAGS.SILENT (\\Seen)');

    expect($response)->toBeInstanceOf(StoreResult::class);
    expect($response->response()->successful())->toBeTrue();
    expect($response->messages())->toBeEmpty();
    expect($response->modified()->all())->toBe([]);
});

test('uid fetch with uid', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 123)',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(123, 'UID');

    $stream->assertWritten('TAG2 UID FETCH 123 (UID)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
});

test('fetch retrieves a UID by sequence number', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 123)',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(1, 'UID', identifier: ImapIdentifier::SequenceNumber);

    $stream->assertWritten('TAG2 FETCH 1 (UID)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
});

test('a UID search can retrieve the original message bytes with peek', function () {
    $raw = "Subject: Welcome\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nOlá, Montréal!\r\n";

    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        'TAG1 OK LOGIN completed',
        '* 1 EXISTS',
        'TAG2 OK SELECT completed',
        '* SEARCH 42',
        'TAG3 OK SEARCH completed',
        '* 1 FETCH (UID 42 BODY[] {'.strlen($raw).'}',
        $raw.')',
        'TAG4 OK FETCH completed',
        '* BYE Logging out',
        'TAG5 OK LOGOUT completed',
    ]);

    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->login('user', 'password');
    $connection->select('INBOX');

    $ids = $connection->search(['ALL'])->identifiers()->all();
    expect($ids)->toHaveCount(1);
    $uid = $ids[0];
    $messages = $connection->fetch($uid, 'BODY.PEEK[]')->messages();
    expect($messages)->toHaveCount(1);
    $message = $messages[0];

    $connection->logout();

    $connection->stream()->assertWritten('TAG3 UID SEARCH ALL');
    $connection->stream()->assertWritten('TAG4 UID FETCH 42 (BODY.PEEK[])');

    expect($message->uid())->toBe(42);
    expect($message->get('BODY[]'))->toBe($raw);
});

test('text fetch with peek', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[TEXT] {14}',
        'Hello World!',
        ')',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(1, 'BODY.PEEK[TEXT]');

    $stream->assertWritten('TAG2 UID FETCH 1 (BODY.PEEK[TEXT])');

    expect($responses->messages()[0]->body())->toBe("Hello World!\r\n");
});

test('header fetch with peek', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 BODY[HEADER] {14}',
        'Hello World!',
        ')',
        'TAG2 OK UID FETCH completed',
    ]);
    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(1, 'BODY.PEEK[HEADER]');

    $stream->assertWritten('TAG2 UID FETCH 1 (BODY.PEEK[HEADER])');

    expect($responses->messages()[0]->head())->toBe("Hello World!\r\n");
});

test('flags fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 FLAGS (\\Seen))',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(1, 'FLAGS');

    $stream->assertWritten('TAG2 UID FETCH 1 (FLAGS)');

    expect($responses->messages()[0]->flags())->toBe(['\\Seen']);
});

test('sizes fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 1 RFC822.SIZE 1024)',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(1, 'RFC822.SIZE');

    $stream->assertWritten('TAG2 UID FETCH 1 (RFC822.SIZE)');

    expect($responses->messages()[0]->size())->toBe(1024);
});

test('search sends literal arguments as supplied', function (array $params, string $expected) {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '+ Ready for literal data',
        '* SEARCH',
        'TAG2 OK SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');
    $connection->search($params);

    $stream->assertWritten("TAG2 UID SEARCH {$expected}\r\n");
})->with([
    [['CHARSET', 'ISO-8859-1', 'SUBJECT', CommandArgumentFormatter::literal("caf\xe9")], 'CHARSET ISO-8859-1 SUBJECT {4}'],
    [['SUBJECT', CommandArgumentFormatter::literal('café')], 'SUBJECT {5}'],
]);

test('search', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* SEARCH 1 2 3',
        'TAG2 OK UID SEARCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->search(['ALL']);
    $stream->assertWritten('TAG2 UID SEARCH ALL');

    expect($result->response()->is(ImapResponseType::Search))->toBeTrue();
    expect($result->identifiers()->all())->toBe([1, 2, 3]);
});

test('capability', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* CAPABILITY IMAP4rev1 STARTTLS AUTH=PLAIN',
        'TAG1 OK CAPABILITY completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->capability();

    $stream->assertWritten('TAG1 CAPABILITY');

    expect($response->is(ImapResponseType::Capability))->toBeTrue();
});

test('id with no parameters', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->id();

    $stream->assertWritten('TAG1 ID NIL');

    expect($response->is(ImapResponseType::Id))->toBeTrue();
});

test('id with parameters', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '* ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->id([
        'name' => 'Acme IMAP Server',
        'version' => '2.0',
        'support_id' => 'true',
    ]);

    $stream->assertWritten('TAG1 ID ("name" "Acme IMAP Server" "version" "2.0" "support_id" "true")');

    expect($response->is(ImapResponseType::Id))->toBeTrue();
});

test('id escapes special characters to prevent command injection', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        '+ Ready',
        '* ID NIL',
        'TAG1 OK ID completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $connection->id([
        'name' => 'Evil"Client',
        'version' => "1.0\r\nLOGOUT",
        'vendor' => 'Test\\Vendor',
    ]);

    $stream->assertWritten('TAG1 ID ("name" "Evil\\"Client" "version" {11}');
    $stream->assertWritten("1.0\r\nLOGOUT".' "vendor" "Test\\\\Vendor")');
});

test('expunge preserves repeated sequence numbers and the complete server response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* 3 EXPUNGE',
        '* 3 EXPUNGE',
        '* 7 EXISTS',
        'TAG2 OK EXPUNGE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->expunge();

    $connection->stream()->assertWritten("TAG2 EXPUNGE\r\n");

    expect($result)->toBeInstanceOf(ExpungeResult::class);
    expect($result->sequenceNumbers())->toBe([3, 3]);
    expect($result->vanished())->toBeEmpty();
    expect($result->responses()->untagged(ImapResponseType::Exists))->toHaveCount(1);
    expect((string) $result->responses()->last())->toBe('TAG2 OK EXPUNGE completed');
});

test('uid expunge returns vanished uids separately from sequence numbers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        '* VANISHED 41:42',
        '* VANISHED 43',
        'TAG2 OK UID EXPUNGE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->expunge([41, 42, 43]);

    $connection->stream()->assertWritten("TAG2 UID EXPUNGE 41:43\r\n");

    expect($result->sequenceNumbers())->toBeEmpty();
    expect($result->vanished())->toHaveCount(2);
    expect($result->vanishedUids()->all())->toBe([41, 42, 43]);
    expect($result->responses())->toHaveCount(3);
});

test('expunge can succeed without removing any messages', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        'TAG2 OK EXPUNGE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->expunge();

    expect($result->sequenceNumbers())->toBeEmpty();
    expect($result->vanished())->toBeEmpty();
    expect($result->responses())->toHaveCount(1);
    expect((string) $result->responses()->first())->toBe('TAG2 OK EXPUNGE completed');
});

test('expunge throws when the server rejects the command', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK SELECT completed',
        'TAG2 NO EXPUNGE denied',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn (): ExpungeResult => $connection->expunge())->toThrow(ImapCommandException::class);
});

test('noop', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* OK Welcome to IMAP',
        'TAG1 OK NOOP completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $response = $connection->noop();

    $stream->assertWritten('TAG1 NOOP');

    expect($response->successful())->toBeTrue();
});

test('idle', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '+ idling',
        'TAG1 OK IDLE completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(iterator_to_array($connection->idle()->responses(30)))->toBeEmpty();

    $stream->assertWritten('TAG1 IDLE');
});

test('fetch', function () {
    $stream = new FakeStream;
    $stream->open();

    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 1 FETCH (UID 123 FLAGS (\\Seen))',
        'TAG2 OK UID FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $responses = $connection->fetch(123, 'FLAGS');

    $stream->assertWritten('TAG2 UID FETCH 123 (FLAGS)');

    expect($responses)->toBeInstanceOf(FetchResult::class);
    expect($responses->messages()[0]->uid())->toBe(123);
    expect($responses->messages()[0]->flags())->toBe(['\\Seen']);
    expect($responses->vanished())->toBeEmpty();
    expect($responses->vanishedUids()->all())->toBe([]);
    expect($responses->responses())->toHaveCount(2);
});

test('fetch supports changed since with uid ranges', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (UID 7 FLAGS (\\Seen) MODSEQ (43))',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->fetch('1:*', 'FLAGS', modifiers: new ChangedSince(42));

    $stream->assertWritten('TAG2 UID FETCH 1:* (FLAGS) (CHANGEDSINCE 42)');
    expect($result)->toBeInstanceOf(FetchResult::class);
    expect($result->messages()[0]->modSequence())->toBe(43);
    expect($result->vanishedUids()->all())->toBe([]);
});

test('fetch supports changed since with sequence numbers and a zero checkpoint', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        '* 2 FETCH (FLAGS (\\Seen) MODSEQ (43))',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $result = $connection->fetch([1, 2], 'FLAGS', identifier: ImapIdentifier::SequenceNumber, modifiers: new ChangedSince(0));

    $stream->assertWritten('TAG2 FETCH 1:2 (FLAGS) (CHANGEDSINCE 0)');
    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->flags())->toBe(['\\Seen']);
    expect($result->messages()[0]->modSequence())->toBe(43);
});

test('fetch preserves raw responses while filtering unsolicited message data', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* 4 EXISTS',
        '* 2 FETCH (FLAGS (\\Seen))',
        '* 3 FETCH (UID 7 FLAGS () MODSEQ (43))',
        '* VANISHED (EARLIER) 1:2',
        '* VANISHED 2,4,99',
        'TAG3 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->fetch([1, 2, 4, 7], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->messages())->toHaveCount(1);
    expect($result->messages()[0]->uid())->toBe(7);
    expect($result->vanished())->toHaveCount(2);
    expect($result->vanished()[0]->earlier())->toBeTrue();
    expect($result->vanished()[1]->earlier())->toBeFalse();
    expect($result->vanishedUids()->all())->toBe([1, 2, 4]);
    expect($result->responses()->first(fn (Response $response): bool => (string) $response === '* VANISHED 2,4,99'))->not->toBeNull();
    expect($result->responses())->toHaveCount(6);
    expect((string) $result->responses()->untagged()->first())->toBe('* 4 EXISTS');
});

test('fetch can return vanished uids without fetched messages', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed',
        '* VANISHED (EARLIER) 1:2',
        'TAG3 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->fetch([1, 2], 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([1, 2]);
});

test('fetch combines custom modifiers into one modifier list', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 OK FETCH completed',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $custom = new class implements ModifierInterface
    {
        public function toImap(ImapIdentifier $identifier): string
        {
            return 'X-CUSTOM';
        }
    };

    $result = $connection->fetch([1, 2], 'FLAGS', ImapIdentifier::Uid, new ChangedSince(42), $custom);

    $stream->assertWritten('TAG2 UID FETCH 1:2 (FLAGS) (CHANGEDSINCE 42 X-CUSTOM)');
    expect($result->messages())->toBeEmpty();
    expect($result->vanishedUids()->all())->toBe([]);
});

test('a custom fetch modifier can require an enabled extension', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE X-CUSTOM] Ready',
        'TAG1 OK SELECT completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    $modifier = new class implements ModifierInterface, RequiresEnablementInterface
    {
        public function capability(): string
        {
            return 'X-CUSTOM';
        }

        public function toImap(ImapIdentifier $identifier): string
        {
            return 'X-CUSTOM';
        }
    };

    expect(fn () => $connection->fetch(1, 'FLAGS', modifiers: $modifier))
        ->toThrow(ImapCapabilityException::class, 'X-CUSTOM');
    $connection->stream()->assertNotWritten('FETCH');
});

test('fetch throws when the server rejects a modifier', function () {
    $stream = new FakeStream;
    $stream->open();
    $stream->feed([
        '* PREAUTH Welcome to IMAP',
        'TAG1 OK SELECT completed',
        'TAG2 BAD Unsupported FETCH modifier',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    $connection->select('INBOX');

    expect(fn () => $connection->fetch(1, 'FLAGS', modifiers: new ChangedSince(42)))
        ->toThrow(ImapCommandException::class);
});

test('fetch intersects huge vanished ranges before expanding uids', function (string $set, array $expected) {
    $connection = ImapConnection::fake([
        '* PREAUTH Welcome',
        '* ENABLED QRESYNC',
        'TAG1 OK ENABLE completed',
        'TAG2 OK SELECT completed', '* VANISHED (EARLIER) 1:4294967294', 'TAG3 OK FETCH completed',
    ]);
    $connection->connect('localhost');
    $connection->enable('QRESYNC');
    $connection->select('INBOX');

    $result = $connection->fetch($set, 'FLAGS', modifiers: new ChangedSince(42, vanished: true));

    expect($result->vanishedUids()->all())->toBe($expected);
    expect($result->vanishedUids()->all())->toBe($expected);
    expect($result->vanished())->toHaveCount($expected ? 1 : 0);
    if ($expected) {
        expect($result->vanished()[0]->earlier())->toBeTrue();
        expect($result->vanished()->forMessageSet('4294967294')[0]->uids()->all())->toBe([4294967294]);
    }
    expect((string) $result->responses()->vanished()->first())->toBe('* VANISHED (EARLIER) 1:4294967294');
    $connection->disconnect();
})->with([
    'no overlap' => ['4294967295', []],
    'overlap at the far end' => ['4294967293:4294967295', [4294967293, 4294967294]],
]);

test('login literal rejection does not expose credentials in exceptions', function (string $username, string $password, array $responses) {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1] Welcome', ...$responses]);
    $connection->connect('localhost', options: ['encryption' => 'tls']);

    try {
        $connection->login($username, $password);
        fail('The literal must be rejected.');
    } catch (ImapCommandException $exception) {
        expect($exception->getMessage())->not->toContain($username);
        expect($exception->getMessage())->not->toContain($password);
        expect((string) $exception->command())->not->toContain($username);
        expect((string) $exception->command())->not->toContain($password);
        expect($exception->getMessage())->toContain('IMAP command "LOGIN" failed');
    } finally {
        $connection->disconnect();
    }
})->with([
    'username literal' => ['usér', 'sëcret', ['TAG1 NO Literal rejected']],
    'password literal' => ['username', 'sëcret', ['TAG1 NO Literal rejected']],
    'second literal' => ['usér', 'sëcret', ['+ Send username', 'TAG1 NO Literal rejected']],
]);
