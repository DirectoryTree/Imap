<?php

use DirectoryTree\Imap\Connection\ImapConnection;

test('login refuses to send credentials over a plaintext connection', function () {
    $connection = ImapConnection::fake(['* OK Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->login('user', 'secret'))->toThrow(LogicException::class, 'TLS');

    $connection->stream()->assertNotWritten('LOGIN');
    $connection->stream()->assertNotWritten('secret');
});

test('raw login commands also require TLS', function () {
    $connection = ImapConnection::fake(['* OK Ready']);
    $connection->connect('imap.example.com');

    expect(fn () => $connection->send('LoGiN', ['user', 'secret']))->toThrow(LogicException::class, 'TLS');

    $connection->stream()->assertNotWritten('secret');
});

test('login credentials cannot be embedded in the command name', function () {
    $connection = ImapConnection::fake(['* OK Ready']);
    $connection->connect('imap.example.com', options: ['encryption' => 'tls']);

    expect(fn () => $connection->send('LOGIN "user" "secret"'))->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('secret');
});

test('login can be sent immediately after STARTTLS', function () {
    $connection = ImapConnection::fake([
        '* OK [CAPABILITY IMAP4rev1 STARTTLS LOGINDISABLED] Ready',
        'TAG1 OK Begin TLS',
        'TAG2 OK LOGIN completed',
    ]);
    $connection->connect('imap.example.com', options: ['encryption' => 'starttls']);
    $connection->login('user', 'secret');

    $connection->stream()->assertNotWritten('CAPABILITY');
    $connection->stream()->assertWritten('TAG2 LOGIN "user" "secret"');
});
