<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

test('the connection reuses the capabilities advertised in the greeting until explicitly refreshed', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS] Ready',
        '* CAPABILITY IMAP4rev1 STARTTLS AUTH=PLAIN',
        'TAG1 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'STARTTLS']);
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capability()->name())->toBe('CAPABILITY');
    expect($connection->capabilities()->has('AUTH=PLAIN'))->toBeTrue();

    $connection->stream()->assertWritten('TAG1 CAPABILITY');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('STARTTLS discards the original capabilities and refreshes them once on demand', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');

    expect($connection->capabilities()->has('LOGINDISABLED'))->toBeTrue();

    $connection->startTls();
    $connection->stream()->assertNotWritten('CAPABILITY');

    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
    expect($connection->capabilities()->has('STARTTLS'))->toBeFalse();

    $connection->stream()->assertWritten('TAG2 CAPABILITY');
    $connection->stream()->assertNotWritten('CAPABILITY');
});

test('login replaces the greeting with the capabilities in the tagged success response', function () {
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

test('authentication without a capability code refreshes the previous list on demand', function (string $command) {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=XOAUTH2 SASL-IR] Ready',
        'TAG1 OK Logged in',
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

    $connection->stream()->assertWritten('TAG2 CAPABILITY');
})->with(['LOGIN', 'AUTHENTICATE']);

test('a failed login cannot supply authenticated capabilities', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        'TAG1 NO [CAPABILITY IMAP4rev1 IDLE] Invalid credentials',
        '* CAPABILITY IMAP4rev1 AUTH=PLAIN',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->login('user', 'incorrect'))->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'AUTH=PLAIN']);
});

test('a new connection never inherits the previous session capabilities', function () {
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

test('raw login invalidates the old capabilities without reading the response', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] Ready',
        'TAG1 OK Logged in',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);
    $connection->send('login', ['user', 'secret']);

    expect((string) $connection->read())->toBe('TAG1 OK Logged in');
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'IDLE']);
});

test('a failed capability request leaves the connection ready to retry', function () {
    $connection = ImapConnection::fake([
        '* OK Ready',
        '* CAPABILITY IMAP4rev1 IDLE',
        'TAG1 NO Unable to list capabilities',
        '* CAPABILITY IMAP4rev1 STARTTLS',
        'TAG2 OK CAPABILITY completed',
    ]);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->capabilities())->toThrow(ImapCommandException::class);
    expect($connection->capabilities()->all())->toBe(['IMAP4REV1', 'STARTTLS']);
});
