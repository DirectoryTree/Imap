<?php

use DirectoryTree\Imap\Authentication;
use DirectoryTree\Imap\Authentication\External;
use DirectoryTree\Imap\Authentication\Plain;
use DirectoryTree\Imap\Authentication\XOAuth2;
use DirectoryTree\Imap\Authenticator;
use DirectoryTree\Imap\AuthenticatorInterface;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapStreamException;

test('plain authentication waits for a continuation without SASL-IR', function (bool $initial) {
    $stream = new class extends FakeStream
    {
        public function fgets(): string|false
        {
            $line = parent::fgets();

            if ($line === "+\r\n") {
                $this->assertNotWritten(base64_encode("\0user\0secret"));
            }

            return $line;
        }
    };
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        '+',
        'TAG1 OK Authenticated',
    ]);

    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $response = (new Authentication($connection, new Plain('user', 'secret')))->authenticate(initial: $initial);

    expect($response->successful())->toBeTrue();
    $stream->assertWritten("TAG1 AUTHENTICATE PLAIN\r\n");
    $stream->assertWritten(base64_encode("\0user\0secret")."\r\n");
    $logger->assertSent('[redacted]', 2);
})->with([false, true]);

test('plain authentication supports an initial response and an authorization identity after STARTTLS', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN SASL-IR',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK Authenticated',
    ]);

    $logger = new FakeLogger;
    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);
    $connection->capability();

    $authenticator = new Plain('admin', 'sëcret', authorizationId: 'user@example.com');
    $response = (new Authentication($connection, $authenticator))->authenticate(initial: true);

    $credentials = base64_encode("user@example.com\0admin\0sëcret");

    expect($response->successful())->toBeTrue();
    $stream->assertWritten("TAG3 AUTHENTICATE PLAIN $credentials\r\n");
    $logger->assertSent('[redacted]');
});

test('a failed authentication write does not expose or retain the credentials', function () {
    $stream = new class extends FakeStream
    {
        public function fwrite(string $data): int|false
        {
            throw new ErrorException("Failed to write $data");
        }
    };
    $stream->feed('* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN SASL-IR] Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $authentication = new Authentication($connection, new Plain('user', 'secret'));

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $authentication->authenticate(initial: true))->toThrow(function (ImapStreamException $e) {
            $arguments = array_column($e->getTrace(), 'args');

            expect($e->getPrevious())->toBeNull();
            expect($e->getMessage())->not->toContain(base64_encode("\0user\0secret"));
            expect(var_export($arguments, true))->not->toContain(base64_encode("\0user\0secret"));
        });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }

    expect($connection->connected())->toBeFalse();
    expect(var_export($connection, true))->not->toContain(base64_encode("\0user\0secret"));
});

test('plain authentication requires TLS before sending a command', function (bool $initial) {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    $authentication = new Authentication($connection, new Plain('user', 'secret'));

    expect(fn () => $authentication->authenticate(initial: $initial))
        ->toThrow(LogicException::class, 'PLAIN authentication requires a TLS connection.');

    $stream->assertNotWritten('AUTHENTICATE');
})->with([false, true]);

test('plain authentication rejects invalid credentials', function (string $user, string $password, string $authorizationId) {
    expect(fn () => new Plain($user, $password, $authorizationId))->toThrow(InvalidArgumentException::class);
})->with([
    ['', 'secret', ''],
    ['user', '', ''],
    ["us\0er", 'secret', ''],
    ['user', "sec\0ret", ''],
    ['user', 'secret', "oth\0er"],
    ['user', "\xff", ''],
]);

test('plain authentication cancels an unexpected challenge without resending credentials', function (bool $saslIr) {
    $stream = new FakeStream;
    $stream->feed($saslIr
        ? ['* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN SASL-IR] Ready']
        : ['* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready', '+']
    );
    $stream->feed(['+', 'TAG1 BAD Cancelled', 'TAG2 OK NOOP completed']);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $authentication = new Authentication($connection, new Plain('user', 'secret'));

    expect(fn () => $authentication->authenticate(initial: true))->toThrow(function (ImapCommandException $e) {
        expect($e->command()->tokens())->toBeEmpty();
        expect($e->getMessage())->not->toContain('secret');
        expect($e->getMessage())->not->toContain(base64_encode("\0user\0secret"));
    });

    $stream->assertWritten(base64_encode("\0user\0secret")."\r\n");
    $stream->assertWritten("*\r\n");
    $stream->assertNotWritten(base64_encode("\0user\0secret"));
    expect($connection->noop()->successful())->toBeTrue();
})->with([false, true]);

