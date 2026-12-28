<?php

use DirectoryTree\Imap\Connection\ImapConnection;
use DirectoryTree\Imap\Exceptions\ImapResponseException;

test('copy maps only the UIDs the server actually copied', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 OK [COPYUID 777 7,9:10 41:43] Copy completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->copy([7, 8, 9, 10], 'Archive');

    expect($result->uid())->toBeNull()
        ->and($result->uidValidity())->toBe(777)
        ->and(iterator_to_array($result->uidMap()))->toBe([7 => 41, 9 => 42, 10 => 43]);
});

test('move preserves the order of UID groups and expands each range in ascending order', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        '* OK [ALERT] Mailbox nearing quota',
        '* OK [COPYUID 888 12:10,7 42:41,45:46] Moved UIDs',
        '* 3 EXPUNGE',
        'TAG2 OK Move completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->move('7,10:12', 'Archive');

    expect($result->uid())->toBeNull()
        ->and($result->uidValidity())->toBe(888)
        ->and(iterator_to_array($result->uidMap()))->toBe([10 => 41, 11 => 42, 12 => 45, 7 => 46]);
});

test('a single copy exposes the destination UID and the mapping for that command only', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 OK [COPYUID 777 7 41] Copy completed',
        'TAG3 OK Copy completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $first = $connection->copy(7, 'Archive');
    $second = $connection->copy(8, 'Archive');

    expect($first->uid())->toBe(41)
        ->and($first->uidValidity())->toBe(777)
        ->and(iterator_to_array($first->uidMap()))->toBe([7 => 41])
        ->and($second->uid())->toBeNull()
        ->and($second->uidValidity())->toBeNull()
        ->and(iterator_to_array($second->uidMap()))->toBe([]);
});

test('large COPYUID ranges can be read one pair at a time', function () {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        'TAG2 OK [COPYUID 777 1:4294967294 2:4294967295] Copy completed',
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $map = $connection->copy('1:4294967294', 'Archive')->uidMap();

    expect($map->key())->toBe(1)->and($map->current())->toBe(2);

    $map->next();

    expect($map->key())->toBe(2)->and($map->current())->toBe(3);
});

test('copy rejects unequal UID sets when reading the mapping', function (string $sets) {
    $connection = ImapConnection::fake([
        '* PREAUTH Ready',
        'TAG1 OK Selected',
        "TAG2 OK [COPYUID 777 $sets] Copy completed",
    ]);
    $connection->connect('imap.example.com');
    $connection->select();

    $result = $connection->copy([7, 8], 'Archive');

    expect(fn () => iterator_to_array($result->uidMap()))->toThrow(ImapResponseException::class);
})->with(['7:8 41', '7 41:42']);
