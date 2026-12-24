<?php

use DirectoryTree\Imap\Connection\Events\ResponseReceived;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Loggers\FakeLogger;
use DirectoryTree\Imap\Connection\Responses\TaggedResponse;
use DirectoryTree\Imap\Connection\Streams\FakeStream;
use DirectoryTree\Imap\Connection\Streams\ImapStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;
use DirectoryTree\Imap\Exceptions\ImapConnectionTimedOutException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;

test('the greeting supplies capabilities until explicitly refreshed', function (string $status) {
    $connection = ImapConnection::fake([
        "* $status [CAPABILITY IMAP4rev1 IDLE] Ready",
        '* CAPABILITY IMAP4rev1 MOVE',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capability()->toArray())->toBe(['*', 'CAPABILITY', 'IMAP4rev1', 'MOVE']);
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten("TAG1 CAPABILITY\r\n");
    $connection->stream()->assertNotWritten('CAPABILITY');
})->with(['OK', 'PREAUTH']);

test('listeners can read capabilities from the greeting', function (string $status) {
    $connection = ImapConnection::fake(["* $status [CAPABILITY IMAP4rev1 IDLE] Ready"]);
    $advertised = [];

    $connection->listen(function () use ($connection, &$advertised) {
        $advertised = $connection->capabilities()->advertised();
    });

    $connection->connect('imap.example.com');

    expect($advertised)->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertNotWritten('CAPABILITY');
})->with(['OK', 'PREAUTH']);

test('STARTTLS discards the greeting and requests fresh capabilities once on demand', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]);
    $known = [];
    $connection->listen(function () use ($connection, &$known) {
        $known[] = $connection->capabilities()->isKnown();
    });

    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);

    expect($known)->toBe([true, false]);
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
    expect($connection->capabilities()->isSupported('AUTH'))->toBeTrue();
    $connection->stream()->assertWritten("TAG2 CAPABILITY\r\n");
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('login reports a closed connection before checking encryption', function () {
    $connection = new ImapConnection(new ImapStream);

    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapConnectionClosedException::class);
});

test('login respects LOGINDISABLED in the TLS greeting without sending a command', function () {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1 logindisabled] Ready']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');

    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertNotWritten('LOGIN');
});

test('login respects LOGINDISABLED returned by CAPABILITY', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', 'café-password'))->toThrow(ImapCapabilityException::class);

    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertNotWritten('LOGIN');
    $connection->stream()->assertNotWritten('café-password');
});

test('login respects an unsolicited capability update received during NOOP', function (string $update) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        $update,
        'TAG1 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->noop();

    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'LOGINDISABLED']);

    $connection->stream()->assertNotWritten('LOGIN');
    $connection->stream()->assertNotWritten('secret');
})->with([
    '* CAPABILITY IMAP4rev1 LOGINDISABLED',
    '* OK [CAPABILITY IMAP4rev1 LOGINDISABLED] Updated',
]);

test('the connection closes if logging a capability update fails', function () {
    $stream = new FakeStream;
    $stream->feed([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG1 OK NOOP completed',
    ]);

    $connection = new ImapConnection($stream, new class extends FakeLogger
    {
        public function received(string $message): void
        {
            if (str_contains($message, 'LOGINDISABLED')) {
                throw new RuntimeException('Logging failed');
            }
        }
    });
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->noop())->toThrow(RuntimeException::class, 'Logging failed');
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapConnectionClosedException::class);

    $stream->assertNotWritten('LOGIN');
    $stream->assertNotWritten('secret');
});

test('login stops before sending a literal if the server disables LOGIN', function (string $user, array $replies, string $sent, string $withheld) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        ...$replies,
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        '+ Send literal',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login($user, 'sëcret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');

    $connection->stream()->assertNotWritten($withheld);
    $connection->stream()->assertWritten($sent);
    expect($connection->connected())->toBeFalse();
})->with([
    'username' => ['usér', [], 'TAG1 LOGIN {5}', 'usér'],
    'password' => ['user', [], 'TAG1 LOGIN "user" {7}', 'sëcret'],
    'password after a username literal' => ['usér', ['+ Send username'], 'usér {7}', 'sëcret'],
]);

