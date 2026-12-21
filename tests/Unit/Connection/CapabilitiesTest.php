<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Connection\Streams\ImapStream;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapCommandException;
use DirectoryTree\Imap\Exceptions\ImapConnectionClosedException;

test('the greeting supplies capabilities until explicitly refreshed', function (string $status) {
    $connection = ImapConnection::fake([
        "* $status [CAPABILITY IMAP4rev1 IDLE] Ready",
        '* CAPABILITY IMAP4rev1 MOVE',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capability()->toArray())->toBe(['*', 'CAPABILITY', 'IMAP4rev1', 'MOVE']);
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten("TAG1 CAPABILITY\r\n");
    $connection->stream()->assertNotWritten('CAPABILITY');
})->with(['OK', 'PREAUTH']);

test('STARTTLS discards the greeting and requests fresh capabilities once on demand', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
    expect($connection->capabilities()->supports('AUTH'))->toBeTrue();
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

test('login respects an unsolicited capability update received during NOOP', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        '* CAPABILITY IMAP4rev1 LOGINDISABLED',
        'TAG1 OK NOOP completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->noop();

    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCapabilityException::class, 'LOGINDISABLED');
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'LOGINDISABLED']);

    $connection->stream()->assertNotWritten('LOGIN');
    $connection->stream()->assertNotWritten('secret');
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

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE', 'MOVE']);
    $connection->stream()->assertNotWritten('CAPABILITY');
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
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('a capability request cannot interrupt an authentication challenge', function () {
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
    expect(fn () => $connection->noop())->toThrow(LogicException::class);
    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertNotWritten('NOOP');

    $exchange->send('answer');

    expect($exchange->getReturn()->successful())->toBeTrue();
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'MOVE']);
    $connection->stream()->assertWritten("TAG2 CAPABILITY\r\n");
});

test('a suspended authentication cannot send its answer on a new connection', function () {
    $connection = ImapConnection::fake(['* OK Ready', '+']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $exchange = $connection->authenticate('XOAUTH2');
    $exchange->current();
    $connection->disconnect();

    $connection->stream()->feed(['* OK Ready', '* CAPABILITY IMAP4rev1', 'TAG2 OK CAPABILITY completed']);
    $connection->connect('another.example.com');

    expect(fn () => $exchange->send('secret'))->toThrow(ImapConnectionClosedException::class);
    $connection->stream()->assertNotWritten(base64_encode('secret'));
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1']);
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

    expect($connection->capabilities()->has('AUTH=XOAUTH2'))->toBeTrue();
    expect(fn () => $exchange->send('answer'))->toThrow(ImapCommandException::class);

    $connection->capability();

    expect($connection->capabilities()->has('LOGINDISABLED'))->toBeTrue();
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

    if ($command === 'LOGIN') {
        $connection->login('user', 'secret');
    } else {
        $connection->authenticate('XOAUTH2', 'token')->current();
    }

    $connection->stream()->assertNotWritten('CAPABILITY');
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE']);
    $connection->stream()->assertWritten("TAG2 CAPABILITY\r\n");
})->with(['LOGIN', 'AUTHENTICATE']);

test('a failed login preserves the capabilities advertised before authentication', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        'TAG1 NO [CAPABILITY IMAP4rev1 IDLE] Invalid credentials',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', 'secret'))->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
    $connection->stream()->assertNotWritten('CAPABILITY');
});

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
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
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

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'STARTTLS']);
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
    expect($connection->capabilities()->enabled('UTF8=ACCEPT'))->toBeTrue();
});

test('an unsolicited capability update during IDLE preserves enabled extensions', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 IDLE ENABLE UTF8=ACCEPT] Ready',
        '* ENABLED UTF8=ACCEPT',
        'TAG1 OK ENABLE completed',
        '+ idling',
        '* CAPABILITY IMAP4rev1 IDLE ENABLE UTF8=ACCEPT MOVE',
        'TAG2 OK IDLE completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UTF8=ACCEPT');

    $updates = $connection->idle()->finish();

    expect($updates->first()->is('CAPABILITY'))->toBeTrue();
    expect($connection->capabilities()->has('MOVE'))->toBeTrue();
    expect($connection->capabilities()->usesUtf8())->toBeTrue();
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

    $connection->disconnect();
    $connection->stream()->feed('* PREAUTH [CAPABILITY IMAP4rev1 UTF8=ACCEPT] Ready');
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->usesUtf8())->toBeFalse();
});
