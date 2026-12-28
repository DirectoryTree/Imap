<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Enums\ImapSortDirection;
use DirectoryTree\Imap\Enums\ImapSortKey;
use DirectoryTree\Imap\Exceptions\ImapCapabilityException;
use DirectoryTree\Imap\Exceptions\ImapResponseException;
use DirectoryTree\Imap\ImapSort;
use DirectoryTree\Imap\ImapSortCriterion;

test('UID SORT returns the matching count and UIDs in the requested order', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESORT] Ready',
        'TAG1 OK Selected',
        '* ESEARCH (TAG "other") UID ALL 99',
        '* ESEARCH (TAG "TAG2") ALL 1:3',
        '* ESEARCH (TAG "TAG2") UID COUNT 4 ALL 19,8:7,4',
        'TAG2 OK Sort completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date, ImapSortDirection::Descending));
    $result = $connection->sort($sort, ['UNSEEN'], return: ['COUNT', 'ALL']);

    $connection->stream()->assertWritten("TAG2 UID SORT RETURN (COUNT ALL) (REVERSE DATE) UTF-8 UNSEEN\r\n");

    expect($result->count())->toBe(4)
        ->and($result->identifiers()->all())->toBe([19, 7, 8, 4]);
});

test('SORT reads MIN and MAX from the sequence number response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESORT] Ready',
        'TAG1 OK Selected',
        '* ESEARCH (TAG "TAG2") UID MIN 41 MAX 98',
        '* ESEARCH (TAG "TAG2") MIN 3 MAX 9',
        'TAG2 OK Sort completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Arrival));
    $result = $connection->sort($sort, ['ALL'], 'US-ASCII', ImapIdentifier::SequenceNumber, ['min', 'max']);

    $connection->stream()->assertWritten("TAG2 SORT RETURN (MIN MAX) (ARRIVAL) US-ASCII ALL\r\n");

    expect($result->min())->toBe(3)
        ->and($result->max())->toBe(9);
});

test('SORT can return a count without any identifiers', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESORT] Ready',
        'TAG1 OK Selected',
        '* ESEARCH (TAG "TAG2") UID COUNT 42',
        'TAG2 OK Sort completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date));
    $result = $connection->sort($sort, ['ALL'], return: ['COUNT']);

    expect($result->count())->toBe(42)
        ->and($result->identifiers()->isEmpty())->toBeTrue();
});

test('SORT with return options requires a matching ESEARCH response', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESORT] Ready',
        'TAG1 OK Selected',
        '* SORT 1 2',
        '* ESEARCH (TAG "other") UID ALL 1:2',
        'TAG2 OK Sort completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date));

    expect(fn () => $connection->sort($sort, ['ALL'], return: ['ALL']))->toThrow(ImapResponseException::class);
});

test('SORT requires ESORT only when requesting return options', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESEARCH] Ready',
        'TAG1 OK Selected',
        '* SORT 3 1',
        'TAG2 OK Sort completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date));

    expect(fn () => $connection->sort($sort, ['ALL'], return: ['COUNT']))->toThrow(ImapCapabilityException::class)
        ->and($connection->sort($sort, ['ALL'])->identifiers()->all())->toBe([3, 1]);

    $connection->stream()->assertWritten("TAG2 UID SORT (DATE) UTF-8 ALL\r\n");
});

test('SORT rejects unsupported return options before writing the command', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH [CAPABILITY IMAP4rev1 SORT ESORT] Ready',
        'TAG1 OK Selected',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $sort = new ImapSort(new ImapSortCriterion(ImapSortKey::Date));

    expect(fn () => $connection->sort($sort, ['ALL'], return: ['COUNT', 'SAVE']))->toThrow(InvalidArgumentException::class);

    $connection->stream()->assertNotWritten('SORT');
});