test('a listener can read cached capabilities but cannot issue commands', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 IDLE] Ready',
        'TAG1 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->listen(function () use ($connection) {
        expect($connection->capabilities()->isAdvertised('IDLE'))->toBeTrue();
        expect(fn () => $connection->noop())->toThrow(LogicException::class);
        expect(fn () => $connection->logout())->toThrow(LogicException::class);
    });

    $connection->noop();

    expect($connection->connected())->toBeTrue();
    $connection->stream()->assertNotWritten('LOGOUT');
    $connection->stream()->assertWritten('TAG1 NOOP');
    $connection->stream()->assertNotWritten('NOOP');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('listeners can read capabilities during a refresh without starting another request', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 IDLE] Ready',
        '* CAPABILITY IMAP4rev1 MOVE',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->listen(function () use ($connection) {
        expect($connection->capabilities()->isKnown())->toBeFalse();
        expect(fn () => $connection->capability())->toThrow(LogicException::class);
    });

    $connection->capability();

    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('login stops if a listener tries to reconnect during the capability lookup', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->listen(function (ResponseReceived $event) use ($connection) {
        if ($event->response instanceof TaggedResponse) {
            $connection->connect('other.example.com');
        }
    });

    expect(fn () => $connection->login('user', 'secret'))->toThrow(LogicException::class, 'response listener');

    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertNotWritten('LOGIN');
    expect($connection->connected())->toBeFalse();
});

test('a refresh returns and caches the last capability list', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect($connection->capability()->toArray())->toBe(['*', 'CAPABILITY', 'IMAP4rev1', 'LOGINDISABLED']);
    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');
    $connection->stream()->assertNotWritten('LOGIN');
});

test('a refresh returns the raw list and respects a later capability code', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        '* OK [CAPABILITY IMAP4rev1 LOGINDISABLED] Updated',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect($connection->capability()->toArray())->toBe(['*', 'CAPABILITY', 'IMAP4rev1', 'AUTH=PLAIN']);
    expect($connection->capabilities()->isAdvertised('LOGINDISABLED'))->toBeTrue();
});

test('a timeout during a capability refresh closes the connection', function () {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready']);
    $connection->stream()->timeoutWhenEmpty();
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->capability())->toThrow(ImapConnectionTimedOutException::class);
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapConnectionClosedException::class);

    $connection->stream()->assertNotWritten('LOGIN');
});

test('login requests a fresh list after a rejected capability update', function (string $status) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        "TAG1 $status Retry later",
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->capability())->toThrow(ImapCommandException::class);
    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');
    $connection->stream()->assertWritten('TAG2 CAPABILITY');
    $connection->stream()->assertNotWritten('LOGIN');
})->with(['NO', 'BAD']);

test('a successful refresh must include a capability list', function () {
    $connection = ImapConnection::fake(['* OK Ready', 'TAG1 OK CAPABILITY completed']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->capability())->toThrow(ImapResponseException::class);
});

test('login uses the capabilities advertised after STARTTLS', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK Logged in',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);
    $connection->login('user', 'secret');

    $connection->stream()->assertWritten('TAG1 STARTTLS');
    $connection->stream()->assertWritten('TAG2 CAPABILITY');
    $connection->stream()->assertWritten('TAG3 LOGIN "user" "secret"');
});

test('login replaces the advertised capabilities with the tagged response code', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        'TAG1 OK [capability IMAP4rev1 idle move] Logged in',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->login('user', 'secret');

    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE', 'MOVE']);
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('listeners see new capabilities only on the matching authentication reply', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        'tag1 OK [CAPABILITY IMAP4rev1 MOVE] Unrelated completion',
        'TAG1 OK [CAPABILITY IMAP4rev1 IDLE] Logged in',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $advertised = [];
    $connection->listen(function () use ($connection, &$advertised) {
        $advertised[] = $connection->capabilities()->advertised();
    });

    $connection->login('user', 'secret');

    expect($advertised)->toBe([
        ['IMAP4REV1', 'AUTH=PLAIN'],
        ['IMAP4REV1', 'IDLE'],
    ]);
});

test('authenticate uses the capabilities returned after the final challenge', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2] Ready',
        '+ ',
        'TAG1 OK [CAPABILITY IMAP4rev1 IDLE] Authenticated',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $exchange = $connection->authenticate('XOAUTH2');
    $exchange->send('token');

    expect($exchange->getReturn()->successful())->toBeTrue();
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('another command cannot interrupt an authentication challenge', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '+ '.base64_encode('challenge'),
        'TAG1 OK Authenticated',
        '* CAPABILITY IMAP4rev1 MOVE',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $exchange = $connection->authenticate('XOAUTH2');
    expect($exchange->current())->toBe('challenge');

    expect(fn () => $connection->capabilities())->toThrow(LogicException::class);
    expect(fn () => $connection->capability())->toThrow(LogicException::class);
    expect(fn () => $connection->authenticate('XOAUTH2')->current())->toThrow(LogicException::class);
    expect(fn () => $connection->noop())->toThrow(LogicException::class);
    expect(fn () => $connection->logout())->toThrow(LogicException::class);
    $connection->stream()->assertNotWritten('LOGOUT');
    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertNotWritten('NOOP');

    $exchange->send('answer');

    expect($exchange->getReturn()->successful())->toBeTrue();
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten("TAG2 CAPABILITY\r\n");
});

