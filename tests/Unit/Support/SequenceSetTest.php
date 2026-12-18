<?php

use DirectoryTree\Imap\Identifiers;
use DirectoryTree\Imap\Support\SequenceSet;

test('it parses individual values and ascending and descending ranges', function () {
    $values = SequenceSet::parse('1:3,9:7,5:5,4294967294:4294967295');

    expect($values)->toBeInstanceOf(Identifiers::class);
    expect($values->all())->toBe([1, 2, 3, 9, 8, 7, 5, 4294967294, 4294967295]);
});

test('large ranges can be read lazily more than once', function () {
    $values = SequenceSet::parse('1:4294967295');

    expect($values->take(3)->all())->toBe([1, 2, 3]);
    expect($values->take(3)->all())->toBe([1, 2, 3]);
});

test('large descending ranges can be read lazily', function () {
    $values = SequenceSet::parse('4294967295:1');

    expect($values->take(3)->all())->toBe([4294967295, 4294967294, 4294967293]);
});

test('it formats message numbers and ranges', function (): void {
    expect(SequenceSet::format(5, 10))->toBe('5:10');
    expect(SequenceSet::format('5', '10'))->toBe('5:10');
    expect(SequenceSet::format(5, INF))->toBe('5:*');
    expect(SequenceSet::format([5, 10]))->toBe('5,10');
    expect(SequenceSet::format(['5', '10']))->toBe('5,10');
    expect(SequenceSet::format([5]))->toBe('5');
    expect(SequenceSet::format(5))->toBe('5');
});

test('it preserves valid sequence set strings', function (string $set): void {
    expect(SequenceSet::format($set))->toBe($set);
})->with(['1', '*', '$', '1:*', '*:4', '9:3', '1,3:5,*', '4294967295']);

test('it rejects invalid sequence set strings', function (string $set): void {
    expect(fn (): string => SequenceSet::format($set))->toThrow(InvalidArgumentException::class);
})->with([
    '', '0', '-1', '01', '1.5', '1e2', '4294967296',
    '1 2', '1 ALL', '1,,2', '1,$', '1::2', '1:0', '1:2:3', '1:4294967296',
    "1\r\nX1 NOOP", "1\r\nTAG2 LOGOUT",
]);

test('it validates inputs before and after formatting', function (array|int $from, int|float|string|null $to): void {
    expect(fn (): string => SequenceSet::format($from, $to))->toThrow(InvalidArgumentException::class);
})->with([
    [0, null],
    [-1, null],
    [[], null],
    [[1, "2\r\nTAG2 LOGOUT"], null],
    [["1\r\nX1 NOOP"], null],
    [[1, '2.0', 3], null],
    [['1e2', 101], null],
    [['01', 2], null],
    [1, "2\r\nX1 NOOP"],
    [1, 1.5],
    [1, '4294967296'],
]);

test('set converts consecutive values into sequence ranges', function () {
    expect(SequenceSet::format([1, 2, 3, 5, 7, 8, 9]))->toBe('1:3,5,7:9');
    expect(SequenceSet::format([9, 8, 7, 5, 3, 2, 1]))->toBe('9:7,5,3:1');
    expect(SequenceSet::format(range(16902, 15146)))->toBe('16902:15146');
    expect(SequenceSet::format([1, 3, 5]))->toBe('1,3,5');
    expect(SequenceSet::format([1, 2, 3, 8, 7, 6]))->toBe('1:3,8:6');
    expect(SequenceSet::format(['1', '2', '3', '5']))->toBe('1:3,5');
    expect(SequenceSet::format([1, '*']))->toBe('1,*');
});

test('set starts a new range when the direction changes or a value repeats', function (): void {
    expect(SequenceSet::format([1, '2', 3, 2, 1, 1, 2]))->toBe('1:3,2:1,1:2');
    expect(SequenceSet::format([3, 2, 3, 4, 4]))->toBe('3:2,3:4,4');
});

test('set preserves explicit ranges and wildcards between consecutive values', function (): void {
    expect(SequenceSet::format([1, 2, '3:5', 6, 7, '*', 9, 8]))->toBe('1:2,3:5,6:7,*,9:8');
});

test('set ignores $to when $from is a single-element array', function () {
    expect(SequenceSet::format([5], 10))->toBe('5');
});

test('set ignores $to when $from is a multi-element array', function () {
    expect(SequenceSet::format([5, 6], 10))->toBe('5:6');
});

test('limiting identifiers preserves lazy and repeatable reads', function (): void {
    $ids = SequenceSet::parse('1:4294967295')->take(2);

    expect($ids->isEmpty())->toBeFalse()
        ->and($ids->all())->toBe([1, 2])
        ->and($ids->all())->toBe([1, 2])
        ->and($ids->take(0)->isEmpty())->toBeTrue()
        ->and(SequenceSet::parse('')->isEmpty())->toBeTrue();
});
