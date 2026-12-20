<?php

use DirectoryTree\Imap\Connection\ImapConnection;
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
