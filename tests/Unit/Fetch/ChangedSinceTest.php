<?php

use DirectoryTree\Imap\Enums\ImapIdentifier;
use DirectoryTree\Imap\Fetch\ChangedSince;

test('it creates a fetch modifier for either identifier type', function (ImapIdentifier $identifier) {
    $modifier = new ChangedSince(42);

    expect($modifier->toImap($identifier))->toBe('CHANGEDSINCE 42');
})->with(ImapIdentifier::cases());

test('it includes vanished when using uid fetch', function () {
    $modifier = new ChangedSince(42, vanished: true);

    expect($modifier->toImap(ImapIdentifier::Uid))->toBe('CHANGEDSINCE 42 VANISHED');
});

test('it rejects vanished when fetching by sequence number', function () {
    $modifier = new ChangedSince(42, vanished: true);

    expect(fn () => $modifier->toImap(ImapIdentifier::SequenceNumber))
        ->toThrow(InvalidArgumentException::class);
});

test('it accepts a zero modification sequence', function () {
    $modifier = new ChangedSince(0);

    expect($modifier->toImap(ImapIdentifier::Uid))->toBe('CHANGEDSINCE 0');
});

test('it rejects negative modification sequences', function () {
    expect(fn () => new ChangedSince(-1))
        ->toThrow(InvalidArgumentException::class);
});