test('a suspended authentication cannot send its answer on a new connection', function () {
    $connection = ImapConnection::fake(['* OK Ready', '+']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $exchange = $connection->authenticate('XOAUTH2');
    $exchange->current();
    $connection->disconnect();

    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class);

    $connection->stream()->feed(['* OK Ready', '+', 'TAG2 OK [CAPABILITY IMAP4rev1] Authenticated']);
    $connection->connect('another.example.com', options: ['encryption' => 'tls']);
    $current = $connection->authenticate('XOAUTH2');
    $current->current();

    expect(fn () => $exchange->send('secret'))->toThrow(ImapConnectionClosedException::class);
    $connection->stream()->assertNotWritten(base64_encode('secret'));

    $current->send('answer');

    expect($current->getReturn()->successful())->toBeTrue();
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1']);
});

test('authentication closes the connection if logging the initial command fails', function () {
    $stream = new FakeStream;
    $stream->feed('* OK Ready');
    $connection = new ImapConnection($stream, new class extends FakeLogger
    {
        public function sent(string $message): void
        {
            throw new RuntimeException('Logging failed');
        }
    });
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->authenticate('XOAUTH2')->current())->toThrow(RuntimeException::class, 'Logging failed');

    $stream->assertWritten('TAG1 AUTHENTICATE XOAUTH2');
    expect($connection->connected())->toBeFalse();
});

test('a timeout during authentication closes the connection', function (array $responses) {
    $connection = ImapConnection::fake($responses);
    $connection->stream()->timeoutWhenEmpty();
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->authenticate('XOAUTH2')->send('answer'))->toThrow(ImapConnectionTimedOutException::class);
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class);
})->with([
    'waiting for a challenge' => [['* OK Ready']],
    'waiting for completion' => [['* OK Ready', '+']],
]);

test('abandoning an authentication challenge closes the connection', function () {
    $connection = ImapConnection::fake(['* OK Ready', '+']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $exchange = $connection->authenticate('XOAUTH2');
    $exchange->current();
    unset($exchange);

    expect($connection->connected())->toBeFalse();
});

test('a BYE during authentication is reported to subsequent commands', function () {
    $connection = ImapConnection::fake(['* OK Ready', '* BYE Server shutting down']);
    $connection->stream()->disconnectWhenEmpty();
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->authenticate('XOAUTH2')->current())->toThrow(ImapConnectionClosedException::class);
    expect(fn () => $connection->noop())->toThrow(ImapConnectionClosedException::class, '* BYE Server shutting down');
});

test('cached capabilities remain available during a challenge and can be refreshed after a rejection', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2] Ready',
        '+',
        'TAG1 NO Authentication failed',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    $exchange = $connection->authenticate('XOAUTH2');
    $exchange->current();

    expect($connection->capabilities()->isAdvertised('AUTH=XOAUTH2'))->toBeTrue();
    expect(fn () => $exchange->send('answer'))->toThrow(ImapCommandException::class);

    $connection->capability();

    expect($connection->capabilities()->isAdvertised('LOGINDISABLED'))->toBeTrue();
});

test('authentication without a capability code refreshes the list on demand', function (string $command) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR] Ready',
        'OTHER OK [CAPABILITY IMAP4rev1 MOVE] Unrelated',
        'TAG1 OK Authenticated',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $known = [];
    $connection->listen(function () use ($connection, &$known) {
        $known[] = $connection->capabilities()->isKnown();
    });

    if ($command === 'LOGIN') {
        $connection->login('user', 'secret');
    } else {
        $connection->authenticate('XOAUTH2', 'token')->current();
    }

    expect($known)->toBe([true, false]);
    $connection->stream()->assertNotWritten('CAPABILITY');
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertWritten("TAG2 CAPABILITY\r\n");
})->with(['LOGIN', 'AUTHENTICATE']);

