<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Exceptions\ImapCommandException;

test('a partial search reports the lowest processed UID even when it did not match', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* SEARCH 4999 4880',
        'TAG2 OK [MESSAGELIMIT 1000 3221] Search partially completed',
        '* SEARCH',
        'TAG3 OK Search completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->search(['UID', '2000:5000', 'UNDELETED']);

    expect($result->identifiers()->all())->toBe([4999, 4880])
        ->and($result->isPartial())->toBeTrue()
        ->and($result->messageLimit())->toBe(1000)
        ->and($result->lowestProcessedUid())->toBe(3221);

    $remaining = $connection->search(['UID', '2000:3220', 'UNDELETED']);

    expect($remaining->isPartial())->toBeFalse()
        ->and($remaining->messageLimit())->toBeNull()
        ->and($remaining->lowestProcessedUid())->toBeNull();
});

test('fetch keeps messages when the limit precedes an EXPUNGEISSUED completion', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* 3 FETCH (UID 9 FLAGS ())',
        '* NO [MESSAGELIMIT 1 9] Fetch partially completed',
        'TAG2 OK [EXPUNGEISSUED] Messages were expunged',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->fetch('1:9', 'FLAGS');

    expect($result->messages()->first()->uid())->toBe(9)
        ->and($result->isPartial())->toBeTrue()
        ->and($result->messageLimit())->toBe(1)
        ->and($result->lowestProcessedUid())->toBe(9);
});

test('store reports a limit without inventing a resume UID', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 OK [MESSAGELIMIT 1000] Store partially completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->store('1:5000', '\Seen');

    expect($result->isPartial())->toBeTrue()
        ->and($result->messageLimit())->toBe(1000)
        ->and($result->lowestProcessedUid())->toBeNull();
});

test('a partial move retains the destination UID', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* OK [COPYUID 777 7 42] Moved UIDs',
        '* 3 EXPUNGE',
        'TAG2 OK [MESSAGELIMIT 1 7] Move partially completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->move([6, 7], 'Archive');

    expect($result->uid())->toBe(42)
        ->and($result->isPartial())->toBeTrue()
        ->and($result->lowestProcessedUid())->toBe(7);
});

test('a partial UID expunge keeps sequence numbers separate from the processed UID', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* 3 EXPUNGE',
        'TAG2 OK [MESSAGELIMIT 1 7] Expunge partially completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->expunge([6, 7]);

    expect($result->sequenceNumbers())->toBe([3])
        ->and($result->isPartial())->toBeTrue()
        ->and($result->lowestProcessedUid())->toBe(7);
});

test('copy exceeding the limit fails with separate response code arguments', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 NO [MESSAGELIMIT 1000 20001] Too many messages to copy',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    expect(fn () => $connection->copy('1:25000', 'Archive'))
        ->toThrow(function (ImapCommandException $e) {
            expect($e->response()->code()->values())->toBe(['MESSAGELIMIT', '1000', '20001']);
        });
});