test('oauth authentication requires TLS before sending a command', function (bool $initial) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS SASL-IR] Ready',
        'TAG1 OK Begin TLS',
        '+',
        'TAG2 OK Authenticated',
    ]);
    $connection->connect('imap.example.com');

    $authentication = new Authentication($connection, new XOAuth2('foo', 'secret'));

    expect(fn () => $authentication->authenticate(initial: $initial))
        ->toThrow(LogicException::class, 'XOAUTH2 authentication requires a TLS connection.');

    $connection->stream()->assertNotWritten('AUTHENTICATE');

    $connection->startTls();

    expect($authentication->authenticate(initial: $initial)->successful())->toBeTrue();
    $credentials = base64_encode("user=foo\1auth=Bearer secret\1\1");
    $connection->stream()->assertWritten("TAG2 AUTHENTICATE XOAUTH2\r\n");
    $connection->stream()->assertWritten($credentials."\r\n");
    $connection->stream()->assertNotWritten($credentials);
    $connection->stream()->assertNotWritten('CAPABILITY');
})->with([false, true]);

test('oauth authentication optionally includes an initial response and redacts credentials', function (bool $initialResponse) {
    $stream = new FakeStream;
    $stream->feed(array_filter([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR] Ready',
        $initialResponse ? null : '+',
        'TAG1 OK Authenticated',
    ]));

    $logger = new FakeLogger;

    $connection = new ImapConnection($stream, $logger);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $response = (new Authentication($connection, new XOAuth2('foo', 'secret')))
        ->authenticate(initial: $initialResponse);

    $credentials = base64_encode("user=foo\1auth=Bearer secret\1\1");

    if ($initialResponse) {
        $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2 $credentials\r\n");
    } else {
        $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
        $stream->assertWritten($credentials."\r\n");
    }

    expect($response->successful())->toBeTrue();
    $logger->assertSent('[redacted]', $initialResponse ? 1 : 2);
})->with([false, true]);

test('oauth protects the challenge response in exception traces', function () {
    $connection = ImapConnection::fake(['* OK Welcome', '+', 'TAG1 NO Authentication failed']);
    $connection->connect('localhost', options: ['encryption' => 'tls']);
    $authentication = new Authentication($connection, new XOAuth2('foo', 'secret'));

    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    try {
        expect(fn () => $authentication->authenticate())->toThrow(function (ImapCommandException $e) {
            $arguments = array_column($e->getTrace(), 'args', 'function');

            expect($arguments['send'][0])->toBeInstanceOf(SensitiveParameterValue::class);
        });
    } finally {
        ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
});

test('oauth acknowledges an error challenge with an empty continuation and consumes completion', function (bool $initialResponse) {
    $stream = new FakeStream;
    $stream->feed(array_filter([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR] Ready',
        $initialResponse ? null : '+',
        '+ '.base64_encode('{"status":"401","schemes":"bearer"}'),
        'TAG1 NO Invalid credentials',
        'TAG2 OK NOOP completed',
    ]));

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => (new Authentication($connection, new XOAuth2('foo', 'secret')))
        ->authenticate(initial: $initialResponse))
        ->toThrow(ImapCommandException::class);

    $credentials = base64_encode("user=foo\1auth=Bearer secret\1\1");

    if ($initialResponse) {
        $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2 $credentials\r\n");
    } else {
        $stream->assertWritten("TAG1 AUTHENTICATE XOAUTH2\r\n");
        $stream->assertWritten($credentials."\r\n");
    }

    $stream->assertWritten("\r\n");
    $stream->assertNotWritten('=');
    expect($connection->noop()->successful())->toBeTrue();
})->with([false, true]);

