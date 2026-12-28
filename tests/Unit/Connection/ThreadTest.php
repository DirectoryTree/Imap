<?php

use DirectoryTree\Imap\Connection\ImapCommandArgument;
use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapThreadAlgorithm;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\ThreadNode;

test('thread returns conversations by UID and preserves the server responses', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 THREAD=REFERENCES] Ready',
        'TAG1 OK Selected',
        '* 9 EXISTS',
        '* THREAD (7)(10 11 (12)(13))',
        'TAG2 OK Thread completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->thread(ImapThreadAlgorithm::References, ['ALL']);

    $connection->stream()->assertWritten("TAG2 UID THREAD REFERENCES UTF-8 ALL\r\n");

    expect($result->threads())->toEqual([
        new ThreadNode(7),
        new ThreadNode(10, [
            new ThreadNode(11, [new ThreadNode(12), new ThreadNode(13)]),
        ]),
    ])->and($result->response()->is('THREAD'))->toBeTrue()
        ->and($result->responses())->toHaveCount(3);
});

test('thread keeps replies with a missing parent in one conversation', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 THREAD=REFERENCES] Ready',
        'TAG1 OK Selected',
        '* THREAD ((4 23)(44 7 96))',
        'TAG2 OK Thread completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->thread(ImapThreadAlgorithm::References, ['ALL']);

    expect($result->threads())->toEqual([
        new ThreadNode(null, [
            new ThreadNode(4, [new ThreadNode(23)]),
            new ThreadNode(44, [new ThreadNode(7, [new ThreadNode(96)])]),
        ]),
    ]);
});

test('thread supports sequence numbers, explicit charsets and literal criteria with no matches', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 THREAD=ORDEREDSUBJECT] Ready',
        'TAG1 OK Selected',
        '+ Ready',
        '* THREAD',
        'TAG2 OK Thread completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->thread(
        ImapThreadAlgorithm::OrderedSubject,
        ['SUBJECT', new ImapCommandArgument([['{5}', 'hello']])],
        'US-ASCII',
        ImapIdentifier::SequenceNumber,
    );

    $connection->stream()->assertWritten("TAG2 THREAD ORDEREDSUBJECT US-ASCII SUBJECT {5}\r\n");
    $connection->stream()->assertWritten("hello\r\n");

    expect($result->threads())->toBe([]);
});

test('thread requires the requested algorithm before sending the command', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* CAPABILITY IMAP4rev1 THREAD=ORDEREDSUBJECT',
        'TAG2 OK Capabilities',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    expect(fn () => $connection->thread(ImapThreadAlgorithm::References, ['ALL']))
        ->toThrow(ImapCapabilityException::class, 'THREAD=REFERENCES');

    $connection->stream()->assertNotWritten('THREAD');
});

test('thread requires search criteria before requesting capabilities', function () {
    $connection = ImapConnection::fake(['* PREAUTH Ready', 'TAG1 OK Selected']);
    $connection->connect('imap.example.com');
    $connection->select();

    expect(fn () => $connection->thread(ImapThreadAlgorithm::References, []))
        ->toThrow(InvalidArgumentException::class, 'At least one search criterion is required.');

    $connection->stream()->assertNotWritten('TAG2');
});

test('thread rejects sequence numbers when UIDONLY is enabled', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 ENABLE UIDONLY THREAD=REFERENCES] Ready',
        '* ENABLED UIDONLY',
        'TAG1 OK Enabled',
        'TAG2 OK Selected',
    ]);
    $connection->connect('imap.example.com');
    $connection->enable('UIDONLY');
    $connection->select();

    expect(fn () => $connection->thread(ImapThreadAlgorithm::References, ['ALL'], identifier: ImapIdentifier::SequenceNumber))
        ->toThrow(InvalidArgumentException::class, 'UIDONLY');

    $connection->stream()->assertNotWritten('TAG3');
});

test('thread requires an untagged thread response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 THREAD=REFERENCES] Ready',
        'TAG1 OK Selected',
        'TAG2 OK Thread completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    expect(fn () => $connection->thread(ImapThreadAlgorithm::References, ['ALL']))
        ->toThrow(ImapResponseException::class);
});