test('a failed login preserves the capabilities advertised before authentication', function (string $password) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        'TAG1 NO [CAPABILITY IMAP4rev1 IDLE] Invalid credentials',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', $password))->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
    $connection->stream()->assertNotWritten('CAPABILITY');
})->with(['quoted password' => 'secret', 'password literal' => 'sëcret']);

test('a tagged success after BYE cannot supply capabilities for a closed connection', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1] Ready',
        '* BYE Closing connection',
        'TAG1 OK [CAPABILITY IMAP4rev1 IDLE] Logged in',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect($connection->login('user', 'secret')->successful())->toBeTrue();
    expect($connection->connected())->toBeFalse();
    expect(fn () => $connection->capabilities())->toThrow(ImapConnectionClosedException::class);
});

test('an on-demand capability request cannot return a list after BYE', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        '* BYE Closing connection',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->capabilities())->toThrow(ImapConnectionClosedException::class, '* BYE Closing connection');
    expect($connection->connected())->toBeFalse();
});

test('a failed capability request can be retried without reusing the rejected list', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 MOVE',
        'TAG1 NO Try again',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->capabilities())->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
});

test('enabling rev2 permits non-synchronizing literals on a dual-version server', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE] Ready',
        '* ENABLED IMAP4rev2',
        'TAG1 OK ENABLE completed',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE',
        'TAG2 OK CAPABILITY completed',
        'TAG3 OK SELECT completed',
        '* SEARCH 7',
        'TAG4 OK SEARCH completed',
    ]);
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->isSupported('LITERAL-'))->toBeFalse();

    $connection->enable('IMAP4rev2');

    expect($connection->capabilities()->isSupported('LITERAL-'))->toBeTrue();

    $connection->capability();
    $connection->select('INBOX');
    $connection->search(['TEXT', ['{4+}', 'test']]);

    $connection->stream()->assertWritten('TAG4 UID SEARCH TEXT {4+}');
});

test('only extensions confirmed by the server are enabled for the current connection', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED IMAP4rev2',
        'TAG1 OK ENABLE completed',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE QRESYNC',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('IMAP4rev2', 'QRESYNC');

    expect($connection->capabilities()->usesImap4Rev2())->toBeTrue();
    expect($connection->capabilities()->isEnabled('QRESYNC'))->toBeFalse();

    $connection->disconnect();
    $connection->stream()->feed('* PREAUTH [CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE] Ready');
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->usesImap4Rev2())->toBeFalse();
});

test('reconnecting without a capability code discards the previous server list', function () {
    $connection = ImapConnection::fake(['* OK [CAPABILITY IMAP4rev1 IDLE] Ready']);
    $connection->connect('imap.example.com');
    $connection->disconnect();

    $connection->stream()->feed([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 STARTTLS',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('another.example.com');

    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'STARTTLS']);
});

test('a UTF8=ONLY server must confirm UTF8=ACCEPT before the session uses UTF-8', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ONLY] Ready',
        '* ENABLED',
        'TAG1 OK ENABLE completed',
        '* ENABLED UTF8=ACCEPT',
        'TAG2 OK ENABLE completed',
    ]);
    $connection->connect('imap.example.com');

    $connection->enable(...$connection->capabilities()->toEnable('UTF8=ACCEPT'));

    $connection->stream()->assertWritten("TAG1 ENABLE UTF8=ACCEPT\r\n");
    expect($connection->capabilities()->usesUtf8())->toBeFalse();

    $connection->enable(...$connection->capabilities()->toEnable('UTF8=ACCEPT'));

    $connection->stream()->assertWritten("TAG2 ENABLE UTF8=ACCEPT\r\n");
    expect($connection->capabilities()->usesUtf8())->toBeTrue();
    expect($connection->capabilities()->isAdvertised('UTF8=ACCEPT'))->toBeFalse();
    expect($connection->capabilities()->toEnable('UTF8=ACCEPT'))->toBe([]);
});

test('listeners see enabled extensions as soon as the server confirms them', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT QRESYNC] Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
    ]);
    $connection->connect('imap.example.com');

    $connection->listen(function () use ($connection) {
        expect($connection->capabilities()->enabled())->toBe(['UTF8=ACCEPT']);
    });

    $connection->enable('UTF8=ACCEPT', 'QRESYNC');
});