test('authentication supports multiple decoded challenges for custom mechanisms', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '+ '.base64_encode('Username:'),
        '+ '.base64_encode('Password:'),
        'TAG1 OK Authenticated',
    ]);

    $authenticator = new class implements AuthenticatorInterface
    {
        public array $challenges = [];

        public function mechanism(): string
        {
            return 'LOGIN';
        }

        public function initial(): ?string
        {
            return null;
        }

        public function respond(string $challenge): string
        {
            $this->challenges[] = $challenge;

            return match ($challenge) {
                'Username:' => 'foo',
                'Password:' => 'secret',
            };
        }
    };

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');
    (new Authentication($connection, $authenticator))->authenticate(initial: true);

    $stream->assertWritten("TAG1 AUTHENTICATE LOGIN\r\n");
    $stream->assertWritten(base64_encode('foo')."\r\n");
    $stream->assertWritten(base64_encode('secret')."\r\n");
    expect($authenticator->challenges)->toBe(['Username:', 'Password:']);
});

test('a deferred initial response leaves subsequent challenges to the caller', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=X-CUSTOM] Ready',
        '+',
        '+ '.base64_encode('first'),
        '+ '.base64_encode('second'),
        'TAG1 OK Authenticated',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $exchange = $connection->authenticate('X-CUSTOM', 'initial');

    expect($exchange->current())->toBe('first');
    expect($exchange->key())->toBe(0);
    expect($exchange->send('one'))->toBe('second');
    expect($exchange->key())->toBe(1);

    $exchange->send(new SensitiveParameterValue('two'));

    expect($exchange->getReturn()->successful())->toBeTrue();
    $connection->stream()->assertWritten("TAG1 AUTHENTICATE X-CUSTOM\r\n");
    $connection->stream()->assertWritten(base64_encode('initial')."\r\n");
    $connection->stream()->assertWritten(base64_encode('one')."\r\n");
    $connection->stream()->assertWritten(base64_encode('two')."\r\n");
});

test('authentication encodes an empty initial response as equals', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1 AUTH=EXTERNAL SASL-IR] Ready',
        'TAG1 OK Authenticated',
    ]);

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    (new Authentication($connection, new External))->authenticate(initial: true);

    $stream->assertWritten("TAG1 AUTHENTICATE EXTERNAL =\r\n");
});

test('an empty initial response without SASL-IR is sent as an empty continuation', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=EXTERNAL] Ready',
        '+',
        'TAG1 OK Authenticated',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $exchange = $connection->authenticate('EXTERNAL', '');

    expect($exchange->valid())->toBeFalse();
    expect($exchange->getReturn()->successful())->toBeTrue();
    $connection->stream()->assertWritten("TAG1 AUTHENTICATE EXTERNAL\r\n");
    $connection->stream()->assertNotWritten('=');
    $connection->stream()->assertNotWritten('*');
    $connection->stream()->assertWritten("\r\n");
});

test('the base authenticator waits for a challenge and cancels it by default', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1 AUTH=X-CUSTOM SASL-IR] Ready',
        '+ '.base64_encode('challenge'),
        'TAG1 BAD Authentication cancelled',
        'TAG2 OK NOOP completed',
    ]);

    $authenticator = new class extends Authenticator
    {
        public function mechanism(): string
        {
            return 'X-CUSTOM';
        }
    };

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => (new Authentication($connection, $authenticator))->authenticate(initial: true))
        ->toThrow(ImapCommandException::class);

    $stream->assertWritten("TAG1 AUTHENTICATE X-CUSTOM\r\n");
    $stream->assertWritten("*\r\n");
    expect($connection->noop()->successful())->toBeTrue();
});

test('authenticator exceptions disconnect an unfinished authentication exchange', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK Ready',
        '+ '.base64_encode('challenge'),
    ]);

    $authenticator = new class implements AuthenticatorInterface
    {
        public function mechanism(): string
        {
            return 'X-CUSTOM';
        }

        public function initial(): ?string
        {
            return null;
        }

        public function respond(string $challenge): ?string
        {
            throw new RuntimeException('Unable to respond');
        }
    };

    $connection = new ImapConnection($stream);
    $connection->connect('imap.example.com');

    expect(fn () => (new Authentication($connection, $authenticator))->authenticate())
        ->toThrow(RuntimeException::class, 'Unable to respond');
    expect($connection->connected())->toBeFalse();
});
