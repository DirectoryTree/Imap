<?php

use DirectoryTree\Imap\Support\Assert;

test('hasNoControlCharacters accepts command syntax', function (string $token) {
    expect(fn () => Assert::hasNoControlCharacters($token))->not->toThrow(InvalidArgumentException::class);
})->with(['TAG1', 'UID SEARCH', 'UID 1:5', '(\\Seen Important)', '{5}', '{5+}', '"INBOX"']);

test('hasNoControlCharacters rejects control characters', function (string $token) {
    expect(fn () => Assert::hasNoControlCharacters($token))->toThrow(InvalidArgumentException::class);
})->with([
    "UID 1\r\nX1 SELECT Secret", "foo\rbar", "foo\nbar", "foo\0bar", "foo\tbar", "foo\x7Fbar",
]);

test('isValidFlag accepts system flags and keywords', function (string $flag) {
    expect(fn () => Assert::isValidFlag($flag))->not->toThrow(InvalidArgumentException::class);
})->with(['\\Seen', '\\Draft', '\\Custom', 'Important', '$Junk']);

test('isValidFlag rejects invalid atoms', function (string $flag) {
    expect(fn () => Assert::isValidFlag($flag))->toThrow(InvalidArgumentException::class);
})->with([
    '', '\\', 'two flags', '(Seen)', '{5}', '%', '*', '"Seen"',
    'foo\\bar', '\\\\Seen', 'Seen]', "Seen\0", "Seen\t", "Seen\r", "Seen\n", "Seen\x7F", 'é',
    "Seen)\r\nX1 NOOP (",
]);

test('isValidNumber accepts non-zero unsigned 32-bit numbers', function (int|string $number): void {
    expect(fn () => Assert::isValidNumber($number))->not->toThrow(Throwable::class);
})->with([1, '1', 4294967295, '4294967295']);

test('isValidNumber rejects invalid or out-of-range numbers', function (int|string $number): void {
    Assert::isValidNumber($number);
})->with([
    0, '0', '01', -1, '', '1.5', '1e2', '1 ', '*', 4294967296, '4294967296', '10000000000',
])->throws(InvalidArgumentException::class);

test('isValidBodySection accepts complete messages, numbered parts and header fields', function (string $section): void {
    expect(fn () => Assert::isValidBodySection($section))->not->toThrow(Throwable::class);
})->with([
    '', 'HEADER', 'TEXT', '1', '1.2', '1.2.MIME', '2.text', '1.2.HEADER',
    '4294967295', '1.4294967295.MIME', '4294967295.1.HEADER',
    'HEADER.FIELDS (From Subject)',
    '1.header.fields.not ("X-Tag(1)" To)',
    'HEADER.FIELDS ("X-\"Tag\"" X-Test[1])',
]);

test('isValidBodySection rejects malformed sections and header field lists', function (string $section): void {
    Assert::isValidBodySection($section);
})->with([
    'zero part number' => '1.0',
    'leading zero' => '01.TEXT',
    'oversized part number' => '4294967296',
    'oversized nested part' => '1.4294967296.MIME',
    'oversized header part' => '4294967296.HEADER',
    'oversized intermediate part' => '1.4294967296.2.HEADER.FIELDS (From)',
    'incomplete part number' => '1.',
    'unnumbered MIME header' => 'MIME',
    'extra section' => '1] BODY[TEXT',
    'trailing newline' => "TEXT\n",
    'empty field list' => 'HEADER.FIELDS ()',
    'invalid field name' => 'HEADER.FIELDS (From:)',
    'invalid quoted escape' => 'HEADER.FIELDS ("X-\Tag")',
    'missing closing quote' => 'HEADER.FIELDS ("Subject)',
    'extra closing parenthesis' => 'HEADER.FIELDS (From))',
])->throws(InvalidArgumentException::class);