test('a timeout during ENABLE closes the connection', function (array $responses) {
    $connection = ImapConnection::fake($responses);
    $connection->stream()->timeoutWhenEmpty();
    $connection->connect('imap.example.com');

    expect(fn () => $connection->enable('UTF8=ACCEPT'))->toThrow(ImapConnectionTimedOutException::class);
    expect($connection->connected())->toBeFalse();
})->with([
    'before confirmation' => [['* PREAUTH Ready']],
    'after confirmation' => [['* PREAUTH Ready', '* ENABLED UTF8=ACCEPT']],
]);

test('an ENABLED reply after a rejected ENABLE cannot change the session', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT] Ready',
        'TAG1 BAD ENABLE rejected',
        '* ENABLED UTF8=ACCEPT',
        'TAG2 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->enable('UTF8=ACCEPT'))->toThrow(ImapCommandException::class);
    expect($connection->noop()->successful())->toBeTrue();
    expect($connection->capabilities()->enabled())->toBe([]);
});

test('enabled extensions accumulate across successful commands and survive capability refreshes', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE UTF8=ACCEPT QRESYNC] Ready',
        '* ENABLED utf8=accept',
        'TAG1 OK ENABLE completed',
        '* ENABLED IMAP4rev2',
        'TAG2 OK ENABLE completed',
        '* CAPABILITY IMAP4rev1 IMAP4rev2 ENABLE UTF8=ACCEPT QRESYNC',
        'TAG3 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT', 'QRESYNC');

    expect($connection->capabilities()->usesUtf8())->toBeTrue();
    expect($connection->capabilities()->usesImap4Rev2())->toBeFalse();
    expect($connection->capabilities()->toEnable('UTF8=ACCEPT', 'QRESYNC'))->toBe(['QRESYNC']);

    $connection->enable('IMAP4rev2');
    $connection->capability();

    expect($connection->capabilities()->usesImap4Rev2())->toBeTrue();
    expect($connection->capabilities()->enabled())->toBe(['UTF8=ACCEPT', 'IMAP4REV2']);
});

test('a rejected refresh invalidates the advertisement but keeps enabled extensions', function (string $update) {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UTF8=ACCEPT] Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        $update,
        'TAG2 NO Try again',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG3 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');

    expect(fn () => $connection->capability())->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->advertised())->toBe(['IMAP4REV1', 'IDLE']);
    expect($connection->capabilities()->usesUtf8())->toBeTrue();
})->with([
    '* CAPABILITY IMAP4rev1 MOVE',
    '* OK [CAPABILITY IMAP4rev1 MOVE] Updated',
]);

test('an unsolicited capability update during IDLE preserves enabled extensions', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE ENABLE UTF8=ACCEPT] Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        '+ idling',
        '* CAPABILITY IMAP4rev1 IDLE ENABLE MOVE',
        'TAG2 OK IDLE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');

    $updates = $connection->idle()->finish();

    expect($updates->first()->is('CAPABILITY'))->toBeTrue();
    expect($connection->capabilities()->isAdvertised('MOVE'))->toBeTrue();
    expect($connection->capabilities()->isAdvertised('UTF8=ACCEPT'))->toBeFalse();
    expect($connection->capabilities()->isSupported('UTF8=ACCEPT'))->toBeTrue();
    expect($connection->capabilities()->usesUtf8())->toBeTrue();
});

test('enabled extensions need not appear in the advertised list', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE QRESYNC] Ready',
        '* ENABLED CONDSTORE QRESYNC',
        'TAG1 OK ENABLE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('QRESYNC');

    $capabilities = $connection->capabilities();

    expect($capabilities->advertised())->toBe(['IMAP4REV1', 'ENABLE', 'QRESYNC']);
    expect($capabilities->enabled())->toBe(['CONDSTORE', 'QRESYNC']);
    expect($capabilities->isAdvertised('CONDSTORE'))->toBeFalse();
    expect($capabilities->isSupported('CONDSTORE'))->toBeTrue();
    expect($capabilities->isEnabled('CONDSTORE'))->toBeTrue();
    expect($capabilities->toEnable('CONDSTORE'))->toBe([]);
});

test('extensions enabled before the first capability request are scoped to that connection', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        '* CAPABILITY IMAP4rev1 UTF8=ACCEPT',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');

    $connection->stream()->assertNotWritten('CAPABILITY');
    expect($connection->capabilities()->usesUtf8())->toBeTrue();
    $connection->stream()->assertWritten('TAG2 CAPABILITY');

    $connection->disconnect();
    $connection->stream()->feed('* PREAUTH [CAPABILITY IMAP4rev1 UTF8=ACCEPT] Ready');
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->usesUtf8())->toBeFalse();
});
